<?php

namespace App\Security;

use App\Db\Database;

final class AccessKeyRepository
{
    public function __construct(private Database $db)
    {
    }

    public function findByKeyId(string $keyId): ?AccessKey
    {
        $row = $this->db->fetchOne('SELECT * FROM notifications_access_key WHERE key_id = ?', [$keyId]);

        return $row ? $this->hydrate($row) : null;
    }

    public function findByName(string $name): ?AccessKey
    {
        $row = $this->db->fetchOne('SELECT * FROM notifications_access_key WHERE name = ?', [$name]);

        return $row ? $this->hydrate($row) : null;
    }

    /**
     * @return AccessKey[]
     */
    public function all(): array
    {
        return array_map(
            fn (array $row) => $this->hydrate($row),
            $this->db->fetchAll('SELECT * FROM notifications_access_key ORDER BY name'),
        );
    }

    public function create(string $name, ?string $keyId = null, ?string $secret = null): AccessKey
    {
        $keyId ??= self::generateKeyId();
        $secret ??= self::generateSecret();

        if ($name === '' || strlen($name) > 255) {
            throw new \InvalidArgumentException('The key name must be 1 to 255 characters long');
        }
        if (!preg_match('/^[A-Za-z0-9_-]{8,32}$/', $keyId)) {
            throw new \InvalidArgumentException('The key id must be 8 to 32 characters among A-Z, a-z, 0-9, "_" and "-"');
        }
        if (strlen($secret) < 20 || strlen($secret) > 128) {
            throw new \InvalidArgumentException('The secret must be 20 to 128 characters long');
        }

        $this->db->execute(
            'INSERT INTO notifications_access_key (key_id, secret, name, created_at) VALUES (?, ?, ?, ?)',
            [$keyId, $secret, $name, Database::now()],
        );

        return $this->findByKeyId($keyId) ?? throw new \LogicException('Key not saved');
    }

    /**
     * @throws \InvalidArgumentException while notifications of the key are kept
     */
    public function delete(AccessKey $key): void
    {
        $used = $this->db->fetchOne('SELECT COUNT(*) AS n FROM notifications_notification WHERE access_key_id = ?', [$key->id]);
        if ((int) ($used['n'] ?? 0) > 0) {
            throw new \InvalidArgumentException(sprintf('The key "%s" still has notifications (purge them first)', $key->name));
        }
        $this->db->execute('DELETE FROM notifications_access_key WHERE id = ?', [$key->id]);
    }

    public static function generateKeyId(): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $id = 'NK';
        for ($i = 0; $i < 18; $i++) {
            $id .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $id;
    }

    public static function generateSecret(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(30)), '+/', '-_'), '=');
    }

    /**
     * @param array<string, mixed> $row database row
     */
    private function hydrate(array $row): AccessKey
    {
        return new AccessKey(
            (int) $row['id'],
            (string) $row['key_id'],
            (string) $row['secret'],
            (string) $row['name'],
            new \DateTimeImmutable((string) $row['created_at'], new \DateTimeZone('UTC')),
        );
    }
}
