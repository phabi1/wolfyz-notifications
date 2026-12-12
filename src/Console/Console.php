<?php

namespace App\Console;

use App\Application;
use App\Mail\Email;

/**
 * Administration commands (bin/console).
 */
final class Console
{
    private const USAGE = <<<'TXT'
        Usage: bin/console <command> [arguments] [--options]

        Access keys (publishers)
          key:create <name> [--key-id=<id>] [--secret=<secret>] [--if-not-exists]
          key:delete <name>
          key:list

        Emails
          mail:send [--limit=50]                   (sends the emails due: run it by cron, every minute)
          mail:list [--status=pending|sending|sent|failed] [--limit=20]
          mail:retry <id>                          (sends a failed email again)

        Maintenance
          purge [--days=90]                        (deletes the older notifications and their emails)

        TXT;

    /** @var resource */
    private $out;
    /** @var resource */
    private $err;

    /**
     * @param resource $out
     * @param resource $err
     */
    public function __construct(private Application $app, $out = STDOUT, $err = STDERR)
    {
        $this->out = $out;
        $this->err = $err;
    }

    /**
     * @param string[] $argv arguments, without the script name
     */
    public function run(array $argv): int
    {
        [$arguments, $options] = self::parse($argv);
        $command = array_shift($arguments);

        try {
            return match ($command) {
                'key:create' => $this->keyCreate($arguments, $options),
                'key:delete' => $this->keyDelete($arguments),
                'key:list' => $this->keyList(),
                'mail:send' => $this->mailSend($options),
                'mail:list' => $this->mailList($options),
                'mail:retry' => $this->mailRetry($arguments),
                'purge' => $this->purge($options),
                null, 'help', '--help' => $this->usage(0),
                default => $this->usage(1, sprintf('Unknown command "%s"', $command)),
            };
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return 1;
        }
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string|true> $options
     */
    private function keyCreate(array $arguments, array $options): int
    {
        $name = $this->argument($arguments, 0, 'key name');
        if ($this->app->keys()->findByName($name)) {
            if (isset($options['if-not-exists'])) {
                $this->line(sprintf('Key "%s" already exists', $name));

                return 0;
            }
            throw new \InvalidArgumentException(sprintf('The key "%s" already exists', $name));
        }

        $key = $this->app->keys()->create(
            $name,
            isset($options['key-id']) ? (string) $options['key-id'] : null,
            isset($options['secret']) ? (string) $options['secret'] : null,
        );

        $this->line(sprintf('Key "%s" created', $key->name));
        $this->line('Key id: ' . $key->keyId);
        $this->line('Secret: ' . $key->secret);

        return 0;
    }

    /**
     * @param list<string> $arguments
     */
    private function keyDelete(array $arguments): int
    {
        $name = $this->argument($arguments, 0, 'key name');
        $key = $this->app->keys()->findByName($name) ?? throw new \InvalidArgumentException(sprintf('No key "%s"', $name));
        $this->app->keys()->delete($key);
        $this->line(sprintf('Key "%s" deleted', $name));

        return 0;
    }

    private function keyList(): int
    {
        foreach ($this->app->keys()->all() as $key) {
            $this->line(sprintf('%-30s %-24s %s', $key->name, $key->keyId, $key->createdAt->format('Y-m-d H:i')));
        }

        return 0;
    }

    /**
     * @param array<string, string|true> $options
     */
    private function mailSend(array $options): int
    {
        $result = $this->app->mailWorker()->run($this->intOption($options, 'limit', 50));
        if ($result['sent'] + $result['retried'] + $result['failed'] > 0) {
            $this->line(sprintf('%d sent, %d to retry, %d failed', $result['sent'], $result['retried'], $result['failed']));
        }

        return 0;
    }

    /**
     * @param array<string, string|true> $options
     */
    private function mailList(array $options): int
    {
        $status = isset($options['status']) ? (string) $options['status'] : null;
        if ($status !== null && !in_array($status, [Email::PENDING, Email::SENDING, Email::SENT, Email::FAILED], true)) {
            throw new \InvalidArgumentException('--status is pending, sending, sent or failed');
        }
        foreach ($this->app->emails()->latest($this->intOption($options, 'limit', 20), $status) as $email) {
            $this->line(sprintf(
                '#%-6d %-8s %d  %s  %-30s %s%s',
                $email->id,
                $email->status,
                $email->attempts,
                $email->createdAt->format('Y-m-d H:i'),
                $email->toEmail,
                $email->subject,
                $email->lastError !== null && $email->status !== Email::SENT ? '  [' . $email->lastError . ']' : '',
            ));
        }

        return 0;
    }

    /**
     * @param list<string> $arguments
     */
    private function mailRetry(array $arguments): int
    {
        $id = $this->argument($arguments, 0, 'email id');
        $email = ctype_digit($id) ? $this->app->emails()->find((int) $id) : null;
        if ($email === null) {
            throw new \InvalidArgumentException(sprintf('No email #%s', $id));
        }
        if ($email->status !== Email::FAILED) {
            throw new \InvalidArgumentException(sprintf('Email #%d is %s, not failed', $email->id, $email->status));
        }
        $this->app->emails()->retry($email);
        $this->line(sprintf('Email #%d queued again', $email->id));

        return 0;
    }

    /**
     * @param array<string, string|true> $options
     */
    private function purge(array $options): int
    {
        $days = $this->intOption($options, 'days', 90);
        $before = new \DateTimeImmutable(sprintf('-%d days', $days), new \DateTimeZone('UTC'));
        $this->line(sprintf('%d notification(s) deleted', $this->app->notifications()->purge($before)));

        return 0;
    }

    /**
     * @param array<string, string|true> $options
     */
    private function intOption(array $options, string $name, int $default): int
    {
        if (!isset($options[$name])) {
            return $default;
        }
        $value = $options[$name];
        if (!is_string($value) || !ctype_digit($value) || (int) $value < 1) {
            throw new \InvalidArgumentException(sprintf('--%s takes a positive number', $name));
        }

        return (int) $value;
    }

    /**
     * @param list<string> $arguments
     */
    private function argument(array $arguments, int $index, string $label): string
    {
        if (!isset($arguments[$index]) || $arguments[$index] === '') {
            throw new \InvalidArgumentException(sprintf('Missing argument: %s', $label));
        }

        return $arguments[$index];
    }

    private function usage(int $code, ?string $message = null): int
    {
        if ($message) {
            $this->error($message);
        }
        fwrite($code === 0 ? $this->out : $this->err, self::USAGE);

        return $code;
    }

    private function line(string $text): void
    {
        fwrite($this->out, $text . PHP_EOL);
    }

    private function error(string $text): void
    {
        fwrite($this->err, $text . PHP_EOL);
    }

    /**
     * "--name=value" and "--flag" options.
     *
     * @param list<string> $argv
     * @return array{0: list<string>, 1: array<string, string|true>}
     */
    private static function parse(array $argv): array
    {
        $arguments = [];
        $options = [];
        foreach ($argv as $arg) {
            if (str_starts_with($arg, '--')) {
                [$name, $value] = array_pad(explode('=', substr($arg, 2), 2), 2, true);
                $options[$name] = $value;
            } else {
                $arguments[] = $arg;
            }
        }

        return [$arguments, $options];
    }
}
