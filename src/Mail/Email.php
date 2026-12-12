<?php

namespace App\Mail;

final class Email
{
    public const PENDING = 'pending';
    public const SENDING = 'sending';
    public const SENT = 'sent';
    public const FAILED = 'failed';

    /**
     * @param array{email: string, name?: string}|null $replyTo
     * @param string[] $cc
     * @param string[] $bcc
     */
    public function __construct(
        public readonly int $id,
        public readonly int $notificationId,
        public readonly string $toEmail,
        public readonly ?string $toName,
        public readonly string $subject,
        public readonly ?string $html,
        public readonly ?string $text,
        public readonly ?array $replyTo,
        public readonly array $cc,
        public readonly array $bcc,
        public readonly string $status,
        public readonly int $attempts,
        public readonly \DateTimeImmutable $nextAttemptAt,
        public readonly ?string $lastError,
        public readonly ?\DateTimeImmutable $sentAt,
        public readonly \DateTimeImmutable $createdAt,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toStatus(): array
    {
        return [
            'id' => $this->id,
            'to' => $this->toEmail,
            'status' => $this->status,
            'attempts' => $this->attempts,
            'next_attempt_at' => $this->status === self::PENDING ? $this->nextAttemptAt->format(DATE_ATOM) : null,
            'last_error' => $this->lastError,
            'sent_at' => $this->sentAt?->format(DATE_ATOM),
        ];
    }
}
