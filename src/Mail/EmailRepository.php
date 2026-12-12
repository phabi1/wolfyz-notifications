<?php

namespace App\Mail;

use App\Db\Database;

final class EmailRepository
{
    public function __construct(private Database $db)
    {
    }

    /**
     * @param array{email: string, name?: string}|null $replyTo
     * @param string[] $cc
     * @param string[] $bcc
     * @param Attachment[] $attachments
     */
    public function queue(
        int $notificationId,
        string $toEmail,
        ?string $toName,
        string $subject,
        ?string $html,
        ?string $text,
        ?array $replyTo,
        array $cc,
        array $bcc,
        array $attachments,
    ): Email {
        $now = Database::now();
        $this->db->execute(
            'INSERT INTO notifications_email (notification_id, to_email, to_name, subject, html, text, reply_to, cc, bcc, status, attempts, next_attempt_at, created_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?)',
            [
                $notificationId,
                $toEmail,
                $toName,
                $subject,
                $html,
                $text,
                $replyTo === null ? null : json_encode($replyTo, JSON_UNESCAPED_UNICODE),
                $cc === [] ? null : json_encode(array_values($cc)),
                $bcc === [] ? null : json_encode(array_values($bcc)),
                Email::PENDING,
                $now,
                $now,
            ],
        );
        $id = $this->db->lastInsertId();

        $statement = $this->db->pdo()->prepare(
            'INSERT INTO notifications_email_attachment (email_id, filename, content_type, content) VALUES (?, ?, ?, ?)',
        );
        foreach ($attachments as $attachment) {
            $statement->bindValue(1, $id, \PDO::PARAM_INT);
            $statement->bindValue(2, $attachment->filename);
            $statement->bindValue(3, $attachment->contentType);
            $statement->bindValue(4, $attachment->content, \PDO::PARAM_LOB);
            $statement->execute();
        }

        return $this->find($id) ?? throw new \LogicException('Email not saved');
    }

    public function find(int $id): ?Email
    {
        $row = $this->db->fetchOne('SELECT * FROM notifications_email WHERE id = ?', [$id]);

        return $row ? $this->hydrate($row) : null;
    }

    /**
     * @return Email[]
     */
    public function forNotification(int $notificationId): array
    {
        return array_map(
            fn (array $row) => $this->hydrate($row),
            $this->db->fetchAll('SELECT * FROM notifications_email WHERE notification_id = ? ORDER BY id', [$notificationId]),
        );
    }

    /**
     * @return Email[] most recent first
     */
    public function latest(int $limit, ?string $status = null): array
    {
        $sql = 'SELECT * FROM notifications_email';
        $params = [];
        if ($status !== null) {
            $sql .= ' WHERE status = ?';
            $params[] = $status;
        }
        $sql .= ' ORDER BY id DESC LIMIT ' . max(1, $limit);

        return array_map(fn (array $row) => $this->hydrate($row), $this->db->fetchAll($sql, $params));
    }

    /**
     * Ids of the emails due: pending whose time has come, or sending whose
     * worker stopped before the end (lock expired).
     *
     * @return int[]
     */
    public function due(\DateTimeImmutable $now, int $limit): array
    {
        $at = self::format($now);
        $rows = $this->db->fetchAll(
            "SELECT id FROM notifications_email WHERE (status = 'pending' AND next_attempt_at <= ?)"
            . " OR (status = 'sending' AND locked_until < ?) ORDER BY next_attempt_at, id LIMIT " . max(1, $limit),
            [$at, $at],
        );

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /**
     * Takes the email for this worker, unless another one took it meanwhile.
     */
    public function claim(int $id, \DateTimeImmutable $now, \DateTimeImmutable $lockedUntil): ?Email
    {
        $at = self::format($now);
        $claimed = $this->db->execute(
            "UPDATE notifications_email SET status = 'sending', locked_until = ?, attempts = attempts + 1 WHERE id = ?"
            . " AND ((status = 'pending' AND next_attempt_at <= ?) OR (status = 'sending' AND locked_until < ?))",
            [self::format($lockedUntil), $id, $at, $at],
        );

        return $claimed === 1 ? $this->find($id) : null;
    }

    /**
     * @return Attachment[]
     */
    public function attachments(Email $email): array
    {
        return array_map(
            static function (array $row): Attachment {
                $content = $row['content'];
                if (is_resource($content)) {
                    $content = (string) stream_get_contents($content);
                }

                return new Attachment((string) $row['filename'], (string) $row['content_type'], (string) $content);
            },
            $this->db->fetchAll('SELECT filename, content_type, content FROM notifications_email_attachment WHERE email_id = ? ORDER BY id', [$email->id]),
        );
    }

    /**
     * Sent: the attachments are no longer needed.
     */
    public function markSent(Email $email, \DateTimeImmutable $now): void
    {
        $this->db->transaction(function () use ($email, $now): void {
            $this->db->execute(
                "UPDATE notifications_email SET status = 'sent', sent_at = ?, locked_until = NULL, last_error = NULL WHERE id = ?",
                [self::format($now), $email->id],
            );
            $this->db->execute('DELETE FROM notifications_email_attachment WHERE email_id = ?', [$email->id]);
        });
    }

    /**
     * @param \DateTimeImmutable|null $retryAt null: no more attempts (failed)
     */
    public function markError(Email $email, string $error, ?\DateTimeImmutable $retryAt): void
    {
        $error = mb_strcut($error, 0, 2000, 'UTF-8');
        if ($retryAt === null) {
            $this->db->execute(
                "UPDATE notifications_email SET status = 'failed', locked_until = NULL, last_error = ? WHERE id = ?",
                [$error, $email->id],
            );

            return;
        }
        $this->db->execute(
            "UPDATE notifications_email SET status = 'pending', locked_until = NULL, last_error = ?, next_attempt_at = ? WHERE id = ?",
            [$error, self::format($retryAt), $email->id],
        );
    }

    /**
     * Sends a failed email again (attempts start over).
     */
    public function retry(Email $email): void
    {
        $this->db->execute(
            "UPDATE notifications_email SET status = 'pending', attempts = 0, next_attempt_at = ?, locked_until = NULL WHERE id = ? AND status = 'failed'",
            [Database::now(), $email->id],
        );
    }

    private static function format(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * @param array<string, mixed> $row database row
     */
    private function hydrate(array $row): Email
    {
        $utc = new \DateTimeZone('UTC');
        $json = static function (mixed $value): ?array {
            $decoded = $value !== null ? json_decode((string) $value, true) : null;

            return is_array($decoded) ? $decoded : null;
        };
        $replyTo = $json($row['reply_to']);

        return new Email(
            (int) $row['id'],
            (int) $row['notification_id'],
            (string) $row['to_email'],
            $row['to_name'] !== null ? (string) $row['to_name'] : null,
            (string) $row['subject'],
            $row['html'] !== null ? (string) $row['html'] : null,
            $row['text'] !== null ? (string) $row['text'] : null,
            isset($replyTo['email']) && is_string($replyTo['email'])
                ? ['email' => $replyTo['email']] + (isset($replyTo['name']) && is_string($replyTo['name']) ? ['name' => $replyTo['name']] : [])
                : null,
            array_values(array_filter($json($row['cc']) ?? [], 'is_string')),
            array_values(array_filter($json($row['bcc']) ?? [], 'is_string')),
            (string) $row['status'],
            (int) $row['attempts'],
            new \DateTimeImmutable((string) $row['next_attempt_at'], $utc),
            $row['last_error'] !== null ? (string) $row['last_error'] : null,
            $row['sent_at'] !== null ? new \DateTimeImmutable((string) $row['sent_at'], $utc) : null,
            new \DateTimeImmutable((string) $row['created_at'], $utc),
        );
    }
}
