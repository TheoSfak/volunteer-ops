<?php
/**
 * VolunteerOps - «Άμεση Κινητοποίηση» with replies.
 *
 * Shared by mobilization.php (admin), mobilization-answer.php (public link),
 * telegram-webhook.php (button presses) and the tests.
 * Design: docs/superpowers/specs/2026-12-23-callout-replies-design.md
 */

if (!defined('VOLUNTEEROPS')) die('Direct access not permitted');

const MOBILIZATION_ANSWERS = [
    'yes'   => 'Έρχομαι',
    'later' => 'Έρχομαι σε 1 ώρα',
    'no'    => 'Δεν μπορώ',
];
const MOBILIZATION_OPEN_HOURS = 24;

/** "This call-out still takes answers", on the database's own clock. */
function mobilizationOpenSql(string $alias = 'b'): string {
    return "({$alias}.closed_at IS NULL AND {$alias}.created_at > NOW() - INTERVAL " . MOBILIZATION_OPEN_HOURS . " HOUR)";
}

function mobilizationAudience(): array {
    return dbFetchAll(
        "SELECT id, name, email, phone, telegram_chat_id FROM users
          WHERE is_active = 1 AND deleted_at IS NULL AND is_external = 0
       ORDER BY name"
    );
}

/** Rows exist before anything is sent: buttons and links refer to them. */
function mobilizationCreate(string $message, ?int $senderId): int {
    $audience = mobilizationAudience();
    $id = (int) dbInsert(
        "INSERT INTO mobilization_broadcasts (message, sent_by, recipients_count, created_at) VALUES (?, ?, ?, NOW())",
        [$message, $senderId, count($audience)]
    );
    foreach ($audience as $user) {
        dbInsert(
            "INSERT INTO mobilization_broadcast_recipients (broadcast_id, user_id, status, token, created_at)
             VALUES (?, ?, 'pending', ?, NOW())",
            [$id, $user['id'], bin2hex(random_bytes(24))]
        );
    }
    return $id;
}

/** @return string 'saved', 'closed' or 'invalid' */
function mobilizationAnswer(int $recipientId, string $answer): string {
    if (!isset(MOBILIZATION_ANSWERS[$answer])) return 'invalid';

    $row = dbFetchOne(
        "SELECT r.id, " . mobilizationOpenSql() . " AS is_open
           FROM mobilization_broadcast_recipients r
           JOIN mobilization_broadcasts b ON b.id = r.broadcast_id
          WHERE r.id = ?",
        [$recipientId]
    );
    if (!$row) return 'invalid';
    if (!(int) $row['is_open']) return 'closed';

    dbExecute(
        "UPDATE mobilization_broadcast_recipients SET answer = ?, answered_at = NOW() WHERE id = ?",
        [$answer, $recipientId]
    );
    return 'saved';
}

function mobilizationFindByToken(string $token): ?array {
    if (!preg_match('/^[0-9a-f]{48}$/', $token)) return null;

    $row = dbFetchOne(
        "SELECT r.id, r.broadcast_id, r.answer, r.answered_at, u.name, b.message, b.created_at,
                " . mobilizationOpenSql() . " AS is_open
           FROM mobilization_broadcast_recipients r
           JOIN mobilization_broadcasts b ON b.id = r.broadcast_id
           JOIN users u ON u.id = r.user_id
          WHERE r.token = ?",
        [$token]
    );
    return $row ?: null;
}

function mobilizationClose(int $broadcastId, ?int $userId): void {
    dbExecute(
        "UPDATE mobilization_broadcasts SET closed_at = NOW(), closed_by = ? WHERE id = ? AND closed_at IS NULL",
        [$userId, $broadcastId]
    );
}

function mobilizationAnswerUrl(string $token): string {
    return rtrim(BASE_URL, '/') . '/mobilization-answer.php?t=' . $token;
}

/** One call-out with everyone it went to: answered first, then by name. */
function mobilizationResults(int $broadcastId): ?array {
    $broadcast = dbFetchOne(
        "SELECT b.*, u.name AS sender_name, " . mobilizationOpenSql() . " AS is_open
           FROM mobilization_broadcasts b
           LEFT JOIN users u ON u.id = b.sent_by
          WHERE b.id = ?",
        [$broadcastId]
    );
    if (!$broadcast) return null;

    $rows = dbFetchAll(
        "SELECT r.id, r.status, r.channel, r.answer, r.answered_at, u.name, u.phone
           FROM mobilization_broadcast_recipients r
           JOIN users u ON u.id = r.user_id
          WHERE r.broadcast_id = ?
       ORDER BY r.answer IS NULL, FIELD(r.answer, 'yes', 'later', 'no'), u.name",
        [$broadcastId]
    );

    $counts = ['yes' => 0, 'later' => 0, 'no' => 0, 'none' => 0];
    foreach ($rows as $row) {
        $counts[$row['answer'] ?? 'none']++;
    }

    return ['broadcast' => $broadcast, 'counts' => $counts, 'rows' => $rows];
}

function mobilizationKeyboard(int $recipientId): array {
    $rows = [];
    foreach (MOBILIZATION_ANSWERS as $key => $label) {
        $rows[] = [['text' => $label, 'callback_data' => "mob:{$recipientId}:{$key}"]];
    }
    return ['inline_keyboard' => $rows];
}

/** A press counts only from the chat the message was sent to. */
function mobilizationAnswerFromTelegram(int $recipientId, string $answer, $chatId): string {
    $linked = dbFetchValue(
        "SELECT u.telegram_chat_id FROM mobilization_broadcast_recipients r
           JOIN users u ON u.id = r.user_id
          WHERE r.id = ?",
        [$recipientId]
    );
    if (!$linked || (string) $linked !== (string) $chatId) return 'invalid';
    return mobilizationAnswer($recipientId, $answer);
}

/** @param callable $api fn(string $method, array $params) */
function mobilizationHandleCallback(array $callback, callable $api): string {
    $chatId = $callback['message']['chat']['id'] ?? null;
    $matched = preg_match('/^mob:(\d{1,10}):(yes|later|no)$/', (string) ($callback['data'] ?? ''), $m);
    $result = ($matched && $chatId !== null)
        ? mobilizationAnswerFromTelegram((int) $m[1], $m[2], $chatId)
        : 'invalid';

    $text = match ($result) {
        'saved'  => '✅ Καταγράφηκε: ' . MOBILIZATION_ANSWERS[$m[2]],
        'closed' => 'Η κινητοποίηση έχει κλείσει',
        default  => 'Η απάντηση δεν καταγράφηκε',
    };
    $api('answerCallbackQuery', ['callback_query_id' => (string) ($callback['id'] ?? ''), 'text' => $text]);

    return $result;
}

function mobilizationTransports(): array {
    return [
        'telegram' => fn($chatId, string $text, ?array $keyboard): ?array => tgApiCall(
            'sendMessage',
            ['chat_id' => $chatId, 'text' => $text] + ($keyboard ? ['reply_markup' => $keyboard] : [])
        ),
        // No notification code, so a call-out cannot be switched off.
        'notify' => function (int $userId, string $title, string $body, string $url): void {
            sendNotification($userId, $title, $body, 'warning', '', ['url' => $url]);
        },
        'email' => fn(string $to, string $subject, string $html): array => sendEmail($to, $subject, $html),
        // Telegram allows about 30 messages a second.
        'pause' => function (): void { usleep(40000); },
    ];
}

function mobilizationMarkSent(int $recipientId, string $channel, bool $delivered): void {
    dbExecute(
        "UPDATE mobilization_broadcast_recipients SET channel = ?, status = ? WHERE id = ?",
        [$channel, $delivered ? 'delivered' : 'failed', $recipientId]
    );
}

/**
 * Telegram first (fast), then notification plus email for everyone else and
 * for Telegram sends that failed.
 *
 * @return array{delivered:int,failed:int}
 */
function mobilizationSend(int $broadcastId, array $transports, bool $useTelegram, bool $useButtons, bool $onlyUnanswered = false): array {
    $message = (string) dbFetchValue("SELECT message FROM mobilization_broadcasts WHERE id = ?", [$broadcastId]);
    $rows = dbFetchAll(
        "SELECT r.id, r.user_id, r.token, u.email, u.telegram_chat_id
           FROM mobilization_broadcast_recipients r
           JOIN users u ON u.id = r.user_id
          WHERE r.broadcast_id = ? AND r.token IS NOT NULL AND u.is_active = 1 AND u.deleted_at IS NULL"
          . ($onlyUnanswered ? " AND r.answer IS NULL" : "") . "
       ORDER BY r.id",
        [$broadcastId]
    );

    $sent = ['delivered' => 0, 'failed' => 0];
    $others = [];

    foreach ($rows as $row) {
        if (!$useTelegram || empty($row['telegram_chat_id'])) {
            $others[] = $row;
            continue;
        }
        $text = $useButtons ? $message : $message . "\n\nΑπαντήστε εδώ: " . mobilizationAnswerUrl($row['token']);
        $result = $transports['telegram']($row['telegram_chat_id'], $text, $useButtons ? mobilizationKeyboard((int) $row['id']) : null);
        $transports['pause']();

        if ($result !== null && !empty($result['ok'])) {
            mobilizationMarkSent((int) $row['id'], 'telegram', true);
            $sent['delivered']++;
            continue;
        }
        if (telegramLinkIsDead($result)) {
            dbExecute(
                "UPDATE users SET telegram_chat_id = NULL, telegram_username = NULL, telegram_linked_at = NULL WHERE id = ?",
                [$row['user_id']]
            );
        }
        $others[] = $row;
    }

    foreach ($others as $row) {
        $url = mobilizationAnswerUrl($row['token']);
        $delivered = false;
        try {
            $transports['notify']((int) $row['user_id'], '🚨 Άμεση Κινητοποίηση', mb_strimwidth($message, 0, 300, '…'), $url);
        } catch (Throwable $e) {
            error_log('Call-out notification failed: ' . $e->getMessage());
        }
        try {
            $html = '<p>' . nl2br(h($message)) . '</p>'
                . '<p><a href="' . h($url) . '" style="display:inline-block;padding:14px 24px;background:#dc3545;color:#fff;text-decoration:none;border-radius:6px;font-weight:bold">Απαντήστε τώρα</a></p>';
            // Push has no delivery receipt, so the status reflects the email.
            $delivered = !empty($transports['email']((string) $row['email'], '🚨 Άμεση Κινητοποίηση', $html)['success']);
        } catch (Throwable $e) {
            error_log('Call-out email failed: ' . $e->getMessage());
        }
        mobilizationMarkSent((int) $row['id'], 'email', $delivered);
        $sent[$delivered ? 'delivered' : 'failed']++;
    }

    dbExecute(
        "UPDATE mobilization_broadcasts SET
            delivered_count = (SELECT COUNT(*) FROM mobilization_broadcast_recipients WHERE broadcast_id = ? AND status = 'delivered'),
            failed_count = (SELECT COUNT(*) FROM mobilization_broadcast_recipients WHERE broadcast_id = ? AND status = 'failed')
          WHERE id = ?",
        [$broadcastId, $broadcastId, $broadcastId]
    );

    return $sent;
}

/** Only a POST saves: mail scanners open every link they see. */
function mobilizationHandleAnswerRequest(string $method, string $token, string $answer): array {
    $row = mobilizationFindByToken($token);
    if (!$row) return ['state' => 'invalid', 'row' => null];

    $saved = false;
    if ($method === 'POST') {
        $saved = mobilizationAnswer((int) $row['id'], $answer) === 'saved';
        $row = mobilizationFindByToken($token);
    }
    $state = $saved ? 'saved' : ((int) $row['is_open'] ? 'form' : 'closed');

    return ['state' => $state, 'row' => $row];
}
