<?php

namespace App\Test;

use App\Mail\Email;
use App\Mail\MailWorker;

final class MailWorkerTest extends TestCase
{
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    private function worker(): MailWorker
    {
        return new MailWorker($this->app->emails(), $this->transport, 3, fn () => $this->now);
    }

    private function queue(): Email
    {
        $json = $this->publish([
            'type' => 'test',
            'email' => [
                'to' => 'a@example.com',
                'subject' => 'Facture',
                'html' => '<p>Facture</p>',
                'attachments' => [['filename' => 'facture.pdf', 'content_type' => 'application/pdf', 'content' => base64_encode('%PDF')]],
            ],
        ]);

        return $this->app->emails()->find($json['emails'][0]['id']) ?? throw new \LogicException();
    }

    public function testSendsAndDropsTheAttachments(): void
    {
        $email = $this->queue();

        self::assertSame(['sent' => 1, 'retried' => 0, 'failed' => 0], $this->worker()->run());

        self::assertCount(1, $this->transport->sent);
        self::assertSame('facture.pdf', $this->transport->sent[0]['attachments'][0]->filename);
        $email = $this->app->emails()->find($email->id);
        self::assertSame(Email::SENT, $email?->status);
        self::assertSame([], $this->app->emails()->attachments($email));

        // Not sent twice
        self::assertSame(['sent' => 0, 'retried' => 0, 'failed' => 0], $this->worker()->run());
    }

    public function testRetriesLaterThenFails(): void
    {
        $email = $this->queue();
        $this->transport->failures = 10;

        self::assertSame(1, $this->worker()->run()['retried']);
        $email = $this->app->emails()->find($email->id);
        self::assertSame(Email::PENDING, $email?->status);
        self::assertSame(1, $email->attempts);
        self::assertStringContainsString('could not connect', (string) $email->lastError);
        self::assertEquals($this->now->modify('+60 seconds')->format('Y-m-d H:i:s'), $email->nextAttemptAt->format('Y-m-d H:i:s'));

        // Not due yet
        self::assertSame(0, $this->worker()->run()['retried']);

        $this->now = $this->now->modify('+61 seconds');
        self::assertSame(1, $this->worker()->run()['retried']);
        $this->now = $this->now->modify('+301 seconds');
        self::assertSame(1, $this->worker()->run()['failed']);
        self::assertSame(Email::FAILED, $this->app->emails()->find($email->id)?->status);

        // Retried by hand
        $this->transport->failures = 0;
        $this->app->emails()->retry($email);
        $this->now = $this->now->modify('+1 second');
        self::assertSame(1, $this->worker()->run()['sent']);
    }

    public function testAnEmailClaimedByAnotherWorkerIsSkipped(): void
    {
        $email = $this->queue();
        $this->app->emails()->claim($email->id, $this->now, $this->now->modify('+600 seconds'));

        self::assertSame(['sent' => 0, 'retried' => 0, 'failed' => 0], $this->worker()->run());

        // The other worker died: the email is sent once its lock expires
        $this->now = $this->now->modify('+601 seconds');
        self::assertSame(1, $this->worker()->run()['sent']);
    }
}
