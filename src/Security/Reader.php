<?php

namespace App\Security;

/**
 * User reading their inbox: subject and permissions of their access token.
 */
final class Reader
{
    /**
     * @param string[] $permissions
     */
    public function __construct(
        public readonly string $id,
        public readonly array $permissions = [],
    ) {
    }
}
