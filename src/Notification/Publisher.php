<?php

namespace App\Notification;

use App\Db\Database;
use App\Http\ApiException;
use App\Mail\Attachment;
use App\Mail\Email;
use App\Mail\EmailRepository;
use App\Security\AccessKey;

/**
 * Publishes a notification sent by a publisher:
 *
 *   {
 *     "type": "membership.request.approved",       required
 *     "idempotency_key": "request-42-approved",    optional, once per key
 *     "group": "membership-request-42",           optional, deleted together
 *     "user": "<subject on the auth server>",      in-app recipient, or
 *     "permission": "membership.request.edit",     every user having it
 *     "title": "...", "body": "...",               in-app content (title
 *     "link": "https://...", "data": {...},        required with "user")
 *     "email": {                                   optional, rendered email
 *       "to": "a@example.com", "to_name": "...",
 *       "subject": "...", "html": "...", "text": "...",   html and/or text
 *       "reply_to": {"email": "...", "name": "..."},
 *       "cc": ["..."], "bcc": ["..."],
 *       "attachments": [{"filename": "...", "content_type": "...", "content": "<base64>"}]
 *     }
 *   }
 *
 * At least one of "user" / "permission" (one of them) and "email".
 */
final class Publisher
{
    private const MAX_BODY = 5000;
    private const MAX_DATA = 16384;
    private const MAX_RECIPIENTS = 20;

    public function __construct(
        private Database $db,
        private NotificationRepository $notifications,
        private EmailRepository $emails,
        private int $maxAttachmentsSize,
    ) {
    }

    /**
     * @param array<mixed> $input decoded JSON body
     * @return array{notification: Notification, emails: Email[], duplicate: bool}
     *
     * @throws ApiException 400 when the input is not valid
     */
    public function publish(AccessKey $key, array $input): array
    {
        $type = self::string($input, 'type', 100, true);
        if (!preg_match('/^[a-z0-9][a-z0-9._-]*$/', (string) $type)) {
            throw self::invalid('type', 'lowercase letters, digits, ".", "_" and "-"');
        }

        $idempotencyKey = self::string($input, 'idempotency_key', 191);
        if ($idempotencyKey !== null) {
            $existing = $this->notifications->findByIdempotencyKey($key->id, $idempotencyKey);
            if ($existing !== null) {
                return ['notification' => $existing, 'emails' => $this->emails->forNotification($existing->id), 'duplicate' => true];
            }
        }

        $group = self::string($input, 'group', 191);
        if ($group !== null && !self::isGroup($group)) {
            throw self::invalid('group', 'letters, digits, ".", "_", ":" and "-"');
        }

        $user = self::string($input, 'user', 191);
        $permission = self::string($input, 'permission', 191);
        if ($permission !== null && !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]*$/', $permission)) {
            throw self::invalid('permission', 'a permission name');
        }
        if ($user !== null && $permission !== null) {
            throw ApiException::badRequest('InvalidNotification', 'Give "user" or "permission", not both');
        }
        $title = self::string($input, 'title', 255, $user !== null || $permission !== null);
        $body = self::string($input, 'body', self::MAX_BODY);
        $link = self::string($input, 'link', 2048);
        if ($link !== null && !preg_match('#^(https?://|/)#i', $link)) {
            throw self::invalid('link', 'an http(s) URL or an absolute path');
        }
        $data = $input['data'] ?? null;
        if ($data !== null) {
            if (!is_array($data) || ($data !== [] && array_is_list($data))) {
                throw self::invalid('data', 'a JSON object');
            }
            if (strlen((string) json_encode($data)) > self::MAX_DATA) {
                throw self::invalid('data', sprintf('at most %d bytes of JSON', self::MAX_DATA));
            }
        }

        $email = isset($input['email']) ? $this->email($input['email']) : null;
        if ($user === null && $permission === null && $email === null) {
            throw ApiException::badRequest('InvalidNotification', 'Give "user" or "permission" (in-app), "email", or both');
        }

        try {
            return $this->db->transaction(function () use ($key, $idempotencyKey, $group, $type, $user, $permission, $title, $body, $link, $data, $email): array {
                $notification = $this->notifications->create($key->id, $idempotencyKey, $group, (string) $type, $user, $permission, $title, $body, $link, $data);
                $emails = [];
                if ($email !== null) {
                    $emails[] = $this->emails->queue(
                        $notification->id,
                        $email['to'],
                        $email['to_name'],
                        $email['subject'],
                        $email['html'],
                        $email['text'],
                        $email['reply_to'],
                        $email['cc'],
                        $email['bcc'],
                        $email['attachments'],
                    );
                }

                return ['notification' => $notification, 'emails' => $emails, 'duplicate' => false];
            });
        } catch (\PDOException $e) {
            // Same idempotency key published at the same time
            if ($idempotencyKey !== null && Database::isUniqueViolation($e)) {
                $existing = $this->notifications->findByIdempotencyKey($key->id, $idempotencyKey);
                if ($existing !== null) {
                    return ['notification' => $existing, 'emails' => $this->emails->forNotification($existing->id), 'duplicate' => true];
                }
            }
            throw $e;
        }
    }

    /**
     * @return array{to: string, to_name: ?string, subject: string, html: ?string, text: ?string, reply_to: ?array{email: string, name?: string}, cc: string[], bcc: string[], attachments: Attachment[]}
     */
    private function email(mixed $input): array
    {
        if (!is_array($input)) {
            throw self::invalid('email', 'an object');
        }
        $to = self::address($input['to'] ?? null, 'email.to');
        $html = self::string($input, 'html', 2 * 1024 * 1024, false, 'email.');
        $text = self::string($input, 'text', 1024 * 1024, false, 'email.');
        if ($html === null && $text === null) {
            throw ApiException::badRequest('InvalidNotification', 'An email needs "html", "text" or both');
        }

        $replyTo = null;
        if (isset($input['reply_to'])) {
            $value = $input['reply_to'];
            if (is_string($value)) {
                $value = ['email' => $value];
            }
            if (!is_array($value)) {
                throw self::invalid('email.reply_to', 'an address or {"email", "name"}');
            }
            $replyTo = ['email' => self::address($value['email'] ?? null, 'email.reply_to.email')];
            $name = self::string($value, 'name', 255, false, 'email.reply_to.');
            if ($name !== null) {
                $replyTo['name'] = $name;
            }
        }

        return [
            'to' => $to,
            'to_name' => self::string($input, 'to_name', 255, false, 'email.'),
            'subject' => (string) self::string($input, 'subject', 998, true, 'email.'),
            'html' => $html,
            'text' => $text,
            'reply_to' => $replyTo,
            'cc' => self::addresses($input['cc'] ?? [], 'email.cc'),
            'bcc' => self::addresses($input['bcc'] ?? [], 'email.bcc'),
            'attachments' => $this->attachments($input['attachments'] ?? []),
        ];
    }

    /**
     * @return Attachment[]
     */
    private function attachments(mixed $input): array
    {
        if (!is_array($input) || !array_is_list($input)) {
            throw self::invalid('email.attachments', 'a list');
        }
        $attachments = [];
        $size = 0;
        foreach ($input as $i => $item) {
            $field = sprintf('email.attachments[%d]', $i);
            if (!is_array($item)) {
                throw self::invalid($field, 'an object');
            }
            $filename = (string) self::string($item, 'filename', 255, true, $field . '.');
            $filename = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\]/u', '_', $filename));
            $contentType = self::string($item, 'content_type', 255, false, $field . '.') ?? 'application/octet-stream';
            if (!preg_match('#^[\w.+-]+/[\w.+-]+$#', $contentType)) {
                throw self::invalid($field . '.content_type', 'a MIME type');
            }
            $content = is_string($item['content'] ?? null) ? base64_decode($item['content'], true) : false;
            if ($content === false) {
                throw self::invalid($field . '.content', 'base64');
            }
            $size += strlen($content);
            if ($size > $this->maxAttachmentsSize) {
                throw ApiException::badRequest('AttachmentsTooLarge', sprintf('Attachments of an email are limited to %d bytes', $this->maxAttachmentsSize));
            }
            $attachments[] = new Attachment($filename, $contentType, $content);
        }

        return $attachments;
    }

    /**
     * @return string[]
     */
    private static function addresses(mixed $input, string $field): array
    {
        if (is_string($input)) {
            $input = [$input];
        }
        if (!is_array($input) || !array_is_list($input) || count($input) > self::MAX_RECIPIENTS) {
            throw self::invalid($field, sprintf('a list of at most %d addresses', self::MAX_RECIPIENTS));
        }

        return array_map(static fn (mixed $address): string => self::address($address, $field), $input);
    }

    private static function address(mixed $value, string $field): string
    {
        if (!is_string($value) || strlen($value) > 255 || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            throw self::invalid($field, 'an email address');
        }

        return $value;
    }

    /**
     * @param array<mixed> $input
     */
    private static function string(array $input, string $name, int $max, bool $required = false, string $prefix = ''): ?string
    {
        $value = $input[$name] ?? null;
        if ($value === null || $value === '') {
            if ($required) {
                throw ApiException::badRequest('InvalidNotification', sprintf('"%s%s" is required', $prefix, $name));
            }

            return null;
        }
        if (!is_string($value)) {
            throw self::invalid($prefix . $name, 'a string');
        }
        if (mb_strlen($value, 'UTF-8') > $max) {
            throw self::invalid($prefix . $name, sprintf('at most %d characters', $max));
        }

        return $value;
    }

    public static function isGroup(string $group): bool
    {
        return strlen($group) <= 191 && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]*$/', $group) === 1;
    }

    private static function invalid(string $field, string $expected): ApiException
    {
        return ApiException::badRequest('InvalidNotification', sprintf('"%s" must be %s', $field, $expected));
    }
}
