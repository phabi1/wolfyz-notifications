<?php

namespace App\Db;

/**
 * Thin PDO wrapper, connected on first use. SQL kept portable between MySQL
 * (servers) and SQLite (tests).
 */
final class Database
{
    private ?\PDO $pdo;

    /**
     * @param \Closure(): \PDO $factory
     */
    public function __construct(private ?\Closure $factory = null, ?\PDO $pdo = null)
    {
        $this->pdo = $pdo;
    }

    /**
     * @param array{dsn?: string, host?: string, port?: int|string, name?: string, username?: string, password?: string} $db
     */
    public static function fromParameters(array $db): self
    {
        return new self(static function () use ($db): \PDO {
            $dsn = $db['dsn'] ?? sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                $db['host'] ?? 'localhost',
                (int) ($db['port'] ?? 3306),
                $db['name'] ?? '',
            );

            return new \PDO($dsn, $db['username'] ?? null, $db['password'] ?? null);
        });
    }

    public function pdo(): \PDO
    {
        if ($this->pdo === null) {
            $this->pdo = ($this->factory)();
        }
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);

        return $this->pdo;
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array<string, mixed>|null
     */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        $statement = $this->pdo()->prepare($sql);
        $statement->execute($params);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /**
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        $statement = $this->pdo()->prepare($sql);
        $statement->execute($params);

        return $statement->fetchAll();
    }

    /**
     * @param array<int|string, mixed> $params
     */
    public function execute(string $sql, array $params = []): int
    {
        $statement = $this->pdo()->prepare($sql);
        $statement->execute($params);

        return $statement->rowCount();
    }

    public function lastInsertId(): int
    {
        return (int) $this->pdo()->lastInsertId();
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $result = $callback();
            $pdo->commit();

            return $result;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public static function isUniqueViolation(\PDOException $e): bool
    {
        return $e->getCode() === '23000' || $e->getCode() === 23000;
    }

    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}
