<?php
/**
 * VolunteerOps - Email Helper Functions
 */

if (!defined('VOLUNTEEROPS')) {
    die('Direct access not permitted');
}

// Notification codes that users CANNOT opt out of (always delivered)
if (!defined('NON_CONFIGURABLE_NOTIFICATIONS')) {
    define('NON_CONFIGURABLE_NOTIFICATIONS', ['welcome']);
}

/**
 * Get all notification preferences for a user (cached per user per request).
 * Returns array keyed by notification_code => ['email_enabled'=>int, 'in_app_enabled'=>int]
 */
function getUserNotificationPrefs(int $userId): array {
    static $cache = [];
    if (isset($cache[$userId])) {
        return $cache[$userId];
    }

    $prefs = [];
    try {
        $rows = dbFetchAll(
            "SELECT notification_code, email_enabled, in_app_enabled, push_enabled FROM user_notification_preferences WHERE user_id = ?",
            [$userId]
        );
        foreach ($rows as $row) {
            $prefs[$row['notification_code']] = [
                'email_enabled'  => (int)$row['email_enabled'],
                'in_app_enabled' => (int)$row['in_app_enabled'],
                'push_enabled'   => (int)($row['push_enabled'] ?? 1),
            ];
        }
    } catch (Exception $e) {
        // Table may not exist yet (pre-migration) — allow all
    }

    $cache[$userId] = $prefs;
    return $prefs;
}

/**
 * Check if a specific notification channel is enabled for a user.
 * Default: true (opted-in) when no row exists.
 * $channel = 'email' | 'in_app' | 'push'
 */
function isUserNotifEnabled(int $userId, string $code, string $channel = 'email'): bool {
    $prefs = getUserNotificationPrefs($userId);
    if (!isset($prefs[$code])) {
        return true; // no preference set = opted-in
    }
    $map = ['email' => 'email_enabled', 'in_app' => 'in_app_enabled', 'push' => 'push_enabled'];
    $key = $map[$channel] ?? 'email_enabled';
    return (bool)($prefs[$code][$key] ?? true);
}

/**
 * Save notification preferences for a user.
 * $prefs = [ 'code' => ['email_enabled'=>0|1, 'in_app_enabled'=>0|1], ... ]
 */
function saveUserNotificationPrefs(int $userId, array $prefs): void {
    foreach ($prefs as $code => $settings) {
        $emailEnabled  = (int)($settings['email_enabled'] ?? 1);
        $inAppEnabled  = (int)($settings['in_app_enabled'] ?? 1);
        $pushEnabled   = (int)($settings['push_enabled'] ?? 1);
        dbExecute(
            "INSERT INTO user_notification_preferences (user_id, notification_code, email_enabled, in_app_enabled, push_enabled, updated_at)
             VALUES (?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE email_enabled = VALUES(email_enabled), in_app_enabled = VALUES(in_app_enabled), push_enabled = VALUES(push_enabled), updated_at = NOW()",
            [$userId, $code, $emailEnabled, $inAppEnabled, $pushEnabled]
        );
    }
    // Clear cache for this user
    // (static var — we just call it fresh next time; for this request we reset manually)
}

/**
 * Get SMTP settings from database (cached per request)
 */
function getSmtpSettings(): array {
    static $cached = null;
    if ($cached !== null) return $cached;

    $settings = [];
    $rows = dbFetchAll("SELECT setting_key, setting_value FROM settings WHERE setting_key LIKE 'smtp_%'");
    foreach ($rows as $row) {
        $settings[$row['setting_key']] = $row['setting_value'];
    }
    
    $cached = [
        'host' => $settings['smtp_host'] ?? '',
        'port' => (int)($settings['smtp_port'] ?? 587),
        'username' => $settings['smtp_username'] ?? '',
        'password' => $settings['smtp_password'] ?? '',
        'encryption' => $settings['smtp_encryption'] ?? 'tls',
        'from_email' => $settings['smtp_from_email'] ?? '',
        'from_name' => $settings['smtp_from_name'] ?? 'VolunteerOps',
    ];
    return $cached;
}

/**
 * Check if email sending is configured
 */
function isEmailConfigured(): bool {
    $smtp = getSmtpSettings();
    return !empty($smtp['host']) && !empty($smtp['from_email']);
}

/**
 * Get email template by code
 */
function getEmailTemplate(string $code): ?array {
    return dbFetchOne("SELECT * FROM email_templates WHERE code = ? AND is_active = 1", [$code]);
}

/**
 * Get all email templates
 */
function getEmailTemplates(): array {
    return dbFetchAll("SELECT * FROM email_templates ORDER BY name");
}

/**
 * Get notification setting by code
 */
function getNotificationSetting(string $code): ?array {
    $result = dbFetchOne("SELECT ns.*, et.code as template_code FROM notification_settings ns 
                       LEFT JOIN email_templates et ON ns.email_template_id = et.id 
                       WHERE ns.code = ?", [$code]);
    return $result ?: null;
}

/**
 * Check if notification is enabled
 */
function isNotificationEnabled(string $code): bool {
    $setting = getNotificationSetting($code);
    return $setting && $setting['email_enabled'] == 1;
}

/**
 * Replace template variables
 */
function replaceTemplateVariables(string $text, array $variables): string {
    foreach ($variables as $key => $value) {
        $text = str_replace('{{' . $key . '}}', $value, $text);
    }
    return $text;
}

/**
 * Log email send attempt to database
 */
function logEmail(string $to, string $subject, array $result, ?string $notificationCode = null): void {
    try {
        $smtp = getSmtpSettings();
        $userId = null;
        if (function_exists('getCurrentUserId')) {
            try { $userId = getCurrentUserId(); } catch (Exception $e) {}
        }
        dbInsert(
            "INSERT INTO email_logs (recipient_email, subject, notification_code, status, error_message, smtp_log, smtp_host, from_email, sent_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())",
            [
                $to,
                mb_substr($subject, 0, 500),
                $notificationCode,
                $result['success'] ? 'SUCCESS' : 'FAILED',
                $result['success'] ? null : ($result['message'] ?? 'Unknown error'),
                isset($result['log']) ? implode("\n", $result['log']) : null,
                $smtp['host'] ?? null,
                $smtp['from_email'] ?? null,
                $userId
            ]
        );
    } catch (Exception $e) {
        // Silently fail — logging should never break email sending
    }
}

/**
 * An address that can never receive mail: the reserved .invalid top level
 * (RFC 2606). visitor-join.php invents one for every walk-up mission visitor —
 * the account needs an email and has none — and a send to it is refused by the
 * server at best and sits out an SMTP timeout at worst.
 */
function isUndeliverableEmail(string $email): bool {
    return (bool) preg_match('/\.invalid$/i', trim($email));
}

/**
 * Send email using SMTP
 * @param string|null $notificationCode  Optional code for log tracking
 */
function sendEmail(string $to, string $subject, string $htmlBody, ?string $fromName = null, ?string $notificationCode = null): array {
    // The one funnel every mail goes through, so the one place that has to know
    // about addresses that cannot be delivered to. Most callers already leave
    // mission visitors out (mobilization, the "new mission" blast, Telegram),
    // but the shift-reminder cron and the mission cancel/delete notices mail
    // every participant, and each visitor in it cost one failed send — in a web
    // request, for the cancel. A skip, not a failure: nothing was wrong, nobody
    // was meant to be reached, and it is not worth a row in the email log.
    if (isUndeliverableEmail($to)) {
        return ['success' => false, 'skipped' => true, 'message' => 'Η διεύθυνση δεν μπορεί να παραλάβει email'];
    }

    $smtp = getSmtpSettings();
    
    if (empty($smtp['host']) || empty($smtp['from_email'])) {
        $result = ['success' => false, 'message' => 'Οι ρυθμίσεις SMTP δεν έχουν οριστεί'];
        logEmail($to, $subject, $result, $notificationCode);
        return $result;
    }
    
    $fromName = $fromName ?? $smtp['from_name'];
    $fromEmail = $smtp['from_email'];
    
    // Build headers
    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/html; charset=UTF-8',
        'From: ' . $fromName . ' <' . $fromEmail . '>',
        'Reply-To: ' . $fromEmail,
        'X-Mailer: VolunteerOps/' . APP_VERSION
    ];
    
    // If SMTP host is configured, use socket connection
    if (!empty($smtp['host'])) {
        $result = sendSmtpEmail($to, $subject, $htmlBody, $smtp);
        logEmail($to, $subject, $result, $notificationCode);
        return $result;
    }
    
    // Fallback to PHP mail() - usually won't work without proper server config
    $success = @mail($to, $subject, $htmlBody, implode("\r\n", $headers));
    
    $result = [
        'success' => $success,
        'message' => $success ? 'Το email στάλθηκε' : 'Αποτυχία αποστολής'
    ];
    logEmail($to, $subject, $result, $notificationCode);
    return $result;
}

/**
 * Send email via SMTP socket
 */
function sendSmtpEmail(string $to, string $subject, string $htmlBody, array $smtp): array {
    $log = [];
    
    try {
        // Determine port and encryption
        $port = $smtp['port'];
        $encryption = $smtp['encryption'];
        
        // SSL context — peer verification is enabled by default (secure).
        // To allow self-signed certs in a dev/intranet environment,
        // add: define('SMTP_VERIFY_SSL', false); in config.local.php
        $verifySsl = defined('SMTP_VERIFY_SSL') ? SMTP_VERIFY_SSL : true;
        $context = stream_context_create([
            'ssl' => [
                'verify_peer'       => $verifySsl,
                'verify_peer_name'  => $verifySsl,
                'allow_self_signed' => !$verifySsl,
            ]
        ]);
        
        // Connect based on encryption
        if ($encryption === 'ssl') {
            $socket = stream_socket_client(
                'ssl://' . $smtp['host'] . ':' . $port,
                $errno, $errstr, 30,
                STREAM_CLIENT_CONNECT,
                $context
            );
        } else {
            $socket = stream_socket_client(
                'tcp://' . $smtp['host'] . ':' . $port,
                $errno, $errstr, 30,
                STREAM_CLIENT_CONNECT,
                $context
            );
        }
        
        if (!$socket) {
            throw new Exception("Σύνδεση απέτυχε: $errstr ($errno)");
        }
        
        // Read greeting (may be multi-line, e.g. Exim)
        $response = '';
        while ($line = fgets($socket, 515)) {
            $response = $line;
            $log[] = "S: " . trim($line);
            if (substr($line, 0, 3) !== '220') {
                throw new Exception("Μη αναμενόμενη απάντηση: $line");
            }
            // Last line of multi-line response has space at position 3 (not '-')
            if (substr($line, 3, 1) === ' ' || substr($line, 3, 1) === "\r" || strlen(trim($line)) === 3) break;
        }
        
        // EHLO
        $hostname = gethostname() ?: 'localhost';
        fwrite($socket, "EHLO $hostname\r\n");
        $log[] = "C: EHLO $hostname";
        
        // Read multi-line EHLO response
        $ehloResponse = '';
        while ($line = fgets($socket, 515)) {
            $ehloResponse .= $line;
            $log[] = "S: " . trim($line);
            if (substr($line, 3, 1) === ' ') break;
        }
        
        // STARTTLS if needed
        if ($encryption === 'tls') {
            fwrite($socket, "STARTTLS\r\n");
            $log[] = "C: STARTTLS";
            $response = fgets($socket, 515);
            $log[] = "S: " . trim($response);
            
            if (substr($response, 0, 3) !== '220') {
                throw new Exception("STARTTLS απέτυχε: $response");
            }
            
            // Enable TLS
            if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new Exception("Αποτυχία ενεργοποίησης TLS");
            }
            
            // EHLO again after TLS
            fwrite($socket, "EHLO $hostname\r\n");
            $log[] = "C: EHLO $hostname";
            while ($line = fgets($socket, 515)) {
                $log[] = "S: " . trim($line);
                if (substr($line, 3, 1) === ' ') break;
            }
        }
        
        // AUTH LOGIN
        if (!empty($smtp['username']) && !empty($smtp['password'])) {
            fwrite($socket, "AUTH LOGIN\r\n");
            $log[] = "C: AUTH LOGIN";
            $response = fgets($socket, 515);
            $log[] = "S: " . trim($response);
            
            if (substr($response, 0, 3) !== '334') {
                throw new Exception("AUTH LOGIN απέτυχε: $response");
            }
            
            // Username
            fwrite($socket, base64_encode($smtp['username']) . "\r\n");
            $log[] = "C: [username]";
            $response = fgets($socket, 515);
            $log[] = "S: " . trim($response);
            
            // Password
            fwrite($socket, base64_encode($smtp['password']) . "\r\n");
            $log[] = "C: [password]";
            $response = fgets($socket, 515);
            $log[] = "S: " . trim($response);
            
            if (substr($response, 0, 3) !== '235') {
                throw new Exception("Αποτυχία πιστοποίησης: $response");
            }
        }
        
        // MAIL FROM
        fwrite($socket, "MAIL FROM:<{$smtp['from_email']}>\r\n");
        $log[] = "C: MAIL FROM:<{$smtp['from_email']}>";
        $response = fgets($socket, 515);
        $log[] = "S: " . trim($response);
        if (substr($response, 0, 3) !== '250') {
            throw new Exception("MAIL FROM απέτυχε: $response");
        }
        
        // RCPT TO
        fwrite($socket, "RCPT TO:<$to>\r\n");
        $log[] = "C: RCPT TO:<$to>";
        $response = fgets($socket, 515);
        $log[] = "S: " . trim($response);
        if (substr($response, 0, 3) !== '250' && substr($response, 0, 3) !== '251') {
            throw new Exception("RCPT TO απέτυχε: $response");
        }
        
        // DATA
        fwrite($socket, "DATA\r\n");
        $log[] = "C: DATA";
        $response = fgets($socket, 515);
        $log[] = "S: " . trim($response);
        if (substr($response, 0, 3) !== '354') {
            throw new Exception("DATA απέτυχε: $response");
        }
        
        // Build message with proper headers for Yahoo/Gmail/Outlook compatibility
        $boundary = md5(uniqid(time()));
        $domain = explode('@', $smtp['from_email'])[1] ?? 'localhost';
        $messageId = '<' . bin2hex(random_bytes(16)) . '@' . $domain . '>';
        
        // Strip HTML for plain text alternative
        $plainText = strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</div>', '</li>'], "\n", $htmlBody));
        $plainText = html_entity_decode($plainText, ENT_QUOTES, 'UTF-8');
        $plainText = preg_replace('/\n{3,}/', "\n\n", trim($plainText));
        
        $message = "Date: " . date('r') . "\r\n";
        $message .= "From: =?UTF-8?B?" . base64_encode($smtp['from_name']) . "?= <{$smtp['from_email']}>\r\n";
        $message .= "To: $to\r\n";
        $message .= "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\n";
        $message .= "Message-ID: $messageId\r\n";
        $message .= "MIME-Version: 1.0\r\n";
        $message .= "List-Unsubscribe: <mailto:{$smtp['from_email']}?subject=unsubscribe>\r\n";
        $message .= "List-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n";
        $message .= "Precedence: bulk\r\n";
        $message .= "Content-Type: multipart/alternative; boundary=\"$boundary\"\r\n";
        $message .= "X-Mailer: VolunteerOps/" . APP_VERSION . "\r\n";
        $message .= "\r\n";
        // Plain text part
        $message .= "--$boundary\r\n";
        $message .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $message .= "Content-Transfer-Encoding: base64\r\n";
        $message .= "\r\n";
        $message .= chunk_split(base64_encode($plainText));
        $message .= "\r\n";
        // HTML part
        $message .= "--$boundary\r\n";
        $message .= "Content-Type: text/html; charset=UTF-8\r\n";
        $message .= "Content-Transfer-Encoding: base64\r\n";
        $message .= "\r\n";
        $message .= chunk_split(base64_encode($htmlBody));
        $message .= "\r\n";
        $message .= "--$boundary--\r\n";
        $message .= "\r\n.\r\n";
        
        fwrite($socket, $message);
        $log[] = "C: [message body]";
        
        $response = fgets($socket, 515);
        $log[] = "S: " . trim($response);
        if (substr($response, 0, 3) !== '250') {
            throw new Exception("Αποστολή απέτυχε: $response");
        }
        
        // QUIT
        fwrite($socket, "QUIT\r\n");
        $log[] = "C: QUIT";
        
        fclose($socket);
        
        return [
            'success' => true,
            'message' => 'Το email στάλθηκε επιτυχώς',
            'log' => $log
        ];
        
    } catch (Exception $e) {
        if (isset($socket) && is_resource($socket)) {
            fclose($socket);
        }
        
        return [
            'success' => false,
            'message' => $e->getMessage(),
            'log' => $log
        ];
    }
}

/**
 * Send test email
 */
function sendTestEmail(string $to): array {
    $smtp = getSmtpSettings();
    $appName = dbFetchValue("SELECT setting_value FROM settings WHERE setting_key = 'app_name'") ?? 'VolunteerOps';
    
    $subject = "Δοκιμαστικό Email - $appName";
    $body = '<div style="font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto;">
        <div style="background: #3498db; color: white; padding: 20px; text-align: center;">
            <h1>' . h($appName) . '</h1>
        </div>
        <div style="padding: 30px; background: #fff;">
            <h2>Δοκιμαστικό Email</h2>
            <p>Αυτό είναι ένα δοκιμαστικό email για να επιβεβαιωθεί ότι οι ρυθμίσεις SMTP είναι σωστές.</p>
            <p><strong>Ρυθμίσεις:</strong></p>
            <ul>
                <li>SMTP Host: ' . h($smtp['host']) . '</li>
                <li>Port: ' . h($smtp['port']) . '</li>
                <li>Encryption: ' . h($smtp['encryption']) . '</li>
                <li>From: ' . h($smtp['from_email']) . '</li>
            </ul>
            <p>Αν λάβατε αυτό το email, οι ρυθμίσεις είναι σωστές! ✓</p>
        </div>
        <div style="padding: 15px; background: #f8f9fa; text-align: center; font-size: 12px; color: #666;">
            ' . h($appName) . ' - ' . date('d/m/Y H:i:s') . '
        </div>
    </div>';
    
    return sendEmail($to, $subject, $body);
}

/**
 * Send notification email using template
 * Checks both global (admin) setting AND per-user preference.
 */
function sendNotificationEmail(string $notificationCode, string $to, array $variables = []): array {
    // The two returns below are deliberate SKIPS, not failures: the mail was
    // never meant to go out. They carry 'skipped' => true so a caller counting
    // results can tell "nobody wanted this" apart from "the server refused it".
    // Callers that only look at 'success' are unaffected — the flag is additive.
    // Everything further down (missing template, SMTP refusal) stays a real
    // failure, because those mean a mail that SHOULD have been sent was not.

    // Check if notification is globally enabled by admin
    $setting = getNotificationSetting($notificationCode);
    if (!$setting || !$setting['email_enabled']) {
        return ['success' => false, 'skipped' => true, 'message' => 'Η ειδοποίηση δεν είναι ενεργοποιημένη'];
    }

    // Check per-user email preference (skip for non-configurable codes)
    if (!in_array($notificationCode, NON_CONFIGURABLE_NOTIFICATIONS)) {
        $recipientUser = dbFetchOne("SELECT id FROM users WHERE email = ? AND deleted_at IS NULL", [$to]);
        if ($recipientUser && !isUserNotifEnabled((int)$recipientUser['id'], $notificationCode, 'email')) {
            return ['success' => false, 'skipped' => true, 'message' => 'Ο χρήστης έχει απενεργοποιήσει αυτή την ειδοποίηση'];
        }
    }
    
    // Get template
    $template = getEmailTemplate($setting['template_code'] ?? $notificationCode);
    if (!$template) {
        return ['success' => false, 'message' => 'Δεν βρέθηκε το template'];
    }
    
    // Add default variables (using getSetting() which is cached per request — zero extra queries)
    $appName = getSetting('app_name', 'VolunteerOps');
    $variables['app_name'] = $appName;
    $variables['login_url'] = rtrim(BASE_URL ?? 'http://localhost/volunteerops', '/') . '/login.php';

    // Inject logo_html — resolves to an <img> if a logo is configured, empty string otherwise
    $logoFile = getSetting('app_logo', '');
    if (!empty($logoFile)) {
        $baseUrl = rtrim(BASE_URL ?? 'http://localhost/volunteerops', '/');
        $logoUrl = $baseUrl . '/uploads/logos/' . $logoFile;
        $variables['logo_html'] = '<div style="margin:0 auto 14px;line-height:1;">'
            . '<img src="' . $logoUrl . '" alt="' . htmlspecialchars($appName, ENT_QUOTES) . '" '
            . 'style="max-height:64px;max-width:200px;object-fit:contain;display:inline-block;">'
            . '</div>';
    } else {
        $variables['logo_html'] = '';
    }

    // Inject org_contact_line — same shape as logo_html: a ready-to-drop-in
    // <p> for a template's footer, empty string when nothing is configured,
    // so a template can use {{org_contact_line}} unconditionally.
    $orgPhone = trim(getSetting('org_contact_phone', ''));
    $orgEmail = trim(getSetting('org_contact_email', ''));
    $orgAddress = trim(getSetting('org_contact_address', ''));
    $contactParts = [];
    if ($orgPhone !== '') {
        $contactParts[] = '&#9742;&#65039; ' . htmlspecialchars($orgPhone, ENT_QUOTES);
    }
    if ($orgEmail !== '') {
        $contactParts[] = '&#9993;&#65039; ' . htmlspecialchars($orgEmail, ENT_QUOTES);
    }
    if ($orgAddress !== '') {
        $contactParts[] = '&#128205; ' . htmlspecialchars($orgAddress, ENT_QUOTES);
    }
    $variables['org_contact_line'] = !empty($contactParts)
        ? '<p style="margin:6px 0 0;">' . implode(' &nbsp;&bull;&nbsp; ', $contactParts) . '</p>'
        : '';

    // Replace variables
    $subject = replaceTemplateVariables($template['subject'], $variables);
    $body = replaceTemplateVariables($template['body_html'], $variables);
    
    return sendEmail($to, $subject, $body, null, $notificationCode);
}

/**
 * Simple notification wrapper - creates a notification record in database.
 * Pass $notificationCode to check per-user in-app preference.
 */
function notificationTargetUrl(array $notification): ?string {
    $data = $notification['data'] ?? null;
    if (is_string($data) && $data !== '') {
        $data = json_decode($data, true);
    }

    if (!is_array($data)) {
        return null;
    }

    $rawUrl = $data['url'] ?? null;
    if (!is_string($rawUrl) || trim($rawUrl) === '') {
        if (!empty($data['task_id'])) {
            $rawUrl = 'task-view.php?id=' . (int)$data['task_id'];
        } elseif (!empty($data['shift_id'])) {
            $rawUrl = 'shift-view.php?id=' . (int)$data['shift_id'];
        } elseif (!empty($data['mission_id'])) {
            $rawUrl = 'mission-view.php?id=' . (int)$data['mission_id'];
        } else {
            return null;
        }
    }

    $url = trim($rawUrl);
    if ($url === '' || preg_match('/[\x00-\x1F\x7F\\\\]/', $url) || str_starts_with($url, '//')) {
        return null;
    }

    $parts = parse_url($url);
    if ($parts === false || isset($parts['user']) || isset($parts['pass'])) {
        return null;
    }

    // Absolute links are accepted only when they point back to this installation.
    if (isset($parts['scheme']) || isset($parts['host'])) {
        $base = parse_url(BASE_URL);
        $urlPort = $parts['port'] ?? null;
        $basePort = $base['port'] ?? null;
        if (!isset($parts['scheme'], $parts['host'])
            || strcasecmp($parts['scheme'], $base['scheme'] ?? '') !== 0
            || strcasecmp($parts['host'], $base['host'] ?? '') !== 0
            || $urlPort !== $basePort) {
            return null;
        }
    } elseif (str_contains($parts['path'] ?? '', '..')) {
        return null;
    }

    return $url;
}

function sendNotification(int $userId, string $title, string $message, string $type = 'info', string $notificationCode = '', array $pushData = []): void {
    $isMandatory = ($notificationCode === '' || in_array($notificationCode, NON_CONFIGURABLE_NOTIFICATIONS));

    // In-app notification
    $sendInApp = $isMandatory || isUserNotifEnabled($userId, $notificationCode, 'in_app');
    if ($sendInApp) {
        $storedData = !empty($pushData)
            ? json_encode($pushData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : null;
        dbInsert(
            "INSERT INTO notifications (user_id, type, title, message, data, created_at) VALUES (?, ?, ?, ?, ?, NOW())",
            [$userId, $type, $title, $message, $storedData]
        );
    }

    // Push notification (non-blocking)
    $sendPush = $isMandatory || isUserNotifEnabled($userId, $notificationCode, 'push');
    if ($sendPush) {
        try {
            sendPushToUser($userId, $title, $message, $pushData);
        } catch (\Throwable $e) {
            // Push failure should never block the main flow
        }
    }
}

/**
 * Bulk notification wrapper - creates multiple notification records in a single query.
 * Pass $notificationCode to respect per-user in-app preferences.
 */
function sendBulkNotifications(array $userIds, string $title, string $message, string $type = 'info', string $notificationCode = '', array $pushData = []): void {
    if (empty($userIds)) return;
    
    $isMandatory = ($notificationCode === '' || in_array($notificationCode, NON_CONFIGURABLE_NOTIFICATIONS));

    // Filter for in-app
    $inAppIds = $userIds;
    if (!$isMandatory) {
        $inAppIds = array_filter($userIds, function ($uid) use ($notificationCode) {
            return isUserNotifEnabled((int)$uid, $notificationCode, 'in_app');
        });
        $inAppIds = array_values($inAppIds);
    }

    // Bulk insert in-app notifications
    if (!empty($inAppIds)) {
        $values = [];
        $params = [];
        $storedData = !empty($pushData)
            ? json_encode($pushData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : null;
        foreach ($inAppIds as $userId) {
            $values[] = "(?, ?, ?, ?, ?, NOW())";
            $params[] = $userId;
            $params[] = $type;
            $params[] = $title;
            $params[] = $message;
            $params[] = $storedData;
        }
        $sql = "INSERT INTO notifications (user_id, type, title, message, data, created_at) VALUES " . implode(', ', $values);
        dbExecute($sql, $params);
    }

    // Push notifications
    $pushIds = $userIds;
    if (!$isMandatory) {
        $pushIds = array_filter($userIds, function ($uid) use ($notificationCode) {
            return isUserNotifEnabled((int)$uid, $notificationCode, 'push');
        });
        $pushIds = array_values($pushIds);
    }
    foreach ($pushIds as $uid) {
        try {
            sendPushToUser((int)$uid, $title, $message, $pushData);
        } catch (\Throwable $e) {
            // Push failure should never block the main flow
        }
    }
}

/**
 * Resolve the audience picked in includes/mission-notify-fields.php (All /
 * by Role / by Volunteer Type / by Position) into the matching user rows
 * plus a human-readable label.
 *
 * Shared by sendMissionOpenedNotifications() below and mission-view.php's
 * resend_email action, so the targeting rules — and the guest/visitor
 * exclusion in particular — can never drift between "mission opened" and
 * "resend" the way two hand-rolled copies eventually would.
 *
 * @param  array $post the submitted form data (notify_target, notify_roles[], ...)
 * @return array{volunteers:array, label:string, notify_blocked:bool}
 */
function getMissionNotifyRecipients(array $post): array {
    $notifyTarget = $post['notify_target'] ?? 'all';
    // is_external = 0 excludes guest/partner-org accounts and the
    // single-mission QR visitors layered on that same flag: a new mission of
    // ours is not a call-out they belong in, and a visitor's synthesized
    // @mission-visitor.invalid address hard-fails every send, inflating the
    // failure count and stalling the request on one SMTP timeout each. Same
    // gate mobilization.php and telegram.php already use. It applies to every
    // target below, including the by-role "Εθελοντές" option, which would
    // otherwise still catch them all since both tiers are ROLE_VOLUNTEER.
    $whereFilter  = "is_active = 1 AND deleted_at IS NULL AND is_external = 0";
    $filterParams = [];
    $roles = $vtypes = $positions = [];
    $cohortYear = 0;

    if ($notifyTarget === 'all') {
        // Unfiltered base audience (active, non-deleted, internal users).
    } elseif ($notifyTarget === 'roles') {
        $allowedRoles = [ROLE_SYSTEM_ADMIN, ROLE_DEPARTMENT_ADMIN, ROLE_BRANCH_ADMIN, ROLE_SHIFT_LEADER, ROLE_VOLUNTEER];
        $roles = array_values(array_filter(
            (array)($post['notify_roles'] ?? []),
            fn($r) => is_string($r) && in_array($r, $allowedRoles, true)
        ));
        if (empty($roles)) {
            return [
                'volunteers'     => [],
                'label'          => 'δεν επιλέχθηκε κανένας έγκυρος ρόλος',
                'notify_blocked' => true,
            ];
        }
        $placeholders  = implode(',', array_fill(0, count($roles), '?'));
        $whereFilter  .= " AND role IN ($placeholders)";
        $filterParams  = $roles;
    } elseif ($notifyTarget === 'vtypes') {
        $allowedVtypes = [VTYPE_TRAINEE, VTYPE_RESCUER];
        $vtypes = array_values(array_filter(
            (array)($post['notify_vtypes'] ?? []),
            fn($v) => is_string($v) && in_array($v, $allowedVtypes, true)
        ));
        if (empty($vtypes)) {
            return [
                'volunteers'     => [],
                'label'          => 'δεν επιλέχθηκε κανένας έγκυρος τύπος εθελοντή',
                'notify_blocked' => true,
            ];
        }
        // Trainees only: an optional cohort_year narrows to just one σειρά
        // (e.g. only this year's new trainees, or only last year's — the two
        // overlap Oct-Dec) without excluding RESCUER rows picked alongside,
        // which have no cohort_year of their own.
        $cohortYear = (int) ($post['notify_trainee_cohort_year'] ?? 0);
        if ($cohortYear > 0 && in_array(VTYPE_TRAINEE, $vtypes, true)) {
            $vtypeConditions = [];
            foreach ($vtypes as $vtype) {
                if ($vtype === VTYPE_TRAINEE) {
                    $vtypeConditions[] = "(volunteer_type = ? AND cohort_year = ?)";
                    $filterParams[] = VTYPE_TRAINEE;
                    $filterParams[] = $cohortYear;
                } else {
                    $vtypeConditions[] = "volunteer_type = ?";
                    $filterParams[] = $vtype;
                }
            }
            $whereFilter .= " AND (" . implode(' OR ', $vtypeConditions) . ")";
        } else {
            $placeholders  = implode(',', array_fill(0, count($vtypes), '?'));
            $whereFilter  .= " AND volunteer_type IN ($placeholders)";
            $filterParams  = $vtypes;
        }
    } elseif ($notifyTarget === 'positions') {
        $positions = array_values(array_filter(
            array_map(fn($p) => is_scalar($p) ? (int)$p : 0, (array)($post['notify_positions'] ?? [])),
            fn($p) => $p > 0
        ));
        if (empty($positions)) {
            return [
                'volunteers'     => [],
                'label'          => 'δεν επιλέχθηκε καμία έγκυρη θέση',
                'notify_blocked' => true,
            ];
        }
        $placeholders  = implode(',', array_fill(0, count($positions), '?'));
        $whereFilter  .= " AND position_id IN ($placeholders)";
        $filterParams  = $positions;
    } else {
        return [
            'volunteers'     => [],
            'label'          => 'μη έγκυρη επιλογή παραληπτών',
            'notify_blocked' => true,
        ];
    }

    $volunteers = dbFetchAll(
        "SELECT id, name, email FROM users WHERE $whereFilter",
        $filterParams
    );

    // Human-readable audience, for the caller's flash message
    $targetLabel = 'όλους τους χρήστες';
    if ($notifyTarget === 'roles' && !empty($roles)) {
        $roleLabels = array_map(fn($r) => ROLE_LABELS[$r] ?? $r, $roles);
        $targetLabel = implode(', ', $roleLabels);
    } elseif ($notifyTarget === 'vtypes' && !empty($vtypes)) {
        $vtypeLabels = array_map(function ($v) use ($cohortYear) {
            $label = VOLUNTEER_TYPE_LABELS[$v] ?? $v;
            if ($v === VTYPE_TRAINEE && $cohortYear > 0) {
                $label .= ' (' . cohortLabel($cohortYear) . ')';
            }
            return $label;
        }, $vtypes);
        $targetLabel = implode(', ', $vtypeLabels);
    } elseif ($notifyTarget === 'positions' && !empty($positions)) {
        $posPh = implode(',', array_fill(0, count($positions), '?'));
        $posRows = dbFetchAll(
            "SELECT name FROM volunteer_positions WHERE id IN ($posPh)",
            $positions
        );
        $targetLabel = implode(', ', array_column($posRows, 'name'));
    }

    return ['volunteers' => $volunteers, 'label' => $targetLabel, 'notify_blocked' => false];
}

/**
 * Send the "Νέα Αποστολή" blast for a mission that has just gone live, to the
 * audience picked in includes/mission-notify-fields.php.
 *
 * There are two ways a mission goes live — mission-view.php's Δημοσίευση
 * action on a DRAFT, and mission-form.php saving one straight as Ανοιχτή —
 * and this is the single implementation both call. The caller owns only the
 * decision to notify and the wording of its own flash message; the audience
 * rules, the in-app notification and the email loop live here.
 *
 * The caller passes $post rather than this reading $_POST directly so the
 * field-name contract stays visible at both call sites.
 *
 * @param  array $post     the submitted form data (notify_target, notify_roles[], ...)
 * @return array{sent:int, failed:int, lastError:string, label:string, recipients:int, notify_blocked:bool}
 */
function sendMissionOpenedNotifications(int $missionId, array $mission, array $post): array {
    $audience   = getMissionNotifyRecipients($post);
    $volunteers = $audience['volunteers'];
    $targetLabel = $audience['label'];
    $missionUrl = rtrim(BASE_URL, '/') . '/mission-view.php?id=' . $missionId;
    $appName = getSetting('app_name', 'VolunteerOps');

    $userIds = array_column($volunteers, 'id');
    if (!empty($userIds)) {
        sendBulkNotifications(
            $userIds,
            trainingTitlePrefix($mission) . 'Νέα Αποστολή: ' . $mission['title'],
            'Μια νέα αποστολή δημοσιεύτηκε και αναζητά εθελοντές. Δείτε τις διαθέσιμες βάρδιες.',
            'info',
            '',
            ['url' => 'mission-view.php?id=' . $missionId]
        );
    }

    // $skipped is counted apart from $failed on purpose. A volunteer who has
    // turned this notification off in notification-preferences.php is not a
    // delivery problem, but it used to land in $failed, which then wrote an
    // audit row literally named email_send_error and turned the admin's
    // "mission published" flash into a warning telling them to go read it.
    //
    // $errors collects DISTINCT messages rather than keeping only the last
    // one. With a single $lastError, a batch where five people opted out and
    // one address genuinely bounced reported the opt-out text — whichever
    // happened to come last — and the real bounce vanished.
    $sent = 0; $failed = 0; $skipped = 0; $errors = [];
    foreach ($volunteers as $v) {
        if (!empty($v['email'])) {
            $result = sendNotificationEmail('new_mission', $v['email'], [
                'user_name'           => $v['name'],
                'mission_title'       => trainingTitlePrefix($mission) . $mission['title'],
                'mission_description' => $mission['description'] ?? '',
                'location'            => $mission['location'] ?? 'Θα ανακοινωθεί',
                'start_date'          => formatDate($mission['start_datetime']),
                'end_date'            => formatDate($mission['end_datetime']),
                'mission_url'         => $missionUrl,
                'app_name'            => $appName,
            ]);
            if ($result['success']) {
                $sent++;
            } elseif (!empty($result['skipped'])) {
                $skipped++;
            } else {
                $failed++;
                $msg = (string)($result['message'] ?? 'Unknown error');
                if (!in_array($msg, $errors, true)) {
                    $errors[] = $msg;
                }
            }
        }
    }
    // Only a genuine delivery failure is worth an audit row. Opt-outs are
    // normal operation and used to fill the log with entries named
    // email_send_error that described nothing going wrong.
    if ($failed > 0) {
        logAudit('email_send_error', 'missions', $missionId,
            'Sent:' . $sent . ' Skipped:' . $skipped . ' Failed:' . $failed . ' Errors:' . implode(' | ', $errors));
    }

    return [
        'sent'       => $sent,
        'failed'     => $failed,
        'skipped'    => $skipped,
        'errors'     => $errors,
        // Kept so any caller still reading it kept working; it is now the
        // first distinct real error rather than whatever came last.
        'lastError'  => $errors[0] ?? '',
        'label'          => $targetLabel,
        'recipients'     => count($volunteers),
        'notify_blocked' => !empty($audience['notify_blocked']),
    ];
}

/**
 * The one sentence the three admin flashes use to report the outcome of
 * sendMissionOpenedNotifications() — mission-form.php on both its update and
 * create paths, and mission-view.php when publishing. Lives here so the
 * wording cannot drift between them.
 *
 * Skips are named as what they are and never turn the flash into a warning on
 * their own: a volunteer who switched this notification off in
 * notification-preferences.php is not something the admin needs to act on.
 * Only $failed does that.
 */
function missionNotifySummary(array $notify): string {
    if (!empty($notify['notify_blocked'])) {
        return ' Δεν στάλθηκε email: ' . $notify['label'] . '.';
    }
    $s = ' Emails: ' . (int)$notify['sent'] . ' εστάλησαν σε (' . $notify['label'] . ')';
    if (!empty($notify['skipped'])) {
        $s .= ', ' . (int)$notify['skipped'] . ' παραλείφθηκαν (ρυθμίσεις ειδοποιήσεων χρήστη)';
    }
    if (!empty($notify['failed'])) {
        $s .= ', ' . (int)$notify['failed'] . ' απέτυχαν (δείτε Audit Log)';
    }
    return $s . '.';
}
