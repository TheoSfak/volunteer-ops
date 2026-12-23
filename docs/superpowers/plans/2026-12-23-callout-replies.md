# Call-out with Replies Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every active internal volunteer gets the «Άμεση Κινητοποίηση» call-out, answers with one tap, and the system admin sees the answers as they arrive.

**Architecture:** All logic lives in a new `includes/functions-mobilization.php`, shared by the admin page, the Telegram webhook, a new public answer page and the tests. Answers are columns on the existing recipients table. Sending takes its transports (Telegram, notification, email) as callables, so tests never touch the network.

**Tech Stack:** PHP 8.2, MySQL/MariaDB (PDO), Bootstrap 5.3, Telegram Bot API, PHPUnit 11.

**Design:** `docs/superpowers/specs/2026-12-23-callout-replies-design.md`

## Global Constraints

- Answers are exactly `yes` «Έρχομαι», `later` «Έρχομαι σε 1 ώρα», `no` «Δεν μπορώ».
- A call-out is open while `closed_at IS NULL` and it is less than 24 hours old.
- Audience: `is_active = 1 AND deleted_at IS NULL AND is_external = 0`.
- Sending and viewing answers: `ROLE_SYSTEM_ADMIN` only.
- Interface text is Greek.
- Migration number is 239; `DB_SCHEMA_VERSION` becomes 239.
- Release is 3.557.0; `config.php` `APP_VERSION` and `sw.js` `CACHE_VERSION` must match (CI checks it).
- No UTF-8 BOM in PHP files (CI checks it).
- Commit messages carry **no** AI attribution or co-author lines.
- Do not push; the owner decides when.
- Run tests with `/c/xampp/php/php.exe vendor/bin/phpunit` (Bash). Database `volunteer_ops_test` already exists locally.

## File Structure

| File | Responsibility |
|---|---|
| `includes/functions-mobilization.php` (new) | Create, send, answer, close and read call-outs |
| `mobilization-answer.php` (new) | Public answer page, markup only |
| `mobilization.php` (rewrite) | Admin: send, history, one call-out's answers |
| `includes/telegram.php` | Button updates, dead-link rule; old broadcast function removed |
| `telegram-webhook.php` | Route button presses |
| `includes/migrations.php`, `sql/schema.sql`, `tests/fixtures/schema-structure.sql`, `config.php` | Migration 239 |
| `bootstrap.php`, `tests/bootstrap.php` | Load the new functions file |

---

### Task 1: Migration 239

**Files:**
- Modify: `includes/migrations.php` (end of the `$migrations` array, after version 238), `config.php:15`, `sql/schema.sql` (the two `mobilization_` tables), `tests/fixtures/schema-structure.sql` (the same two tables)
- Test: `tests/MobilizationSchemaTest.php`

**Interfaces:**
- Produces: `mobilization_broadcast_recipients.channel`, `.token`, `.answer`, `.answered_at`, `status` value `pending`; `mobilization_broadcasts.closed_at`, `.closed_by`.

- [ ] **Step 1: Write the failing test**

`tests/MobilizationSchemaTest.php`:

```php
<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Migration 239: the columns call-out replies are stored in. */
final class MobilizationSchemaTest extends TestCase
{
    /** @return array<string,string> column name => type */
    private function columns(string $table): array
    {
        $out = [];
        foreach (dbFetchAll("SHOW COLUMNS FROM {$table}") as $c) {
            $out[$c['Field']] = $c['Type'];
        }
        return $out;
    }

    public function testRecipientsCanHoldAnAnswer(): void
    {
        $cols = $this->columns('mobilization_broadcast_recipients');
        foreach (['channel', 'token', 'answer', 'answered_at'] as $name) {
            $this->assertArrayHasKey($name, $cols);
        }
        $this->assertStringContainsString("'pending'", $cols['status']);
    }

    public function testBroadcastsCanBeClosed(): void
    {
        $cols = $this->columns('mobilization_broadcasts');
        $this->assertArrayHasKey('closed_at', $cols);
        $this->assertArrayHasKey('closed_by', $cols);
    }
}
```

- [ ] **Step 2: Run it and see it fail**

Run: `/c/xampp/php/php.exe vendor/bin/phpunit --filter MobilizationSchemaTest`
Expected: FAIL, `channel` key missing.

- [ ] **Step 3: Add the migration**

In `includes/migrations.php`, after the closing `],` of version 238 and before the array's closing `];`:

```php
        [
            'version'     => 239,
            'description' => 'Call-out replies: per-recipient answer, channel and answer-link token, and closing of a call-out.',
            'up' => function () {
                dbExecute("ALTER TABLE mobilization_broadcast_recipients MODIFY COLUMN status ENUM('pending','delivered','failed') NOT NULL");
                if (!dbColumnExists('mobilization_broadcast_recipients', 'token')) {
                    dbExecute("ALTER TABLE mobilization_broadcast_recipients
                        ADD COLUMN channel ENUM('telegram','email') NULL,
                        ADD COLUMN token CHAR(48) NULL,
                        ADD COLUMN answer ENUM('yes','later','no') NULL,
                        ADD COLUMN answered_at DATETIME NULL,
                        ADD UNIQUE INDEX idx_mob_recipients_token (token)");
                }
                if (!dbColumnExists('mobilization_broadcasts', 'closed_at')) {
                    dbExecute("ALTER TABLE mobilization_broadcasts
                        ADD COLUMN closed_at DATETIME NULL,
                        ADD COLUMN closed_by INT UNSIGNED NULL");
                }
            },
        ],
```

In `config.php`: `define('DB_SCHEMA_VERSION', 239);`

- [ ] **Step 4: Update the two schema files**

In `sql/schema.sql`, inside `mobilization_broadcasts`, after the `created_at` line add:

```sql
    `closed_at` DATETIME NULL,
    `closed_by` INT UNSIGNED NULL,
```

In `mobilization_broadcast_recipients`, replace the `status` line with:

```sql
    `status` ENUM('pending','delivered','failed') NOT NULL,
    `channel` ENUM('telegram','email') NULL,
    `token` CHAR(48) NULL,
    `answer` ENUM('yes','later','no') NULL,
    `answered_at` DATETIME NULL,
```

and after its `INDEX idx_mob_recipients_broadcast` line add (with a comma on the line before):

```sql
    UNIQUE INDEX `idx_mob_recipients_token` (`token`)
```

In `tests/fixtures/schema-structure.sql`, in `mobilization_broadcasts` after `created_at`:

```sql
  `closed_at` datetime DEFAULT NULL,
  `closed_by` int(10) unsigned DEFAULT NULL,
```

In `mobilization_broadcast_recipients`, replace the `status` line with:

```sql
  `status` enum('pending','delivered','failed') NOT NULL,
  `channel` enum('telegram','email') DEFAULT NULL,
  `token` char(48) DEFAULT NULL,
  `answer` enum('yes','later','no') DEFAULT NULL,
  `answered_at` datetime DEFAULT NULL,
```

and after its `PRIMARY KEY` line:

```sql
  UNIQUE KEY `idx_mob_recipients_token` (`token`),
```

- [ ] **Step 5: Migrate the test database and run**

Run: `/c/xampp/php/php.exe tests/migrate-fixture.php`
Expected: `fixture schema: … (target 239)` with exit code 0.

Run: `/c/xampp/php/php.exe vendor/bin/phpunit --filter 'MobilizationSchemaTest|MigrationVersionsTest|MigrationsRunnerTest|FreshInstallTest'`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add includes/migrations.php config.php sql/schema.sql tests/fixtures/schema-structure.sql tests/MobilizationSchemaTest.php
git commit -m "feat: columns for call-out replies (migration 239)"
```

---

### Task 2: Creating, answering and closing a call-out

**Files:**
- Create: `includes/functions-mobilization.php`
- Modify: `bootstrap.php` (after the `functions-board-links.php` require), `tests/bootstrap.php` (same place)
- Test: `tests/MobilizationTest.php`

**Interfaces:**
- Consumes: the columns from Task 1.
- Produces:
  - `MOBILIZATION_ANSWERS` (array key => label)
  - `mobilizationOpenSql(string $alias = 'b'): string`
  - `mobilizationAudience(): array` of `id, name, email, phone, telegram_chat_id`
  - `mobilizationCreate(string $message, ?int $senderId): int`
  - `mobilizationAnswer(int $recipientId, string $answer): string` — `saved`, `closed` or `invalid`
  - `mobilizationFindByToken(string $token): ?array` — `id, broadcast_id, answer, answered_at, name, message, created_at, is_open`
  - `mobilizationClose(int $broadcastId, ?int $userId): void`
  - `mobilizationAnswerUrl(string $token): string`
  - `mobilizationResults(int $broadcastId): ?array` — `['broadcast'=>…, 'counts'=>['yes','later','no','none'], 'rows'=>[…]]`

- [ ] **Step 1: Write the failing test**

`tests/MobilizationTest.php`:

```php
<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Call-out replies. Runs inside a transaction that is always rolled back.
 */
final class MobilizationTest extends TestCase
{
    private int $userId;

    protected function setUp(): void
    {
        db()->beginTransaction();
        $this->userId = $this->user();
    }

    protected function tearDown(): void
    {
        db()->rollBack();
    }

    private function user(?int $chatId = null, int $external = 0, int $active = 1): int
    {
        return (int) dbInsert(
            "INSERT INTO users (name, email, password, role, phone, telegram_chat_id, is_external, is_active)
             VALUES (?, ?, 'x', 'VOLUNTEER', '6900000000', ?, ?, ?)",
            ['Εθελοντής Τεστ', 'mob-' . uniqid('', true) . '@example.test', $chatId, $external, $active]
        );
    }

    /** @return array<string,mixed> the recipient row of one user */
    private function row(int $broadcastId, int $userId): array
    {
        $row = dbFetchOne(
            "SELECT * FROM mobilization_broadcast_recipients WHERE broadcast_id = ? AND user_id = ?",
            [$broadcastId, $userId]
        );
        $this->assertNotFalse($row);
        return $row;
    }

    public function testCreateAddsAPendingRowWithATokenPerActiveInternalVolunteer(): void
    {
        $guest = $this->user(null, 1);
        $inactive = $this->user(null, 0, 0);
        $id = mobilizationCreate('Ελάτε', $this->userId);

        $row = $this->row($id, $this->userId);
        $this->assertSame('pending', $row['status']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{48}$/', $row['token']);
        foreach ([$guest, $inactive] as $excluded) {
            $this->assertSame(0, (int) dbFetchValue(
                "SELECT COUNT(*) FROM mobilization_broadcast_recipients WHERE broadcast_id = ? AND user_id = ?",
                [$id, $excluded]
            ));
        }
    }

    public function testAnAnswerIsSavedAndCanBeChanged(): void
    {
        $id = mobilizationCreate('Ελάτε', $this->userId);
        $recipient = (int) $this->row($id, $this->userId)['id'];

        $this->assertSame('saved', mobilizationAnswer($recipient, 'yes'));
        $this->assertSame('saved', mobilizationAnswer($recipient, 'no'));
        $this->assertSame('no', $this->row($id, $this->userId)['answer']);
    }

    public function testAnUnknownAnswerIsRefused(): void
    {
        $id = mobilizationCreate('Ελάτε', $this->userId);
        $this->assertSame('invalid', mobilizationAnswer((int) $this->row($id, $this->userId)['id'], 'maybe'));
    }

    public function testNoAnswerAfterClosing(): void
    {
        $id = mobilizationCreate('Ελάτε', $this->userId);
        mobilizationClose($id, $this->userId);
        $this->assertSame('closed', mobilizationAnswer((int) $this->row($id, $this->userId)['id'], 'yes'));
        $this->assertNull($this->row($id, $this->userId)['answer']);
    }

    public function testNoAnswerAfter24Hours(): void
    {
        $id = mobilizationCreate('Ελάτε', $this->userId);
        dbExecute("UPDATE mobilization_broadcasts SET created_at = NOW() - INTERVAL 25 HOUR WHERE id = ?", [$id]);
        $this->assertSame('closed', mobilizationAnswer((int) $this->row($id, $this->userId)['id'], 'yes'));
    }

    public function testTokenLookup(): void
    {
        $id = mobilizationCreate('Ελάτε', $this->userId);
        $found = mobilizationFindByToken($this->row($id, $this->userId)['token']);
        $this->assertSame('Ελάτε', $found['message']);
        $this->assertSame(1, (int) $found['is_open']);
        $this->assertNull(mobilizationFindByToken(str_repeat('0', 48)));
        $this->assertNull(mobilizationFindByToken('not-a-token'));
    }

    public function testResultsCountEveryAnswer(): void
    {
        $other = $this->user();
        $id = mobilizationCreate('Ελάτε', $this->userId);
        $before = mobilizationResults($id)['counts'];
        mobilizationAnswer((int) $this->row($id, $this->userId)['id'], 'yes');
        mobilizationAnswer((int) $this->row($id, $other)['id'], 'later');
        $after = mobilizationResults($id)['counts'];

        $this->assertSame(1, $after['yes']);
        $this->assertSame(1, $after['later']);
        $this->assertSame($before['none'] - 2, $after['none']);
        $this->assertNull(mobilizationResults(999999999));
    }
}
```

- [ ] **Step 2: Run it and see it fail**

Run: `/c/xampp/php/php.exe vendor/bin/phpunit --filter MobilizationTest`
Expected: ERROR, `Call to undefined function mobilizationCreate()`.

- [ ] **Step 3: Write `includes/functions-mobilization.php`**

```php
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
```

- [ ] **Step 4: Load it**

In both `bootstrap.php` and `tests/bootstrap.php`, after the `functions-board-links.php` line:

```php
require_once __DIR__ . '/includes/functions-mobilization.php';
```

(in `tests/bootstrap.php` the path is `__DIR__ . '/../includes/functions-mobilization.php'`).

- [ ] **Step 5: Run the tests**

Run: `/c/xampp/php/php.exe vendor/bin/phpunit --filter MobilizationTest`
Expected: PASS, 7 tests.

- [ ] **Step 6: Commit**

```bash
git add includes/functions-mobilization.php bootstrap.php tests/bootstrap.php tests/MobilizationTest.php
git commit -m "feat: create, answer and close a call-out"
```

---

### Task 3: Telegram dead-link rule and button updates

**Files:**
- Modify: `includes/telegram.php` (`registerTelegramWebhook()` and two new functions), `tests/bootstrap.php`
- Test: `tests/TelegramButtonsTest.php`

**Interfaces:**
- Produces:
  - `telegramLinkIsDead(?array $result): bool`
  - `telegramEnsureButtonUpdates(?callable $register = null): bool`
  - setting `telegram_webhook_updates` = `message,callback_query`

- [ ] **Step 1: Write the failing test**

`tests/TelegramButtonsTest.php`:

```php
<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class TelegramButtonsTest extends TestCase
{
    protected function setUp(): void
    {
        db()->beginTransaction();
        dbExecute("DELETE FROM settings WHERE setting_key = 'telegram_webhook_updates'");
    }

    protected function tearDown(): void
    {
        db()->rollBack();
    }

    public function testOnlyBlockedOrMissingChatsAreDeadLinks(): void
    {
        $this->assertTrue(telegramLinkIsDead(['ok' => false, 'error_code' => 403]));
        $this->assertTrue(telegramLinkIsDead(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found']));
        $this->assertFalse(telegramLinkIsDead(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: BUTTON_DATA_INVALID']));
        $this->assertFalse(telegramLinkIsDead(['ok' => true]));
        $this->assertFalse(telegramLinkIsDead(null));
    }

    public function testRegistersAgainOnlyWhileTheSettingIsMissing(): void
    {
        $calls = 0;
        $register = function () use (&$calls) { $calls++; return ['ok' => false]; };
        $this->assertFalse(telegramEnsureButtonUpdates($register));
        $this->assertSame(1, $calls);

        dbExecute("INSERT INTO settings (setting_key, setting_value, created_at, updated_at) VALUES ('telegram_webhook_updates', 'message,callback_query', NOW(), NOW())");
        $this->assertTrue(telegramEnsureButtonUpdates($register));
        $this->assertSame(1, $calls);
    }
}
```

In `tests/bootstrap.php`, after the `webpush.php` require:

```php
require_once __DIR__ . '/../includes/telegram.php';
```

- [ ] **Step 2: Run it and see it fail**

Run: `/c/xampp/php/php.exe vendor/bin/phpunit --filter TelegramButtonsTest`
Expected: ERROR, undefined function `telegramLinkIsDead()`.

- [ ] **Step 3: Implement**

In `includes/telegram.php`, below the file docblock's `if (!defined(...))` line:

```php
const TELEGRAM_ALLOWED_UPDATES = ['message', 'callback_query'];

/**
 * Whether a sendMessage answer means the volunteer's link is gone. Not every
 * 400: a malformed button or an over-long text is our fault, and clearing on
 * it would unlink everyone at once.
 */
function telegramLinkIsDead(?array $result): bool {
    if ($result === null || !empty($result['ok'])) return false;
    $code = (int) ($result['error_code'] ?? 0);
    if ($code === 403) return true;
    return $code === 400 && stripos((string) ($result['description'] ?? ''), 'chat not found') !== false;
}

/**
 * True when Telegram is sending us button presses. A bot linked before buttons
 * existed only sends messages until the webhook is registered again.
 */
function telegramEnsureButtonUpdates(?callable $register = null): bool {
    $current = dbFetchValue("SELECT setting_value FROM settings WHERE setting_key = 'telegram_webhook_updates'");
    if ($current === implode(',', TELEGRAM_ALLOWED_UPDATES)) return true;

    $result = ($register ?? 'registerTelegramWebhook')();
    return !empty($result['ok']);
}
```

In `registerTelegramWebhook()`, replace from `$result = tgApiCall('setWebhook', [` to the end of the function with:

```php
    $result = tgApiCall('setWebhook', [
        'url' => $url,
        'secret_token' => $secret,
        'allowed_updates' => TELEGRAM_ALLOWED_UPDATES,
    ], $tokenOverride);

    $ok = $result !== null && !empty($result['ok']);
    if ($ok) {
        dbExecute(
            "INSERT INTO settings (setting_key, setting_value, created_at, updated_at) VALUES ('telegram_webhook_updates', ?, NOW(), NOW())
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
            [implode(',', TELEGRAM_ALLOWED_UPDATES)]
        );
    } else {
        // A new bot token that failed to register must not look ready.
        dbExecute("DELETE FROM settings WHERE setting_key = 'telegram_webhook_updates'");
    }

    return [
        'ok' => $ok,
        'description' => $result['description'] ?? ($result === null ? 'Δεν ελήφθη απάντηση από το Telegram (πρόβλημα δικτύου).' : ''),
        'url' => $url,
    ];
}
```

- [ ] **Step 4: Run the tests**

Run: `/c/xampp/php/php.exe vendor/bin/phpunit --filter TelegramButtonsTest`
Expected: PASS, 2 tests.

- [ ] **Step 5: Commit**

```bash
git add includes/telegram.php tests/bootstrap.php tests/TelegramButtonsTest.php
git commit -m "feat: ask Telegram for button presses; unlink only dead chats"
```

---

### Task 4: Button presses

**Files:**
- Modify: `includes/functions-mobilization.php`, `telegram-webhook.php`
- Test: `tests/MobilizationTest.php`

**Interfaces:**
- Consumes: `mobilizationAnswer()`, `MOBILIZATION_ANSWERS`, `tgApiCall()`.
- Produces:
  - `mobilizationKeyboard(int $recipientId): array`
  - `mobilizationAnswerFromTelegram(int $recipientId, string $answer, $chatId): string`
  - `mobilizationHandleCallback(array $callback, callable $api): string`

- [ ] **Step 1: Add the failing tests** to `tests/MobilizationTest.php`

```php
    public function testKeyboardHasTheThreeAnswers(): void
    {
        $rows = mobilizationKeyboard(12)['inline_keyboard'];
        $this->assertSame(
            ['mob:12:yes', 'mob:12:later', 'mob:12:no'],
            array_map(fn($r) => $r[0]['callback_data'], $rows)
        );
    }

    public function testAPressFromTheRecipientsChatIsSaved(): void
    {
        $chat = random_int(1_000_000_000, 2_000_000_000);
        $user = $this->user($chat);
        $id = mobilizationCreate('Ελάτε', $this->userId);
        $recipient = (int) $this->row($id, $user)['id'];
        $sent = [];

        $outcome = mobilizationHandleCallback(
            ['id' => 'q1', 'data' => "mob:{$recipient}:later", 'message' => ['chat' => ['id' => $chat]]],
            function (string $method, array $params) use (&$sent) { $sent[] = [$method, $params]; }
        );

        $this->assertSame('saved', $outcome);
        $this->assertSame('later', $this->row($id, $user)['answer']);
        $this->assertSame('answerCallbackQuery', $sent[0][0]);
        $this->assertSame('q1', $sent[0][1]['callback_query_id']);
    }

    public function testAPressFromAnotherChatIsRefused(): void
    {
        $user = $this->user(random_int(1_000_000_000, 2_000_000_000));
        $id = mobilizationCreate('Ελάτε', $this->userId);
        $recipient = (int) $this->row($id, $user)['id'];

        $this->assertSame('invalid', mobilizationAnswerFromTelegram($recipient, 'yes', 42));
        $this->assertNull($this->row($id, $user)['answer']);
    }
```

- [ ] **Step 2: Run and see them fail**

Run: `/c/xampp/php/php.exe vendor/bin/phpunit --filter MobilizationTest`
Expected: 3 errors, undefined functions.

- [ ] **Step 3: Append to `includes/functions-mobilization.php`**

```php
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
```

- [ ] **Step 4: Route presses in `telegram-webhook.php`**

Directly after `$update = json_decode(file_get_contents('php://input'), true);`:

```php
if (!empty($update['callback_query'])) {
    $callback = $update['callback_query'];
    $result = mobilizationHandleCallback($callback, 'tgApiCall');
    logAudit('telegram_webhook_message', null, null, [
        'chat_id' => $callback['message']['chat']['id'] ?? null,
        'text' => mb_substr((string) ($callback['data'] ?? ''), 0, 200),
        'outcome' => 'callback:' . $result,
    ]);
    echo json_encode(['ok' => true]);
    exit;
}
```

In the file docblock, replace "The only update this currently handles is "/start <token>"" with "It handles button presses on a call-out (callback_query) and "/start <token>"".

- [ ] **Step 5: Run tests and lint**

Run: `/c/xampp/php/php.exe vendor/bin/phpunit --filter MobilizationTest`
Expected: PASS, 10 tests.
Run: `/c/xampp/php/php.exe -l telegram-webhook.php`
Expected: `No syntax errors detected`.

- [ ] **Step 6: Commit**

```bash
git add includes/functions-mobilization.php telegram-webhook.php tests/MobilizationTest.php
git commit -m "feat: answer a call-out from Telegram buttons"
```

---

### Task 5: Sending

**Files:**
- Modify: `includes/functions-mobilization.php`
- Test: `tests/MobilizationTest.php`

**Interfaces:**
- Consumes: `mobilizationKeyboard()`, `mobilizationAnswerUrl()`, `telegramLinkIsDead()`, `sendNotification()`, `sendEmail()`, `tgApiCall()`.
- Produces:
  - `mobilizationTransports(): array` with keys `telegram`, `notify`, `email`, `pause`
  - `mobilizationSend(int $broadcastId, array $transports, bool $useTelegram, bool $useButtons, bool $onlyUnanswered = false): array{delivered:int,failed:int}`

- [ ] **Step 1: Add the failing tests** to `tests/MobilizationTest.php`

```php
    /** Transports that record instead of sending. */
    private function fakes(array &$log, ?array $telegramReply = ['ok' => true]): array
    {
        return [
            'telegram' => function ($chatId, string $text, ?array $keyboard) use (&$log, $telegramReply) {
                $log['telegram'][$chatId] = ['text' => $text, 'keyboard' => $keyboard];
                return $telegramReply;
            },
            'notify' => function (int $userId, string $title, string $body, string $url) use (&$log) {
                $log['notify'][$userId] = $url;
            },
            'email' => function (string $to, string $subject, string $html) use (&$log) {
                $log['email'][$to] = $html;
                return ['success' => true];
            },
            'pause' => function () {},
        ];
    }

    private function emailOf(int $userId): string
    {
        return (string) dbFetchValue("SELECT email FROM users WHERE id = ?", [$userId]);
    }

    public function testTelegramGetsButtonsAndOthersGetNotificationAndEmail(): void
    {
        $chat = random_int(1_000_000_000, 2_000_000_000);
        $linked = $this->user($chat);
        $id = mobilizationCreate('Ελάτε', $this->userId);
        $log = [];

        mobilizationSend($id, $this->fakes($log), true, true);

        $this->assertNotNull($log['telegram'][$chat]['keyboard']);
        $this->assertArrayNotHasKey($linked, $log['notify']);
        $this->assertStringContainsString('mobilization-answer.php?t=', $log['notify'][$this->userId]);
        $this->assertStringContainsString($this->row($id, $this->userId)['token'], $log['email'][$this->emailOf($this->userId)]);
        $this->assertSame('telegram', $this->row($id, $linked)['channel']);
        $this->assertSame('email', $this->row($id, $this->userId)['channel']);
        $this->assertSame('delivered', $this->row($id, $this->userId)['status']);
    }

    public function testWithoutButtonsTheLinkIsInTheText(): void
    {
        $chat = random_int(1_000_000_000, 2_000_000_000);
        $this->user($chat);
        $id = mobilizationCreate('Ελάτε', $this->userId);
        $log = [];

        mobilizationSend($id, $this->fakes($log), true, false);

        $this->assertNull($log['telegram'][$chat]['keyboard']);
        $this->assertStringContainsString('mobilization-answer.php?t=', $log['telegram'][$chat]['text']);
    }

    public function testABlockedChatIsUnlinkedAndFallsBackToEmail(): void
    {
        $user = $this->user(random_int(1_000_000_000, 2_000_000_000));
        $id = mobilizationCreate('Ελάτε', $this->userId);
        $log = [];

        mobilizationSend($id, $this->fakes($log, ['ok' => false, 'error_code' => 403]), true, true);

        $this->assertSame('email', $this->row($id, $user)['channel']);
        $this->assertArrayHasKey($this->emailOf($user), $log['email']);
        $this->assertNull(dbFetchValue("SELECT telegram_chat_id FROM users WHERE id = ?", [$user]));
    }

    public function testAReminderSkipsThoseWhoAnswered(): void
    {
        $other = $this->user();
        $id = mobilizationCreate('Ελάτε', $this->userId);
        mobilizationAnswer((int) $this->row($id, $this->userId)['id'], 'yes');
        $log = [];

        mobilizationSend($id, $this->fakes($log), false, false, true);

        $this->assertArrayNotHasKey($this->userId, $log['notify']);
        $this->assertArrayHasKey($other, $log['notify']);
    }
```

- [ ] **Step 2: Run and see them fail**

Run: `/c/xampp/php/php.exe vendor/bin/phpunit --filter MobilizationTest`
Expected: 4 errors, undefined function `mobilizationSend()`.

- [ ] **Step 3: Append to `includes/functions-mobilization.php`**

```php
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
          WHERE r.broadcast_id = ? AND r.token IS NOT NULL"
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
```

- [ ] **Step 4: Run the tests**

Run: `/c/xampp/php/php.exe vendor/bin/phpunit --filter MobilizationTest`
Expected: PASS, 14 tests.

- [ ] **Step 5: Commit**

```bash
git add includes/functions-mobilization.php tests/MobilizationTest.php
git commit -m "feat: send a call-out by Telegram, notification and email"
```

---

### Task 6: Answer page

**Files:**
- Modify: `includes/functions-mobilization.php`
- Create: `mobilization-answer.php`
- Test: `tests/MobilizationTest.php`

**Interfaces:**
- Consumes: `mobilizationFindByToken()`, `mobilizationAnswer()`.
- Produces: `mobilizationHandleAnswerRequest(string $method, string $token, string $answer): array{state:string,row:?array}` where `state` is `invalid`, `form`, `saved` or `closed`.

- [ ] **Step 1: Add the failing tests**

```php
    public function testOpeningTheAnswerPageSavesNothing(): void
    {
        $id = mobilizationCreate('Ελάτε', $this->userId);
        $token = $this->row($id, $this->userId)['token'];

        $this->assertSame('form', mobilizationHandleAnswerRequest('GET', $token, 'yes')['state']);
        $this->assertNull($this->row($id, $this->userId)['answer']);
    }

    public function testPostingSavesAndAClosedCallOutDoesNot(): void
    {
        $id = mobilizationCreate('Ελάτε', $this->userId);
        $token = $this->row($id, $this->userId)['token'];

        $this->assertSame('saved', mobilizationHandleAnswerRequest('POST', $token, 'yes')['state']);
        mobilizationClose($id, $this->userId);
        $this->assertSame('closed', mobilizationHandleAnswerRequest('POST', $token, 'no')['state']);
        $this->assertSame('yes', $this->row($id, $this->userId)['answer']);
    }

    public function testAnUnknownTokenIsInvalid(): void
    {
        $this->assertSame('invalid', mobilizationHandleAnswerRequest('POST', str_repeat('a', 48), 'yes')['state']);
    }
```

- [ ] **Step 2: Run and see them fail**

Run: `/c/xampp/php/php.exe vendor/bin/phpunit --filter MobilizationTest`
Expected: 3 errors, undefined function.

- [ ] **Step 3: Append to `includes/functions-mobilization.php`**

```php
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
```

- [ ] **Step 4: Create `mobilization-answer.php`**

```php
<?php
/**
 * VolunteerOps - Answer a call-out (PUBLIC - no login required)
 *
 * URL: /mobilization-answer.php?t=TOKEN
 *
 * The token is the whole access control, so there is no CSRF field: whoever
 * can forge the request already holds what the form itself would need.
 */
require_once __DIR__ . '/bootstrap.php';

// Public page: ?t[]=x must be an invalid link, not a TypeError.
$token = is_string($_GET['t'] ?? null) ? $_GET['t'] : '';
$answer = is_string($_POST['answer'] ?? null) ? $_POST['answer'] : '';
$view = mobilizationHandleAnswerRequest($_SERVER['REQUEST_METHOD'] ?? 'GET', $token, $answer);
$row = $view['row'];
$styles = ['yes' => 'success', 'later' => 'warning', 'no' => 'secondary'];
header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="el">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Άμεση Κινητοποίηση</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" integrity="sha384-T3c6CoIi6uLrA9TneNEoa7RxnatzjcDSCmG1MXxSR1GAsXEV/Dwwykc2MPK8M2HN" crossorigin="anonymous">
    <style>body { background: #f4f6f9; } .card { max-width: 480px; }</style>
</head>
<body>
<div class="container py-4">
    <div class="card shadow-sm border-0 mx-auto">
        <div class="card-body p-4">
        <?php if ($view['state'] === 'invalid'): ?>
            <h1 class="h5 mb-0">Ο σύνδεσμος δεν είναι έγκυρος.</h1>
        <?php else: ?>
            <h1 class="h4 text-danger">🚨 Άμεση Κινητοποίηση</h1>
            <p class="text-muted mb-2"><?= h($row['name']) ?> · <?= formatDateTime($row['created_at']) ?></p>
            <p class="fs-5"><?= nl2br(h($row['message'])) ?></p>

            <?php if ($view['state'] === 'saved'): ?>
            <div class="alert alert-success">✅ Η απάντησή σας καταγράφηκε.</div>
            <?php elseif ($view['state'] === 'closed'): ?>
            <div class="alert alert-secondary">Η κινητοποίηση έχει κλείσει.</div>
            <?php endif; ?>

            <?php if ($row['answer']): ?>
            <p>Η απάντησή σας: <strong><?= h(MOBILIZATION_ANSWERS[$row['answer']]) ?></strong></p>
            <?php endif; ?>

            <?php if ((int) $row['is_open']): ?>
            <form method="post" action="mobilization-answer.php?t=<?= h($token) ?>" class="d-grid gap-3">
                <?php foreach (MOBILIZATION_ANSWERS as $key => $label): ?>
                <button type="submit" name="answer" value="<?= h($key) ?>"
                        class="btn btn-lg btn-<?= $row['answer'] === $key ? '' : 'outline-' ?><?= $styles[$key] ?>"><?= h($label) ?></button>
                <?php endforeach; ?>
            </form>
            <?php endif; ?>
        <?php endif; ?>
        </div>
    </div>
</div>
</body>
</html>
```

- [ ] **Step 5: Run tests and lint**

Run: `/c/xampp/php/php.exe vendor/bin/phpunit --filter MobilizationTest`
Expected: PASS, 17 tests.
Run: `/c/xampp/php/php.exe -l mobilization-answer.php`
Expected: `No syntax errors detected`.

- [ ] **Step 6: Commit**

```bash
git add includes/functions-mobilization.php mobilization-answer.php tests/MobilizationTest.php
git commit -m "feat: public page to answer a call-out"
```

---

### Task 7: Admin page

**Files:**
- Rewrite: `mobilization.php`
- Modify: `includes/telegram.php` (delete `sendTelegramBroadcast()` and its docblock)
- Test: `tests/MobilizationPageSourceTest.php`

**Interfaces:**
- Consumes: everything from Tasks 2–6.

- [ ] **Step 1: Write the failing test**

`tests/MobilizationPageSourceTest.php`:

```php
<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class MobilizationPageSourceTest extends TestCase
{
    private function source(string $file): string
    {
        return (string) file_get_contents(__DIR__ . '/../' . $file);
    }

    public function testThePageStaysSystemAdminOnlyAndChecksCsrf(): void
    {
        $src = $this->source('mobilization.php');
        $this->assertStringContainsString('requireRole([ROLE_SYSTEM_ADMIN])', $src);
        $this->assertStringContainsString('verifyCsrf()', $src);
    }

    public function testThePageSendsThroughTheSharedFunctions(): void
    {
        $src = $this->source('mobilization.php');
        $this->assertStringContainsString('mobilizationCreate(', $src);
        $this->assertStringContainsString('mobilizationSend(', $src);
        $this->assertStringNotContainsString('sendTelegramBroadcast', $src . $this->source('includes/telegram.php'));
    }
}
```

- [ ] **Step 2: Run and see it fail**

Run: `/c/xampp/php/php.exe vendor/bin/phpunit --filter MobilizationPageSourceTest`
Expected: second test FAILS.

- [ ] **Step 3: Replace `mobilization.php`**

```php
<?php
/**
 * VolunteerOps - Άμεση Κινητοποίηση
 * The system admin calls every active volunteer and sees who is coming:
 * Telegram with answer buttons, notification and email for the rest.
 * Org-wide, not tied to a mission.
 */
require_once __DIR__ . '/bootstrap.php';
requireRole([ROLE_SYSTEM_ADMIN]);

$pageTitle = 'Άμεση Κινητοποίηση';
$currentPage = 'mobilization';

/** Sends (or reminds) and reports the outcome as a flash message. */
function mobilizationDispatch(int $id, bool $onlyUnanswered): void {
    // Must finish even if the tab is closed right after confirming.
    set_time_limit(0);
    ignore_user_abort(true);

    $useTelegram = isTelegramConfigured();
    $useButtons = $useTelegram && telegramEnsureButtonUpdates();
    $sent = mobilizationSend($id, mobilizationTransports(), $useTelegram, $useButtons, $onlyUnanswered);

    $text = "Στάλθηκε σε {$sent['delivered']} εθελοντές.";
    if ($sent['failed'] > 0) {
        $text .= " Σε {$sent['failed']} απέτυχε: καλέστε τους τηλεφωνικά.";
    }
    if ($useTelegram && !$useButtons) {
        $text .= ' Το Telegram δεν δέχτηκε τα κουμπιά απάντησης, στάλθηκε σύνδεσμος.';
    }
    setFlash($sent['failed'] > 0 || ($useTelegram && !$useButtons) ? 'warning' : 'success', $text);
}

/** The part of a call-out's view that refreshes while it is open. */
function mobilizationRenderResults(array $results): void {
    $open = (int) $results['broadcast']['is_open'];
    $counts = $results['counts'];
    $boxes = [
        'yes' => [MOBILIZATION_ANSWERS['yes'], 'success'],
        'later' => [MOBILIZATION_ANSWERS['later'], 'warning'],
        'no' => [MOBILIZATION_ANSWERS['no'], 'secondary'],
        'none' => ['Χωρίς απάντηση', 'danger'],
    ];
    ?>
    <div data-open="<?= $open ?>">
        <div class="row g-2 mb-3">
            <?php foreach ($boxes as $key => [$label, $style]): ?>
            <div class="col-6 col-md-3">
                <div class="card border-<?= $style ?> text-center py-2">
                    <div class="fs-2 fw-bold"><?= (int) $counts[$key] ?></div>
                    <div class="small"><?= h($label) ?></div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <div class="card shadow-sm">
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead class="table-light">
                        <tr><th>Όνομα</th><th>Τηλέφωνο</th><th>Απάντηση</th><th>Αποστολή</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($results['rows'] as $r): ?>
                        <tr>
                            <td><?= h($r['name']) ?></td>
                            <td><?php if ($r['phone']): ?><a href="tel:<?= h($r['phone']) ?>"><?= h($r['phone']) ?></a><?php else: ?>—<?php endif; ?></td>
                            <td>
                                <?php if ($r['answer']): ?>
                                <span class="badge bg-<?= $boxes[$r['answer']][1] ?>"><?= h(MOBILIZATION_ANSWERS[$r['answer']]) ?></span>
                                <span class="text-muted small"><?= formatDateTime($r['answered_at'], 'H:i') ?></span>
                                <?php else: ?>—<?php endif; ?>
                            </td>
                            <td class="small">
                                <?= $r['channel'] === 'telegram' ? 'Telegram' : ($r['channel'] === 'email' ? 'Email' : '') ?>
                                <?php if ($r['status'] === 'failed'): ?><span class="badge bg-danger">Απέτυχε</span>
                                <?php elseif ($r['status'] === 'pending'): ?><span class="badge bg-light text-dark">Σε αναμονή</span><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php
}

if (isPost()) {
    verifyCsrf();
    $action = post('action');
    $id = (int) post('id');

    if ($action === 'send') {
        $message = trim(post('message'));
        if ($message === '') {
            setFlash('error', 'Το μήνυμα είναι υποχρεωτικό.');
            redirect('mobilization.php');
        }
        $id = mobilizationCreate($message, getCurrentUserId());
        logAudit('mobilization_send', 'mobilization_broadcasts', $id);
        mobilizationDispatch($id, false);
        redirect('mobilization.php?id=' . $id);
    } elseif ($action === 'remind') {
        $results = mobilizationResults($id);
        if ($results && (int) $results['broadcast']['is_open']) {
            logAudit('mobilization_remind', 'mobilization_broadcasts', $id);
            mobilizationDispatch($id, true);
        }
        redirect('mobilization.php?id=' . $id);
    } elseif ($action === 'close') {
        mobilizationClose($id, getCurrentUserId());
        logAudit('mobilization_close', 'mobilization_broadcasts', $id);
        setFlash('success', 'Η κινητοποίηση έκλεισε.');
        redirect('mobilization.php?id=' . $id);
    } elseif ($action === 'delete') {
        dbExecute("DELETE FROM mobilization_broadcasts WHERE id = ?", [$id]);
        logAudit('mobilization_delete', 'mobilization_broadcasts', $id);
        setFlash('success', 'Η κινητοποίηση διαγράφηκε από το ιστορικό.');
    }
    redirect('mobilization.php');
}

$viewId = (int) get('id');
$view = $viewId ? mobilizationResults($viewId) : null;

if ($view && get('poll')) {
    mobilizationRenderResults($view);
    exit;
}

$audience = mobilizationAudience();
$total = count($audience);
$viaTelegram = isTelegramConfigured()
    ? count(array_filter($audience, fn($u) => !empty($u['telegram_chat_id'])))
    : 0;
$viaEmail = $total - $viaTelegram;

include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
    <h1 class="h3 mb-0"><i class="bi bi-broadcast me-2"></i><?= h($pageTitle) ?></h1>
    <?php if ($view): ?><a class="btn btn-outline-secondary" href="mobilization.php">← Ιστορικό</a><?php endif; ?>
</div>

<?= displayFlash() ?>

<?php if ($view): $b = $view['broadcast']; ?>
    <div class="card shadow-sm mb-3">
        <div class="card-body">
            <p class="mb-2"><?= nl2br(h($b['message'])) ?></p>
            <div class="text-muted small mb-2">
                <?= h($b['sender_name'] ?? '—') ?> · <?= formatDateTime($b['created_at']) ?> ·
                <?= (int) $b['is_open'] ? 'Ανοιχτή' : 'Κλειστή' ?>
            </div>
            <?php if ((int) $b['is_open']): ?>
            <form method="post" class="d-inline" onsubmit="return confirm('Να σταλεί ξανά σε όσους δεν απάντησαν;');">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="remind">
                <input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
                <button type="submit" class="btn btn-warning"><i class="bi bi-bell me-1"></i>Υπενθύμιση</button>
            </form>
            <form method="post" class="d-inline" onsubmit="return confirm('Κλείσιμο; Δεν θα δέχεται άλλες απαντήσεις.');">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="close">
                <input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
                <button type="submit" class="btn btn-outline-secondary">Κλείσιμο</button>
            </form>
            <?php endif; ?>
        </div>
    </div>

    <div id="mobResults"><?php mobilizationRenderResults($view); ?></div>

    <?php if ((int) $b['is_open']): ?>
    <script>
    (function () {
        const box = document.getElementById('mobResults');
        const timer = setInterval(async () => {
            try {
                const r = await fetch('mobilization.php?id=<?= (int) $b['id'] ?>&poll=1', {cache: 'no-store'});
                if (!r.ok || r.redirected) return;
                box.innerHTML = await r.text();
                if (box.querySelector('[data-open="0"]')) clearInterval(timer);
            } catch (e) { /* next tick */ }
        }, 15000);
    })();
    </script>
    <?php endif; ?>

<?php else: ?>
    <?php
    $history = dbFetchAll(
        "SELECT b.*, u.name AS sender_name, " . mobilizationOpenSql() . " AS is_open
           FROM mobilization_broadcasts b
           LEFT JOIN users u ON u.id = b.sent_by
       ORDER BY b.created_at DESC, b.id DESC
          LIMIT 50"
    );
    $answers = [];
    if ($history) {
        $ids = array_column($history, 'id');
        $in = implode(',', array_fill(0, count($ids), '?'));
        foreach (dbFetchAll(
            "SELECT broadcast_id, answer, COUNT(*) AS n FROM mobilization_broadcast_recipients
              WHERE broadcast_id IN ($in) AND answer IS NOT NULL
           GROUP BY broadcast_id, answer",
            $ids
        ) as $a) {
            $answers[$a['broadcast_id']][$a['answer']] = (int) $a['n'];
        }
    }
    ?>
    <div class="card shadow-sm mb-4 border-danger border-opacity-50">
        <div class="card-body text-center py-4">
            <p class="text-muted mb-3">
                <strong><?= $total ?></strong> ενεργοί εθελοντές: <?= $viaTelegram ?> με Telegram, <?= $viaEmail ?> με email και ειδοποίηση.
            </p>
            <button type="button" class="btn btn-danger btn-lg px-5 py-3 fw-bold" data-bs-toggle="modal" data-bs-target="#mobilizeModal" <?= $total === 0 ? 'disabled' : '' ?>>
                <i class="bi bi-broadcast me-2"></i>🚨 Άμεση Κινητοποίηση
            </button>
        </div>
    </div>

    <div class="card shadow-sm">
        <div class="card-header bg-white"><strong>Ιστορικό Κινητοποιήσεων</strong></div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr><th>Μήνυμα</th><th>Απαντήσεις</th><th>Από</th><th>Ημ/νία</th><th></th></tr>
                </thead>
                <tbody>
                <?php if (!$history): ?>
                    <tr><td colspan="5" class="text-center text-muted py-4">Δεν έχει σταλεί ακόμα καμία κινητοποίηση.</td></tr>
                <?php endif; ?>
                <?php foreach ($history as $b): $a = $answers[$b['id']] ?? []; ?>
                    <tr>
                        <td>
                            <a href="mobilization.php?id=<?= (int) $b['id'] ?>"><?= h(mb_strimwidth($b['message'], 0, 120, '…')) ?></a>
                            <?php if ((int) $b['is_open']): ?><span class="badge bg-danger">Ανοιχτή</span><?php endif; ?>
                        </td>
                        <td class="text-nowrap">
                            <span class="badge bg-success" title="Έρχομαι"><?= $a['yes'] ?? 0 ?></span>
                            <span class="badge bg-warning text-dark" title="Έρχομαι σε 1 ώρα"><?= $a['later'] ?? 0 ?></span>
                            <span class="badge bg-secondary" title="Δεν μπορώ"><?= $a['no'] ?? 0 ?></span>
                            <span class="text-muted small">/ <?= (int) $b['recipients_count'] ?></span>
                        </td>
                        <td><?= h($b['sender_name'] ?? '—') ?></td>
                        <td class="text-muted small"><?= formatDateTime($b['created_at']) ?></td>
                        <td class="text-end">
                            <form method="post" class="d-inline" onsubmit="return confirm('Οριστική διαγραφή αυτής της κινητοποίησης από το ιστορικό;');">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Διαγραφή"><i class="bi bi-trash"></i></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="modal fade" id="mobilizeModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <form method="post" onsubmit="if (!confirm('Θα σταλεί ΑΜΕΣΑ: <?= $viaTelegram ?> με Telegram, <?= $viaEmail ?> με email. Συνέχεια;')) return false; this.querySelector('[type=submit]').disabled = true;">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="send">
                    <div class="modal-header bg-danger text-white">
                        <h5 class="modal-title"><i class="bi bi-broadcast me-2"></i>Άμεση Κινητοποίηση</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <label class="form-label fw-semibold">Μήνυμα <span class="text-danger">*</span></label>
                        <textarea class="form-control" name="message" rows="6" maxlength="3500" placeholder="π.χ. Χρειαζόμαστε άμεσα εθελοντές για επιχείρηση σε εξέλιξη." required></textarea>
                        <small class="text-muted">Κάθε εθελοντής μπορεί να απαντήσει: Έρχομαι, Έρχομαι σε 1 ώρα, Δεν μπορώ.</small>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Ακύρωση</button>
                        <button type="submit" class="btn btn-danger"><i class="bi bi-send-fill me-1"></i>Αποστολή Τώρα</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
```

- [ ] **Step 4: Delete `sendTelegramBroadcast()`** and the docblock above it from `includes/telegram.php`.

- [ ] **Step 5: Run tests and lint**

Run: `/c/xampp/php/php.exe vendor/bin/phpunit --filter 'Mobilization|TelegramButtons'`
Expected: PASS.
Run: `/c/xampp/php/php.exe -l mobilization.php`
Expected: `No syntax errors detected`.

- [ ] **Step 6: Commit**

```bash
git add mobilization.php includes/telegram.php tests/MobilizationPageSourceTest.php
git commit -m "feat: call-out page shows who is coming"
```

---

### Task 8: Release and check on localhost

**Files:**
- Modify: `config.php` (`APP_VERSION`), `sw.js:28`, `CHANGELOG.md`

- [ ] **Step 1: Bump the version** to `3.557.0` in `config.php` and `CACHE_VERSION = 'vo-v3.557.0'` in `sw.js`.

- [ ] **Step 2: Changelog** — add above the 3.556.0 entry, and remove "(Latest)" from that one:

```markdown
### v3.557.0 - 2026-12-23 (Latest)
- Feature: «Άμεση Κινητοποίηση» now asks for an answer. Volunteers tap Έρχομαι, Έρχομαι σε 1 ώρα or Δεν μπορώ, and the page shows the counts, names and phone numbers as answers arrive, with a reminder button for those who have not answered.
- It now reaches every active volunteer: Telegram with buttons, and notification plus email for those without Telegram.
- A Telegram link is now removed only when the bot is blocked or the chat no longer exists.
```

- [ ] **Step 3: Full test run**

Run: `/c/xampp/php/php.exe vendor/bin/phpunit`
Expected: no failures. If something fails that this work did not touch, confirm it also fails on `origin/main` and report it.

- [ ] **Step 4: Commit**

```bash
git add config.php sw.js CHANGELOG.md
git commit -m "v3.557.0: replies to the call-out"
```

- [ ] **Step 5: Copy to the XAMPP copy** (standing rule), refusing to overwrite local edits:

```bash
x=/c/Users/user/Desktop/volunteerops
for f in $(git diff --name-only --diff-filter=AM origin/main HEAD); do
  if [ -f "$x/$f" ] && ! cmp -s <(tr -d '\r' < "$x/$f") <(tr -d '\r' < "$f") \
     && ! cmp -s <(tr -d '\r' < "$x/$f") <(git show "origin/main:$f" 2>/dev/null | tr -d '\r'); then
    echo "LOCAL EDIT, not copied: $f"; continue
  fi
  mkdir -p "$x/$(dirname "$f")" && cp "$f" "$x/$f"
done
```

- [ ] **Step 6: Check the page, without sending to real people**

The local database may hold real volunteers and working mail settings. First run:

```bash
/c/xampp/mysql/bin/mysql.exe -uroot volunteer_ops -e "SELECT setting_key FROM settings WHERE setting_key IN ('smtp_host','telegram_bot_token') AND setting_value <> ''; SELECT COUNT(*) AS push_subscriptions FROM push_subscriptions;"
```

If any setting is listed or the count is above 0, do **not** press send; ask the owner how to proceed. Otherwise open `http://localhost/volunteer-ops/mobilization.php` (the owner signs in), send a test call-out, open one recipient's `mobilization-answer.php?t=…` link, answer, and confirm the count changes on the admin view within 15 seconds.

Button presses cannot be checked on localhost: Telegram needs a public HTTPS address. After the owner deploys, send one call-out and press a button.
