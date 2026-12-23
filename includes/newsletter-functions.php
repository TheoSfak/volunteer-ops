<?php
/**
 * VolunteerOps - Newsletter Helper Functions
 */

if (!defined('VOLUNTEEROPS')) {
    die('Direct access not permitted');
}

/**
 * Delete newsletters and their send log.
 *
 * newsletter_unsubscribes rows are deliberately kept: they hold the tokens
 * behind the unsubscribe links in emails that were already delivered.
 *
 * A campaign in 'sending' is skipped while it shows activity in the last 10
 * minutes, because the send loop would keep emailing people after the delete.
 * One stuck in 'sending' (the request died) can be deleted after that.
 *
 * @param array $ids Newsletter IDs; anything that is not a positive number is ignored.
 * @return int[] The IDs that were actually deleted.
 */
function deleteNewsletters(array $ids): array {
    $ids     = array_unique(array_map('intval', array_filter($ids, 'is_scalar')));
    $deleted = [];

    foreach ($ids as $id) {
        if ($id <= 0) continue;

        $rows = dbExecute("
            DELETE FROM newsletters
            WHERE id = ?
              AND (status <> 'sending' OR (
                    updated_at < NOW() - INTERVAL 10 MINUTE
                    AND NOT EXISTS (
                        SELECT 1 FROM newsletter_sends s
                        WHERE s.newsletter_id = newsletters.id
                          AND s.sent_at > NOW() - INTERVAL 10 MINUTE
                    )
              ))
        ", [$id]);

        if ($rows) {
            dbExecute("DELETE FROM newsletter_sends WHERE newsletter_id = ?", [$id]);
            $deleted[] = $id;
        }
    }

    return $deleted;
}

/**
 * Build the recipient user list or count for a newsletter campaign.
 *
 * @param array  $roles   Array of role constants; non-string elements are
 *                        dropped. Empty roles => 0 recipients regardless of
 *                        $deptId (manual-only newsletter via extra_emails;
 *                        fails closed instead of matching all roles).
 * @param int    $deptId  Department ID filter, 0 = all departments.
 * @param bool   $countOnly  If true, returns [count, []] instead of [count, $users]
 * @return array [int $count, array $users]
 */
function buildRecipientQuery(array $roles, int $deptId, bool $countOnly = false): array {
    // A nested array element (e.g. a tampered filter_roles[][]=x) would
    // otherwise reach the SQL bind below and throw "Array to string
    // conversion" - drop anything that isn't a plain role string first.
    $roles = array_values(array_unique(array_filter($roles, 'is_string')));

    // Empty roles always fails closed = no recipients (manual-only mode),
    // even when a department filter is set.
    if (empty($roles)) {
        return [0, []];
    }

    $params = [];
    $where  = ['u.is_active = 1', 'u.deleted_at IS NULL', 'u.email IS NOT NULL', "u.email != ''", 'u.newsletter_unsubscribed = 0'];

    if (!empty($roles)) {
        $placeholders = implode(',', array_fill(0, count($roles), '?'));
        $where[]      = "u.role IN ({$placeholders})";
        foreach ($roles as $r) $params[] = $r;
    }

    if ($deptId > 0) {
        $where[]  = 'u.department_id = ?';
        $params[] = $deptId;
    }

    $whereClause = implode(' AND ', $where);

    if ($countOnly) {
        $count = (int)dbFetchValue("SELECT COUNT(*) FROM users u WHERE {$whereClause}", $params);
        return [$count, []];
    }

    $users = dbFetchAll("
        SELECT u.id, u.name, u.email, u.role, u.total_points, u.department_id,
               d.name AS dept_name
        FROM users u
        LEFT JOIN departments d ON d.id = u.department_id
        WHERE {$whereClause}
        ORDER BY u.name ASC
    ", $params);

    return [count($users), $users];
}

/**
 * Replace newsletter dynamic tags in a string for a specific recipient user.
 *
 * Tags: {name}, {email}, {role}, {department}, {points}, {unsubscribe_link}
 *
 * @param string $text   Subject or body_html with tags
 * @param array  $user   User row from DB (with dept_name)
 * @param string $unsubscribeToken  Unique token for this send
 * @return string
 */
function replaceNewsletterTags(string $text, array $user, string $unsubscribeToken): string {
    $roleLabels = [
        ROLE_SYSTEM_ADMIN      => 'Διαχειριστής Συστήματος',
        ROLE_DEPARTMENT_ADMIN  => 'Διαχειριστής Σώματος',
        ROLE_BRANCH_ADMIN      => 'Διαχειριστής Παραρτήματος',
        ROLE_SHIFT_LEADER      => 'Αρχηγός Βάρδιας',
        ROLE_VOLUNTEER         => 'Εθελοντής',
    ];

    $baseUrl       = defined('BASE_URL') ? rtrim(BASE_URL, '/') : '';
    $unsubscribeUrl = $baseUrl . '/newsletter-unsubscribe.php?token=' . urlencode($unsubscribeToken);
    $unsubscribeLink = '<a href="' . $unsubscribeUrl . '" style="color:#888;font-size:12px;">Διαγραφή από λίστα αλληλογραφίας</a>';

    $replacements = [
        '{name}'             => h($user['name'] ?? ''),
        '{email}'            => h($user['email'] ?? ''),
        '{role}'             => h($roleLabels[$user['role'] ?? ''] ?? ($user['role'] ?? '')),
        '{department}'       => h($user['dept_name'] ?? 'Χωρίς τμήμα'),
        '{points}'           => (string)(int)($user['total_points'] ?? 0),
        '{unsubscribe_link}' => $unsubscribeLink,
    ];

    return str_replace(array_keys($replacements), array_values($replacements), $text);
}

/**
 * Return an email-safe logo image for newsletter templates.
 *
 * Email clients cannot resolve relative image paths like uploads/logos/logo.png,
 * so newsletters must use an absolute URL.
 */
function getNewsletterLogoHtml(): string {
    $appLogo = trim((string)getSetting('app_logo', ''));
    if ($appLogo === '') {
        return '';
    }

    $baseUrl = defined('BASE_URL') ? rtrim(BASE_URL, '/') : '';
    if ($baseUrl === '') {
        return '';
    }

    $logoFile = rawurlencode(basename($appLogo));
    $logoUrl = $baseUrl . '/uploads/logos/' . $logoFile;
    $alt = defined('APP_NAME') ? APP_NAME : 'VolunteerOps';

    return '<img src="' . h($logoUrl) . '" alt="' . h($alt) . '" width="48" '
        . 'style="display:block;max-width:48px;max-height:48px;border:0;outline:none;text-decoration:none;">';
}

/**
 * Return the single deterministic default newsletter template id.
 *
 * Some older production databases may temporarily contain more than one
 * is_default=1 row. Always choosing the lowest id keeps preview/send/form
 * behavior stable until migrations normalize the data.
 */
function getDefaultNewsletterTemplateId(): ?int {
    $id = (int)dbFetchValue("SELECT id FROM newsletter_templates WHERE is_default = 1 ORDER BY id ASC LIMIT 1");
    if ($id > 0) {
        return $id;
    }

    $fallbackId = (int)dbFetchValue("SELECT id FROM newsletter_templates ORDER BY id ASC LIMIT 1");
    return $fallbackId > 0 ? $fallbackId : null;
}

/**
 * Wrap newsletter content in the selected visual email template.
 *
 * This is intentionally shared by preview, test-send, real-send and resend so
 * the UI shows the same HTML that recipients receive.
 */
function wrapNewsletterBody(string $body, string $title, ?int $templateId = null): string {
    $fromName = getSetting('smtp_from_name', 'VolunteerOps');

    $tpl = null;
    if ($templateId) {
        $tpl = dbFetchOne("SELECT body_html FROM newsletter_templates WHERE id = ?", [$templateId]);
    }
    if (!$tpl) {
        $tpl = dbFetchOne("SELECT body_html FROM newsletter_templates ORDER BY is_default DESC, id ASC LIMIT 1");
    }

    $templateBody = $tpl ? (string)$tpl['body_html'] : '{content}';
    if (strpos($templateBody, '{content}') === false) {
        $templateBody .= '{content}';
    }

    $replacements = [
        '{from_name}' => h($fromName),
        '{title}'     => h($title),
        '{logo_url}'  => getNewsletterLogoHtml(),
        '{content}'   => $body,
    ];

    return str_replace(array_keys($replacements), array_values($replacements), $templateBody);
}

/**
 * Generate a cryptographically secure unsubscribe token.
 */
function generateUnsubscribeToken(): string {
    return bin2hex(random_bytes(32));
}
