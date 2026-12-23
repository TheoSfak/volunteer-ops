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
}
