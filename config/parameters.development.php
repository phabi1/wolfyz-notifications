<?php

return [
    'db' => [
        'host' => getenv('DB_HOST'),
        'port' => getenv('DB_PORT'),
        'username' => getenv('DB_USERNAME'),
        'password' => getenv('DB_PASSWORD'),
        'name' => getenv('DB_NAME'),
    ],
    'security' => [
        // Longest lifetime of a signed request of a publisher, in seconds
        'max_expires' => 900,
        // Access tokens of the auth server, for the inbox of the users
        // (/me/...). The JWKS URI defaults to <issuer>/.well-known/jwks.json.
        'jwt' => [
            'issuer' => getenv('OIDC_ISSUER') ?: null,
            'jwks_uri' => getenv('OIDC_JWKS_URI') ?: null,
            'scope' => 'api',
        ],
    ],
    'mail' => [
        'from' => [
            'email' => getenv('MAIL_FROM') ?: 'no-reply@example.com',
            'name' => getenv('MAIL_FROM_NAME') ?: 'Wolfzy',
        ],
        // "smtp", or "log" (written to the PHP error log, nothing sent)
        'transport' => getenv('MAIL_TRANSPORT') ?: 'smtp',
        'smtp' => [
            'host' => getenv('MAIL_HOST') ?: 'localhost',
            'port' => (int) (getenv('MAIL_PORT') ?: 25),
            'username' => getenv('MAIL_USERNAME') ?: '',
            'password' => getenv('MAIL_PASSWORD') ?: '',
            // "", "tls" (STARTTLS) or "ssl"
            'encryption' => in_array(getenv('MAIL_ENCRYPTION'), ['tls', 'ssl'], true) ? getenv('MAIL_ENCRYPTION') : '',
        ],
        // Total size of the attachments of an email, in bytes (decoded)
        'max_attachments_size' => 10 * 1024 * 1024,
        // Attempts before an email is marked as failed
        'max_attempts' => 6,
    ],
    'http' => [
        // Origins of the browser applications reading their inbox (club)
        'cors_allowed_origins' => array_values(array_filter(explode(' ', (string) getenv('CORS_ALLOWED_ORIGINS')))) ?: ['*'],
    ],
    // Cached public keys of the auth server, etc.
    'storage' => [
        'path' => APP_DIR . '/storage',
    ],
    'debug' => true,
];
