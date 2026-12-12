<?php

namespace App\Test;

use App\Console\Console;

final class ConsoleTest extends TestCase
{
    /**
     * @param string[] $argv
     * @return array{int, string, string}
     */
    private function console(array $argv): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        self::assertIsResource($err);
        $code = (new Console($this->app, $out, $err))->run($argv);
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    public function testKeys(): void
    {
        [$code, $out] = $this->console(['key:create', 'api', '--key-id=NKDEVAPI0000000000', '--secret=dev-secret-0123456789-abc']);
        self::assertSame(0, $code);
        self::assertStringContainsString('NKDEVAPI0000000000', $out);

        [$code, $out] = $this->console(['key:create', 'api', '--if-not-exists']);
        self::assertSame(0, $code);
        self::assertStringContainsString('already exists', $out);

        [$code, , $err] = $this->console(['key:create', 'api']);
        self::assertSame(1, $code);
        self::assertStringContainsString('already exists', $err);

        [, $out] = $this->console(['key:list']);
        self::assertStringContainsString('api', $out);

        // Kept while it has notifications
        $this->publish(['type' => 't', 'user' => 'u', 'title' => 'T'], $this->key('api'));
        [$code, , $err] = $this->console(['key:delete', 'api']);
        self::assertSame(1, $code);
        self::assertStringContainsString('still has notifications', $err);
    }

    public function testMailCommandsAndPurge(): void
    {
        $this->publish(['type' => 't', 'user' => 'u', 'title' => 'T', 'email' => ['to' => 'a@example.com', 'subject' => 'Hello', 'text' => 'x']]);
        $this->transport->failures = 10;
        $this->app->emails()->markError($this->app->emails()->latest(1)[0], 'boom', null);

        [, $out] = $this->console(['mail:list', '--status=failed']);
        self::assertStringContainsString('Hello', $out);
        self::assertStringContainsString('[boom]', $out);

        [$code, $out] = $this->console(['mail:retry', (string) $this->app->emails()->latest(1)[0]->id]);
        self::assertSame(0, $code, $out);
        $this->transport->failures = 0;
        [, $out] = $this->console(['mail:send']);
        self::assertSame("1 sent, 0 to retry, 0 failed\n", $out);

        [, $out] = $this->console(['purge', '--days=1']);
        self::assertSame("0 notification(s) deleted\n", $out);
        $this->db->execute("UPDATE notifications_notification SET created_at = '2000-01-01 00:00:00'");
        [, $out] = $this->console(['purge', '--days=1']);
        self::assertSame("1 notification(s) deleted\n", $out);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) AS n FROM notifications_email')['n']);
    }
}
