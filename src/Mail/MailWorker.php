<?php

namespace App\Mail;

/**
 * Sends the queued emails (bin/console mail:send, run by cron). Several
 * workers may run at once: each email is claimed before being sent.
 */
final class MailWorker
{
    /** Delay before each new attempt, in seconds (the last one repeats). */
    private const RETRY_DELAYS = [60, 300, 1800, 7200, 21600];
    /** A worker taking longer is considered stopped. */
    private const LOCK = 600;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock
     */
    public function __construct(
        private EmailRepository $emails,
        private Transport $transport,
        private int $maxAttempts = 6,
        private ?\Closure $clock = null,
    ) {
    }

    /**
     * @return array{sent: int, retried: int, failed: int}
     */
    public function run(int $limit = 50): array
    {
        $result = ['sent' => 0, 'retried' => 0, 'failed' => 0];
        foreach ($this->emails->due($this->now(), $limit) as $id) {
            $now = $this->now();
            $email = $this->emails->claim($id, $now, $now->modify('+' . self::LOCK . ' seconds'));
            if ($email === null) {
                continue; // taken by another worker
            }

            try {
                $this->transport->send($email, $this->emails->attachments($email));
                $this->emails->markSent($email, $this->now());
                $result['sent']++;
            } catch (\Throwable $e) {
                $error = get_class($e) . ': ' . $e->getMessage();
                if ($email->attempts >= $this->maxAttempts) {
                    $this->emails->markError($email, $error, null);
                    error_log(sprintf('[notifications] email #%d to %s failed after %d attempts: %s', $email->id, $email->toEmail, $email->attempts, $error));
                    $result['failed']++;
                } else {
                    $delay = self::RETRY_DELAYS[min($email->attempts, count(self::RETRY_DELAYS)) - 1];
                    $this->emails->markError($email, $error, $this->now()->modify('+' . $delay . ' seconds'));
                    $result['retried']++;
                }
            }
        }

        return $result;
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock ? ($this->clock)() : new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
