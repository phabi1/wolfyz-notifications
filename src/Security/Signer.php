<?php

namespace App\Security;

/**
 * Signature of the requests of the publishers (HMAC-SHA256 with the secret
 * of an access key), sent in headers:
 *
 *   X-Notifications-Key        access key id
 *   X-Notifications-Expires    Unix time after which the request is refused
 *   X-Notifications-Signature  hex HMAC-SHA256 of the string to sign
 *
 * String to sign (lines joined by "\n"):
 *
 *   NOTIFICATIONS-HMAC-SHA256
 *   <METHOD>            uppercase
 *   <path>              decoded path relative to the service URL, each
 *                       segment encoded with rawurlencode
 *   <query>             query parameters, sorted by name, name=value encoded
 *                       with rawurlencode, joined by "&"
 *   <body hash>         hex SHA-256 of the raw request body ("" when empty)
 *   <key id>
 *   <expires>
 *
 * Copied in the API (App\Notification\Signer): keep them identical.
 */
final class Signer
{
    public const ALGORITHM = 'NOTIFICATIONS-HMAC-SHA256';
    public const KEY = 'X-Notifications-Key';
    public const EXPIRES = 'X-Notifications-Expires';
    public const SIGNATURE = 'X-Notifications-Signature';

    /**
     * @param array<string, mixed> $query query parameters
     */
    public static function stringToSign(string $method, string $path, array $query, string $body, string $keyId, int $expires): string
    {
        return implode("\n", [
            self::ALGORITHM,
            strtoupper($method),
            self::canonicalPath($path),
            self::canonicalQuery($query),
            hash('sha256', $body),
            $keyId,
            (string) $expires,
        ]);
    }

    /**
     * @param array<string, mixed> $query query parameters
     */
    public static function sign(string $secret, string $method, string $path, array $query, string $body, string $keyId, int $expires): string
    {
        return hash_hmac('sha256', self::stringToSign($method, $path, $query, $body, $keyId, $expires), $secret);
    }

    /**
     * @param string $path decoded path, e.g. "/notifications"
     */
    public static function canonicalPath(string $path): string
    {
        $segments = explode('/', '/' . ltrim($path, '/'));

        return implode('/', array_map('rawurlencode', $segments));
    }

    /**
     * @param array<string, mixed> $query query parameters
     */
    public static function canonicalQuery(array $query): string
    {
        ksort($query, SORT_STRING);

        $pairs = [];
        foreach ($query as $name => $value) {
            if (!is_scalar($value) && $value !== null) {
                throw new \InvalidArgumentException(sprintf('The query parameter "%s" must be a string', $name));
            }
            $pairs[] = rawurlencode((string) $name) . '=' . rawurlencode((string) $value);
        }

        return implode('&', $pairs);
    }
}
