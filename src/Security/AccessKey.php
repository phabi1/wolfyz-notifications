<?php

namespace App\Security;

/**
 * Key of a publisher (application allowed to send notifications).
 */
final class AccessKey
{
    public function __construct(
        public readonly int $id,
        public readonly string $keyId,
        public readonly string $secret,
        public readonly string $name,
        public readonly \DateTimeImmutable $createdAt,
    ) {
    }
}
