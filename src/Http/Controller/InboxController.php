<?php

namespace App\Http\Controller;

use App\Application;
use App\Http\ApiException;
use App\Http\Kernel;
use App\Notification\Notification;
use App\Security\Reader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Inbox of the user of the access token.
 */
final class InboxController
{
    private const DEFAULT_LIMIT = 20;
    private const MAX_LIMIT = 100;

    public function __construct(private Application $app)
    {
    }

    /**
     * ?limit=20&before=<next of the previous page>&unread=1
     */
    public function list(Request $request, Reader $user): Response
    {
        $limit = $request->query->getInt('limit', self::DEFAULT_LIMIT);
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $before = $request->query->get('before');
        if ($before !== null && !ctype_digit((string) $before)) {
            throw ApiException::badRequest('InvalidCursor', '"before" must be the "next" value of a previous page');
        }

        // One more to know whether there is a next page
        $items = $this->app->notifications()->inbox(
            $user,
            $limit + 1,
            $before !== null ? (int) $before : null,
            $request->query->getBoolean('unread'),
        );
        $next = null;
        if (count($items) > $limit) {
            $items = array_slice($items, 0, $limit);
            $next = (string) end($items)->id;
        }

        return Kernel::json([
            'success' => true,
            'items' => array_map(static fn (Notification $n) => $n->toInbox(), $items),
            'unread_count' => $this->app->notifications()->unreadCount($user),
            'next' => $next,
        ]);
    }

    public function unreadCount(Reader $user): Response
    {
        return Kernel::json(['success' => true, 'count' => $this->app->notifications()->unreadCount($user)]);
    }

    public function read(Reader $user, string $uuid, bool $read): Response
    {
        $notification = $this->find($user, $uuid);
        $read
            ? $this->app->notifications()->markRead($user, $notification)
            : $this->app->notifications()->markUnread($user, $notification);

        return Kernel::json([
            'success' => true,
            'unread_count' => $this->app->notifications()->unreadCount($user),
        ]);
    }

    public function readAll(Reader $user): Response
    {
        $updated = $this->app->notifications()->markAllRead($user);

        return Kernel::json(['success' => true, 'updated' => $updated, 'unread_count' => $this->app->notifications()->unreadCount($user)]);
    }

    public function delete(Reader $user, string $uuid): Response
    {
        $this->app->notifications()->removeFromInbox($user, $this->find($user, $uuid));

        return Kernel::json([
            'success' => true,
            'unread_count' => $this->app->notifications()->unreadCount($user),
        ]);
    }

    private function find(Reader $user, string $uuid): Notification
    {
        return $this->app->notifications()->findForReader($user, $uuid)
            ?? throw ApiException::notFound('No such notification');
    }
}
