<?php

namespace App\Test;

use App\Application;
use App\Db\Database;
use App\Mail\Attachment;
use App\Mail\Email;
use App\Mail\Transport;
use App\Security\AccessKey;
use App\Security\Jwks;
use App\Security\Signer;
use Firebase\JWT\JWT;
use Phinx\Config\Config;
use Phinx\Migration\Manager;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Application on SQLite in memory (schema from the migrations), emails kept
 * in memory, tokens signed by a key generated for the tests.
 */
abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    protected const ISSUER = 'https://auth.test';

    protected Application $app;
    protected Database $db;
    protected FakeTransport $transport;
    protected string $storage;

    private static ?string $privateKey = null;
    /** @var array<string, mixed>|null */
    private static ?array $jwk = null;

    protected function setUp(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $config = new Config([
            'paths' => ['migrations' => dirname(__DIR__) . '/db/migrations'],
            'environments' => [
                'default_migration_table' => 'notifications_phinxlog',
                'default_environment' => 'test',
                'test' => ['adapter' => 'sqlite', 'connection' => $pdo, 'name' => ':memory:'],
            ],
        ]);
        (new Manager($config, new ArrayInput([]), new NullOutput()))->migrate('test');

        $this->storage = sys_get_temp_dir() . '/notifications-test-' . bin2hex(random_bytes(6));
        $this->db = new Database(null, $pdo);
        $this->transport = new FakeTransport();
        $jwk = self::jwk();
        $this->app = new Application([
            'security' => [
                'max_expires' => 900,
                'jwt' => ['issuer' => self::ISSUER, 'scope' => 'api'],
            ],
            'mail' => ['max_attachments_size' => 1024, 'max_attempts' => 3],
            'http' => ['cors_allowed_origins' => ['https://club.test']],
            'storage' => ['path' => $this->storage],
            'debug' => true,
        ], $this->db, [
            Transport::class => $this->transport,
            Jwks::class => new Jwks('https://auth.test/jwks', $this->storage . '/jwks.json', static fn () => (string) json_encode(['keys' => [$jwk]])),
        ]);
    }

    protected function tearDown(): void
    {
        if (is_file($this->storage . '/jwks.json')) {
            unlink($this->storage . '/jwks.json');
        }
        if (is_dir($this->storage)) {
            rmdir($this->storage);
        }
    }

    protected function key(string $name = 'api'): AccessKey
    {
        return $this->app->keys()->findByName($name) ?? $this->app->keys()->create($name);
    }

    /**
     * Request signed with the key.
     *
     * @param array<string, mixed>|string|null $body array: sent as JSON
     * @param array<string, string> $headers
     * @param array<string, string> $query signed too
     */
    protected function signed(string $method, string $path, AccessKey $key, array|string|null $body = null, array $headers = [], array $query = []): Response
    {
        $content = is_array($body) ? (string) json_encode($body) : (string) $body;
        $expires = time() + 300;
        $headers[Signer::KEY] = $key->keyId;
        $headers[Signer::EXPIRES] = (string) $expires;
        $headers[Signer::SIGNATURE] = Signer::sign($key->secret, $method, $path, $query, $content, $key->keyId, $expires);
        $headers['Content-Type'] = 'application/json';

        return $this->send($method, $query ? $path . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : $path, $headers, $content);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed> response
     */
    protected function publish(array $body, ?AccessKey $key = null): array
    {
        $response = $this->signed('POST', '/notifications', $key ?? $this->key(), $body);
        self::assertContains($response->getStatusCode(), [200, 201], (string) $response->getContent());

        return self::json($response);
    }

    /**
     * Request of a user of the auth server.
     *
     * @param array<string, mixed> $claims replaces the claims of the token
     */
    protected function asUser(string $user, string $method, string $path, array $claims = []): Response
    {
        return $this->send($method, $path, ['Authorization' => 'Bearer ' . $this->token($user, $claims)]);
    }

    /**
     * @param array<string, mixed> $claims
     */
    protected function token(string $user, array $claims = []): string
    {
        self::jwk();

        return JWT::encode($claims + [
            'iss' => self::ISSUER,
            'sub' => $user,
            'aud' => 'club',
            'scopes' => ['openid', 'api'],
            'iat' => time(),
            'exp' => time() + 300,
        ], (string) self::$privateKey, 'RS256', 'test-key');
    }

    /**
     * @param array<string, string> $headers
     */
    protected function send(string $method, string $uri, array $headers = [], ?string $content = null): Response
    {
        $server = ['CONTENT_TYPE' => ''];
        foreach ($headers as $name => $value) {
            $name = strtoupper(str_replace('-', '_', $name));
            if ($name === 'CONTENT_TYPE' || $name === 'CONTENT_LENGTH') {
                $server[$name] = $value;
            } else {
                $server['HTTP_' . $name] = $value;
            }
        }

        return $this->app->kernel()->handle(Request::create('http://notifications.test' . $uri, $method, [], [], [], $server, $content));
    }

    /**
     * @return array<string, mixed>
     */
    protected static function json(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private static function jwk(): array
    {
        if (self::$jwk === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            self::assertNotFalse($key);
            openssl_pkey_export($key, $private);
            $details = openssl_pkey_get_details($key);
            self::$privateKey = $private;
            $b64 = static fn (string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
            self::$jwk = [
                'kty' => 'RSA',
                'kid' => 'test-key',
                'use' => 'sig',
                'alg' => 'RS256',
                'n' => $b64($details['rsa']['n']),
                'e' => $b64($details['rsa']['e']),
            ];
        }

        return self::$jwk;
    }
}

/**
 * Keeps the emails; fails while $failures is positive.
 */
final class FakeTransport implements Transport
{
    /** @var list<array{email: Email, attachments: Attachment[]}> */
    public array $sent = [];
    public int $failures = 0;

    public function send(Email $email, array $attachments): void
    {
        if ($this->failures > 0) {
            $this->failures--;
            throw new \RuntimeException('SMTP Error: could not connect');
        }
        $this->sent[] = ['email' => $email, 'attachments' => $attachments];
    }
}
