<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Covers deleteNewsletters() in includes/newsletter-functions.php.
 */
final class NewsletterDeleteTest extends TestCase
{
    protected function setUp(): void
    {
        db()->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
    }

    private function makeNewsletter(string $status, int $minutesAgo = 0): int
    {
        return (int) dbInsert(
            "INSERT INTO newsletters (title, subject, body_html, status, created_by, updated_at)
             VALUES ('Test', 'Test', '<p>x</p>', ?, 1, NOW() - INTERVAL ? MINUTE)",
            [$status, $minutesAgo]
        );
    }

    private function makeSend(int $newsletterId, int $minutesAgo = 0): void
    {
        dbInsert(
            "INSERT INTO newsletter_sends (newsletter_id, email, status, sent_at)
             VALUES (?, 'a@example.invalid', 'sent', NOW() - INTERVAL ? MINUTE)",
            [$newsletterId, $minutesAgo]
        );
    }

    private function exists(int $id): bool
    {
        return (bool) dbFetchValue("SELECT COUNT(*) FROM newsletters WHERE id = ?", [$id]);
    }

    private function sendCount(int $id): int
    {
        return (int) dbFetchValue("SELECT COUNT(*) FROM newsletter_sends WHERE newsletter_id = ?", [$id]);
    }

    public function testDeletesDraftSentAndFailedWithTheirSendLog(): void
    {
        $ids = [$this->makeNewsletter('draft'), $this->makeNewsletter('sent'), $this->makeNewsletter('failed')];
        $this->makeSend($ids[1]);
        $keep = $this->makeNewsletter('sent');
        $this->makeSend($keep);

        $this->assertSame($ids, deleteNewsletters($ids));

        foreach ($ids as $id) {
            $this->assertFalse($this->exists($id));
            $this->assertSame(0, $this->sendCount($id));
        }
        $this->assertTrue($this->exists($keep));
        $this->assertSame(1, $this->sendCount($keep));
    }

    public function testKeepsUnsubscribeRowsSoEmailedLinksStillWork(): void
    {
        $id = $this->makeNewsletter('sent');
        $token = bin2hex(random_bytes(32));
        dbInsert(
            "INSERT INTO newsletter_unsubscribes (email, token, newsletter_id, created_at) VALUES ('a@example.invalid', ?, ?, NOW())",
            [$token, $id]
        );

        deleteNewsletters([$id]);

        $this->assertSame(1, (int) dbFetchValue("SELECT COUNT(*) FROM newsletter_unsubscribes WHERE token = ?", [$token]));
    }

    public function testSkipsOneThatIsStillBeingSent(): void
    {
        $justStarted = $this->makeNewsletter('sending');
        $longRunning = $this->makeNewsletter('sending', 60);
        $this->makeSend($longRunning, 1);

        $this->assertSame([], deleteNewsletters([$justStarted, $longRunning]));
        $this->assertTrue($this->exists($justStarted));
        $this->assertTrue($this->exists($longRunning));
    }

    public function testDeletesOneStuckInSending(): void
    {
        $stuck = $this->makeNewsletter('sending', 60);
        $this->makeSend($stuck, 45);

        $this->assertSame([$stuck], deleteNewsletters([$stuck]));
        $this->assertFalse($this->exists($stuck));
    }

    public function testIgnoresJunkAndDuplicateIds(): void
    {
        $id = $this->makeNewsletter('draft');

        $this->assertSame([$id], deleteNewsletters([(string) $id, $id, '0', 'abc', ['nested'], 999999999]));
    }
}
