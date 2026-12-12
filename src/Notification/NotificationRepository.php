<?php

namespace App\Notification;

use App\Db\Database;

final class NotificationRepository
{
    public function __construct(private Database $db)
    {
    }

    /**
     * @param array<string, mixed>|null $data
     */
    public function create(
        int $accessKeyId,
        ?string $idempotencyKey,
        string $type,
        ?string $userId,
        ?string $title,
        ?string $body,
        ?string $link,
        ?array $data,
    ): Notification {
        $uuid = self::uuid();
        $this->db->execute(
            'INSERT INTO notifications_notification (uuid, access_key_id, idempotency_key, type, user_id, title, body, link, data, created_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $uuid,
                $accessKeyId,
                $idempotencyKey,
                $type,
                $userId,
                $title,
                $body,
                $link,
                $data === null ? null : json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                Database::now(),
            ],
        );

        return $this->findByUuid($uuid) ?? throw new \LogicException('Notification not saved');
    }

    public function findByUuid(string $uuid): ?Notification
    {
        $row = $this->db->fetchOne('SELECT * FROM notifications_notification WHERE uuid = ?', [$uuid]);

        return $row ? $this->hydrate($row) : null;
    }

    public function findByIdempotencyKey(int $accessKeyId, string $idempotencyKey): ?Notification
    {
        $row = $this->db->fetchOne(
            'SELECT * FROM notifications_notification WHERE access_key_id = ? AND idempotency_key = ?',
            [$accessKeyId, $idempotencyKey],
        );

        return $row ? $this->hydrate($row) : null;
    }

    public function findForUser(string $userId, string $uuid): ?Notification
    {
        $row = $this->db->fetchOne(
            'SELECT * FROM notifications_notification WHERE user_id = ? AND uuid = ?',
            [$userId, $uuid],
        );

        return $row ? $this->hydrate($row) : null;
    }

    /**
     * Inbox of the user, most recent first.
     *
     * @param int|null $before internal id: notifications older than this one
     * @return Notification[]
     */
    public function inbox(string $userId, int $limit, ?int $before = null, bool $unreadOnly = false): array
    {
        $sql = 'SELECT * FROM notifications_notification WHERE user_id = ?';
        $params = [$userId];
        if ($before !== null) {
            $sql .= ' AND id < ?';
            $params[] = $before;
        }
        if ($unreadOnly) {
            $sql .= ' AND read_at IS NULL';
        }
        $sql .= ' ORDER BY id DESC LIMIT ' . max(1, $limit);

        return array_map(fn (array $row) => $this->hydrate($row), $this->db->fetchAll($sql, $params));
    }

    public function unreadCount(string $userId): int
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS n FROM notifications_notification WHERE user_id = ? AND read_at IS NULL',
            [$userId],
        );

        return (int) ($row['n'] ?? 0);
    }

    public function markRead(Notification $notification): void
    {
        $this->db->execute(
            'UPDATE notifications_notification SET read_at = ? WHERE id = ? AND read_at IS NULL',
            [Database::now(), $notification->id],
        );
    }

    public function markUnread(Notification $notification): void
    {
        $this->db->execute('UPDATE notifications_notification SET read_at = NULL WHERE id = ?', [$notification->id]);
    }

    /**
     * @return int notifications marked as read
     */
    public function markAllRead(string $userId): int
    {
        return $this->db->execute(
            'UPDATE notifications_notification SET read_at = ? WHERE user_id = ? AND read_at IS NULL',
            [Database::now(), $userId],
        );
    }

    /**
     * Removed from the inbox; the notification is kept while its email waits.
     */
    public function removeFromInbox(Notification $notification): void
    {
        $this->db->transaction(function () use ($notification): void {
            $pending = $this->db->fetchOne(
                "SELECT COUNT(*) AS n FROM notifications_email WHERE notification_id = ? AND status IN ('pending', 'sending')",
                [$notification->id],
            );
            if ((int) ($pending['n'] ?? 0) > 0) {
                $this->db->execute('UPDATE notifications_notification SET user_id = NULL WHERE id = ?', [$notification->id]);
            } else {
                $this->delete([$notification->id]);
            }
        });
    }

    /**
     * Notifications created before the date, whose emails are no longer
     * waiting (sent or failed), with their emails.
     *
     * @return int notifications deleted
     */
    public function purge(\DateTimeImmutable $before): int
    {
        $rows = $this->db->fetchAll(
            'SELECT n.id FROM notifications_notification n WHERE n.created_at < ?'
            . " AND NOT EXISTS (SELECT 1 FROM notifications_email e WHERE e.notification_id = n.id AND e.status IN ('pending', 'sending'))",
            [$before->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')],
        );
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        foreach (array_chunk($ids, 500) as $chunk) {
            $this->db->transaction(fn () => $this->delete($chunk));
        }

        return count($ids);
    }

    /**
     * Without relying on ON DELETE CASCADE (off by default in SQLite).
     *
     * @param int[] $ids
     */
    private function delete(array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $in = implode(', ', array_fill(0, count($ids), '?'));
        $this->db->execute(
            "DELETE FROM notifications_email_attachment WHERE email_id IN (SELECT id FROM notifications_email WHERE notification_id IN ($in))",
            $ids,
        );
        $this->db->execute("DELETE FROM notifications_email WHERE notification_id IN ($in)", $ids);
        $this->db->execute("DELETE FROM notifications_notification WHERE id IN ($in)", $ids);
    }

    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * @param array<string, mixed> $row database row
     */
    private function hydrate(array $row): Notification
    {
        $utc = new \DateTimeZone('UTC');
        $data = $row['data'] !== null ? json_decode((string) $row['data'], true) : null;

        return new Notification(
            (int) $row['id'],
            (string) $row['uuid'],
            (int) $row['access_key_id'],
            $row['idempotency_key'] !== null ? (string) $row['idempotency_key'] : null,
            (string) $row['type'],
            $row['user_id'] !== null ? (string) $row['user_id'] : null,
            $row['title'] !== null ? (string) $row['title'] : null,
            $row['body'] !== null ? (string) $row['body'] : null,
            $row['link'] !== null ? (string) $row['link'] : null,
            is_array($data) ? $data : null,
            $row['read_at'] !== null ? new \DateTimeImmutable((string) $row['read_at'], $utc) : null,
            new \DateTimeImmutable((string) $row['created_at'], $utc),
        );
    }
}
