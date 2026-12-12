<?php

namespace App\Notification;

final class Notification
{
    /**
     * @param array<string, mixed>|null $data
     */
    public function __construct(
        public readonly int $id,
        public readonly string $uuid,
        public readonly int $accessKeyId,
        public readonly ?string $idempotencyKey,
        public readonly ?string $group,
        public readonly string $type,
        public readonly ?string $userId,
        public readonly ?string $permission,
        public readonly ?string $title,
        public readonly ?string $body,
        public readonly ?string $link,
        public readonly ?array $data,
        public readonly ?\DateTimeImmutable $readAt,
        public readonly \DateTimeImmutable $createdAt,
    ) {
    }

    /**
     * As listed in the inbox of the user.
     *
     * @return array<string, mixed>
     */
    public function toInbox(): array
    {
        return [
            'id' => $this->uuid,
            'type' => $this->type,
            'title' => $this->title,
            'body' => $this->body,
            'link' => $this->link,
            'data' => $this->data ?? (object) [],
            'read' => $this->readAt !== null,
            'read_at' => $this->readAt?->format(DATE_ATOM),
            'created_at' => $this->createdAt->format(DATE_ATOM),
        ];
    }
}
