<?php

namespace App\Notification;

use App\Db\Database;
use App\Security\Reader;

/**
 * A notification reaches its user ("user_id"), or every user having its
 * permission ("permission"). The read / removed state of the latter is kept
 * per user (notifications_receipt).
 */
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
        ?string $group,
        string $type,
        ?string $userId,
        ?string $permission,
        ?string $title,
        ?string $body,
        ?string $link,
        ?array $data,
    ): Notification {
        $uuid = self::uuid();
        $this->db->execute(
            'INSERT INTO notifications_notification (uuid, access_key_id, idempotency_key, group_key, type, user_id, permission, title, body, link, data, created_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $uuid,
                $accessKeyId,
                $idempotencyKey,
                $group,
                $type,
                $userId,
                $permission,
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

    /**
     * A notification of the inbox of the reader (not removed), with their
     * read state.
     */
    public function findForReader(Reader $reader, string $uuid): ?Notification
    {
        [$sql, $params] = $this->visible($reader);
        $row = $this->db->fetchOne($sql . ' AND n.uuid = ?', [...$params, $uuid]);

        return $row ? $this->hydrate($row) : null;
    }

    /**
     * Inbox of the reader, most recent first.
     *
     * @param int|null $before internal id: notifications older than this one
     * @return Notification[]
     */
    public function inbox(Reader $reader, int $limit, ?int $before = null, bool $unreadOnly = false): array
    {
        [$sql, $params] = $this->visible($reader);
        if ($before !== null) {
            $sql .= ' AND n.id < ?';
            $params[] = $before;
        }
        if ($unreadOnly) {
            $sql .= ' AND n.read_at IS NULL AND r.read_at IS NULL';
        }
        $sql .= ' ORDER BY n.id DESC LIMIT ' . max(1, $limit);

        return array_map(fn (array $row) => $this->hydrate($row), $this->db->fetchAll($sql, $params));
    }

    public function unreadCount(Reader $reader): int
    {
        [$sql, $params] = $this->visible($reader, 'COUNT(*) AS c');
        $row = $this->db->fetchOne($sql . ' AND n.read_at IS NULL AND r.read_at IS NULL', $params);

        return (int) ($row['c'] ?? 0);
    }

    public function markRead(Reader $reader, Notification $notification): void
    {
        if ($notification->userId !== null) {
            $this->db->execute(
                'UPDATE notifications_notification SET read_at = ? WHERE id = ? AND read_at IS NULL',
                [Database::now(), $notification->id],
            );

            return;
        }
        $this->receipt($reader, $notification);
        $this->db->execute(
            'UPDATE notifications_receipt SET read_at = ? WHERE notification_id = ? AND user_id = ? AND read_at IS NULL',
            [Database::now(), $notification->id, $reader->id],
        );
    }

    public function markUnread(Reader $reader, Notification $notification): void
    {
        if ($notification->userId !== null) {
            $this->db->execute('UPDATE notifications_notification SET read_at = NULL WHERE id = ?', [$notification->id]);

            return;
        }
        $this->db->execute(
            'UPDATE notifications_receipt SET read_at = NULL WHERE notification_id = ? AND user_id = ?',
            [$notification->id, $reader->id],
        );
    }

    /**
     * @return int notifications marked as read
     */
    public function markAllRead(Reader $reader): int
    {
        return $this->db->transaction(function () use ($reader): int {
            $now = Database::now();
            $count = $this->db->execute(
                'UPDATE notifications_notification SET read_at = ? WHERE user_id = ? AND read_at IS NULL',
                [$now, $reader->id],
            );
            if ($reader->permissions === []) {
                return $count;
            }
            [$sql, $params] = $this->visible($reader, 'n.id, r.notification_id AS receipt');
            foreach ($this->db->fetchAll($sql . ' AND n.user_id IS NULL AND r.read_at IS NULL', $params) as $row) {
                if ($row['receipt'] === null) {
                    $this->db->execute(
                        'INSERT INTO notifications_receipt (notification_id, user_id, read_at, removed) VALUES (?, ?, ?, 0)',
                        [(int) $row['id'], $reader->id, $now],
                    );
                } else {
                    $this->db->execute(
                        'UPDATE notifications_receipt SET read_at = ? WHERE notification_id = ? AND user_id = ?',
                        [$now, (int) $row['id'], $reader->id],
                    );
                }
                $count++;
            }

            return $count;
        });
    }

    /**
     * Removed from the inbox of the reader. A notification of its user is
     * deleted, unless its email still waits (then only taken out of the
     * inbox); one of a permission stays for the other users.
     */
    public function removeFromInbox(Reader $reader, Notification $notification): void
    {
        if ($notification->userId === null) {
            $this->receipt($reader, $notification);
            $this->db->execute(
                'UPDATE notifications_receipt SET removed = 1 WHERE notification_id = ? AND user_id = ?',
                [$notification->id, $reader->id],
            );

            return;
        }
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
     * Deletes the notification, its emails (sent or not) and receipts.
     */
    public function deleteNotification(Notification $notification): void
    {
        $this->db->transaction(fn () => $this->delete([$notification->id]));
    }

    /**
     * Deletes the notifications of the group published by the key.
     *
     * @return int notifications deleted
     */
    public function deleteGroup(int $accessKeyId, string $group): int
    {
        $ids = array_map(
            static fn (array $row): int => (int) $row['id'],
            $this->db->fetchAll(
                'SELECT id FROM notifications_notification WHERE access_key_id = ? AND group_key = ?',
                [$accessKeyId, $group],
            ),
        );
        $this->db->transaction(fn () => $this->delete($ids));

        return count($ids);
    }

    /**
     * Notifications created before the date, whose emails are no longer
     * waiting (sent or failed), with their emails and receipts.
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
     * Notifications of the inbox of the reader, with their receipt (r).
     *
     * @return array{0: string, 1: list<mixed>} "SELECT ... WHERE ...", parameters
     */
    private function visible(Reader $reader, string $columns = 'n.*, r.read_at AS receipt_read_at'): array
    {
        $sql = 'SELECT ' . $columns . ' FROM notifications_notification n'
            . ' LEFT JOIN notifications_receipt r ON r.notification_id = n.id AND r.user_id = ?'
            . ' WHERE (n.user_id = ?';
        $params = [$reader->id, $reader->id];
        if ($reader->permissions !== []) {
            $sql .= ' OR (n.user_id IS NULL AND n.permission IN (' . implode(', ', array_fill(0, count($reader->permissions), '?')) . '))';
            array_push($params, ...$reader->permissions);
        }
        $sql .= ') AND (r.removed IS NULL OR r.removed = 0)';

        return [$sql, $params];
    }

    /**
     * Receipt of the reader for a notification of a permission.
     */
    private function receipt(Reader $reader, Notification $notification): void
    {
        $exists = $this->db->fetchOne(
            'SELECT 1 AS e FROM notifications_receipt WHERE notification_id = ? AND user_id = ?',
            [$notification->id, $reader->id],
        );
        if ($exists !== null) {
            return;
        }
        try {
            $this->db->execute(
                'INSERT INTO notifications_receipt (notification_id, user_id, read_at, removed) VALUES (?, ?, NULL, 0)',
                [$notification->id, $reader->id],
            );
        } catch (\PDOException $e) {
            // Created meanwhile by another request of the reader
            if (!Database::isUniqueViolation($e)) {
                throw $e;
            }
        }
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
        $this->db->execute("DELETE FROM notifications_receipt WHERE notification_id IN ($in)", $ids);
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
     * @param array<string, mixed> $row database row; receipt_read_at: read
     *                                  state of the reader (permission)
     */
    private function hydrate(array $row): Notification
    {
        $utc = new \DateTimeZone('UTC');
        $data = $row['data'] !== null ? json_decode((string) $row['data'], true) : null;
        $readAt = $row['read_at'] ?? $row['receipt_read_at'] ?? null;

        return new Notification(
            (int) $row['id'],
            (string) $row['uuid'],
            (int) $row['access_key_id'],
            $row['idempotency_key'] !== null ? (string) $row['idempotency_key'] : null,
            isset($row['group_key']) ? (string) $row['group_key'] : null,
            (string) $row['type'],
            $row['user_id'] !== null ? (string) $row['user_id'] : null,
            $row['permission'] !== null ? (string) $row['permission'] : null,
            $row['title'] !== null ? (string) $row['title'] : null,
            $row['body'] !== null ? (string) $row['body'] : null,
            $row['link'] !== null ? (string) $row['link'] : null,
            is_array($data) ? $data : null,
            $readAt !== null ? new \DateTimeImmutable((string) $readAt, $utc) : null,
            new \DateTimeImmutable((string) $row['created_at'], $utc),
        );
    }
}
