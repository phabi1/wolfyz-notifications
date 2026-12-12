<?php

namespace App\Http\Controller;

use App\Application;
use App\Http\ApiException;
use App\Http\Kernel;
use App\Mail\Email;
use App\Notification\Publisher;
use App\Security\AccessKey;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class PublishController
{
    public function __construct(private Application $app)
    {
    }

    /**
     * 201 when published, 200 when the idempotency key was already used
     * ("duplicate": true, nothing published again).
     */
    public function publish(Request $request, AccessKey $key): Response
    {
        try {
            $input = json_decode($request->getContent(), true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ApiException::badRequest('InvalidJson', 'The body must be a JSON object');
        }
        if (!is_array($input) || ($input !== [] && array_is_list($input))) {
            throw ApiException::badRequest('InvalidJson', 'The body must be a JSON object');
        }

        $result = $this->app->publisher()->publish($key, $input);

        return Kernel::json([
            'success' => true,
            'id' => $result['notification']->uuid,
            'duplicate' => $result['duplicate'],
            'in_app' => $result['notification']->userId !== null || $result['notification']->permission !== null,
            'emails' => array_map(static fn (Email $email) => $email->toStatus(), $result['emails']),
        ], $result['duplicate'] ? 200 : 201);
    }

    /**
     * Notifications of the key only.
     */
    public function show(AccessKey $key, string $uuid): Response
    {
        $notification = $this->find($key, $uuid);

        return Kernel::json([
            'success' => true,
            'id' => $notification->uuid,
            'type' => $notification->type,
            'group' => $notification->group,
            'user' => $notification->userId,
            'permission' => $notification->permission,
            'read_at' => $notification->readAt?->format(DATE_ATOM),
            'created_at' => $notification->createdAt->format(DATE_ATOM),
            'emails' => array_map(
                static fn (Email $email) => $email->toStatus(),
                $this->app->emails()->forNotification($notification->id),
            ),
        ]);
    }

    /**
     * Deletes a notification of the key: out of every inbox, with its emails
     * not sent yet (cancelled) and the read states of its users.
     */
    public function delete(AccessKey $key, string $uuid): Response
    {
        $notification = $this->find($key, $uuid);
        $cancelled = count(array_filter(
            $this->app->emails()->forNotification($notification->id),
            static fn (Email $email) => in_array($email->status, [Email::PENDING, Email::SENDING], true),
        ));
        $this->app->notifications()->deleteNotification($notification);

        return Kernel::json(['success' => true, 'deleted' => true, 'cancelled_emails' => $cancelled]);
    }

    /**
     * Deletes the notifications of a group published by the key
     * (?group=...): 200 with the number deleted, 0 when none.
     */
    public function deleteGroup(Request $request, AccessKey $key): Response
    {
        $group = $request->query->get('group');
        if (!is_string($group) || !Publisher::isGroup($group)) {
            throw ApiException::badRequest('InvalidGroup', '"group" is required: letters, digits, ".", "_", ":" and "-"');
        }

        return Kernel::json(['success' => true, 'deleted' => $this->app->notifications()->deleteGroup($key->id, $group)]);
    }

    /**
     * Notifications of the key only: another key gets a 404.
     */
    private function find(AccessKey $key, string $uuid): \App\Notification\Notification
    {
        $notification = $this->app->notifications()->findByUuid($uuid);
        if ($notification === null || $notification->accessKeyId !== $key->id) {
            throw ApiException::notFound('No such notification');
        }

        return $notification;
    }
}
