<?php

namespace App;

use App\Db\Database;
use App\Http\Cors;
use App\Http\Kernel;
use App\Mail\EmailRepository;
use App\Mail\LogTransport;
use App\Mail\MailWorker;
use App\Mail\SmtpTransport;
use App\Mail\Transport;
use App\Notification\NotificationRepository;
use App\Notification\Publisher;
use App\Security\AccessKeyRepository;
use App\Security\Authenticator;
use App\Security\Jwks;
use App\Security\JwtAuthenticator;

/**
 * Parameters and services (created on first use).
 */
final class Application
{
    /** @var array<string, object> */
    private array $services = [];

    /**
     * @param array<string, mixed> $parameters content of config/parameters.<env>.php
     * @param array<class-string, object> $services replaced services (tests)
     */
    public function __construct(private array $parameters, ?Database $db = null, array $services = [])
    {
        $this->services = $services;
        if ($db) {
            $this->services[Database::class] = $db;
        }
    }

    public static function fromEnvironment(string $env): self
    {
        $file = APP_DIR . '/config/parameters.' . $env . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException('Missing configuration file ' . $file);
        }

        return new self(require $file);
    }

    public function parameter(string $path, mixed $default = null): mixed
    {
        $value = $this->parameters;
        foreach (explode('.', $path) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }

        return $value;
    }

    public function debug(): bool
    {
        return (bool) $this->parameter('debug', false);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @param \Closure(): T $factory
     * @return T
     */
    private function service(string $class, \Closure $factory): object
    {
        /** @var T */
        return $this->services[$class] ??= $factory();
    }

    public function db(): Database
    {
        return $this->service(Database::class, fn () => Database::fromParameters((array) $this->parameter('db', [])));
    }

    public function keys(): AccessKeyRepository
    {
        return $this->service(AccessKeyRepository::class, fn () => new AccessKeyRepository($this->db()));
    }

    public function notifications(): NotificationRepository
    {
        return $this->service(NotificationRepository::class, fn () => new NotificationRepository($this->db()));
    }

    public function emails(): EmailRepository
    {
        return $this->service(EmailRepository::class, fn () => new EmailRepository($this->db()));
    }

    public function publisher(): Publisher
    {
        return $this->service(Publisher::class, fn () => new Publisher(
            $this->db(),
            $this->notifications(),
            $this->emails(),
            (int) $this->parameter('mail.max_attachments_size', 10 * 1024 * 1024),
        ));
    }

    public function transport(): Transport
    {
        return $this->service(Transport::class, fn () => match ($this->parameter('mail.transport', 'smtp')) {
            'log' => new LogTransport(),
            'smtp' => new SmtpTransport((array) $this->parameter('mail.from', []), (array) $this->parameter('mail.smtp', [])),
            default => throw new \RuntimeException('mail.transport must be "smtp" or "log"'),
        });
    }

    public function mailWorker(): MailWorker
    {
        return $this->service(MailWorker::class, fn () => new MailWorker(
            $this->emails(),
            $this->transport(),
            (int) $this->parameter('mail.max_attempts', 6),
        ));
    }

    public function authenticator(): Authenticator
    {
        return $this->service(Authenticator::class, fn () => new Authenticator(
            $this->keys(),
            (int) $this->parameter('security.max_expires', 900),
        ));
    }

    public function jwks(): Jwks
    {
        return $this->service(Jwks::class, fn () => Jwks::forIssuer(
            $this->parameter('security.jwt.issuer'),
            $this->parameter('security.jwt.jwks_uri'),
            rtrim((string) $this->parameter('storage.path', APP_DIR . '/storage'), '/') . '/jwks.json',
        ));
    }

    public function jwtAuthenticator(): JwtAuthenticator
    {
        return $this->service(JwtAuthenticator::class, fn () => new JwtAuthenticator(
            $this->jwks(),
            $this->parameter('security.jwt.issuer'),
            (string) $this->parameter('security.jwt.scope', 'api'),
        ));
    }

    public function cors(): Cors
    {
        return $this->service(Cors::class, fn () => new Cors((array) $this->parameter('http.cors_allowed_origins', ['*'])));
    }

    public function kernel(): Kernel
    {
        return $this->service(Kernel::class, fn () => new Kernel($this));
    }
}
