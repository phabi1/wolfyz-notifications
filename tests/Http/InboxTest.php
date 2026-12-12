<?php

namespace App\Test\Http;

use App\Test\TestCase;

final class InboxTest extends TestCase
{
    /**
     * @return string id of the notification
     */
    private function notify(string $user, string $title): string
    {
        return $this->publish(['type' => 'test', 'user' => $user, 'title' => $title])['id'];
    }

    public function testTokenIsRequired(): void
    {
        $response = $this->send('GET', '/me/notifications');
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('Bearer', $response->headers->get('WWW-Authenticate'));

        $response = $this->send('GET', '/me/notifications', ['Authorization' => 'Bearer a.b.c']);
        self::assertSame(401, $response->getStatusCode());
    }

    public function testTokensOfAnotherIssuerScopeOrClientAreRefused(): void
    {
        self::assertSame(401, $this->asUser('user-1', 'GET', '/me/notifications', ['iss' => 'https://evil.test'])->getStatusCode());
        self::assertSame(401, $this->asUser('user-1', 'GET', '/me/notifications', ['scopes' => ['openid']])->getStatusCode());
        self::assertSame(401, $this->asUser('user-1', 'GET', '/me/notifications', ['exp' => time() - 3600])->getStatusCode());
        // client_credentials: the client is its own subject
        self::assertSame(403, $this->asUser('club', 'GET', '/me/notifications')->getStatusCode());
    }

    public function testListsTheNotificationsOfTheUserOnly(): void
    {
        $this->notify('user-1', 'First');
        $this->notify('user-2', 'Not mine');
        $this->notify('user-1', 'Second');
        $this->publish(['type' => 'test', 'email' => ['to' => 'a@example.com', 'subject' => 'S', 'text' => 'x']]);

        $response = $this->asUser('user-1', 'GET', '/me/notifications');

        self::assertSame(200, $response->getStatusCode());
        $json = self::json($response);
        self::assertSame(['Second', 'First'], array_column($json['items'], 'title'));
        self::assertSame(2, $json['unread_count']);
        self::assertNull($json['next']);
        self::assertFalse($json['items'][0]['read']);
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function testPagination(): void
    {
        foreach (range(1, 5) as $i) {
            $this->notify('user-1', 'N' . $i);
        }

        $page = self::json($this->asUser('user-1', 'GET', '/me/notifications?limit=2'));
        self::assertSame(['N5', 'N4'], array_column($page['items'], 'title'));
        $page = self::json($this->asUser('user-1', 'GET', '/me/notifications?limit=2&before=' . $page['next']));
        self::assertSame(['N3', 'N2'], array_column($page['items'], 'title'));
        $page = self::json($this->asUser('user-1', 'GET', '/me/notifications?limit=2&before=' . $page['next']));
        self::assertSame(['N1'], array_column($page['items'], 'title'));
        self::assertNull($page['next']);

        self::assertSame(400, $this->asUser('user-1', 'GET', '/me/notifications?before=abc')->getStatusCode());
    }

    public function testReadUnreadAndReadAll(): void
    {
        $first = $this->notify('user-1', 'First');
        $this->notify('user-1', 'Second');

        $json = self::json($this->asUser('user-1', 'POST', '/me/notifications/' . $first . '/read'));
        self::assertSame(1, $json['unread_count']);
        $unread = self::json($this->asUser('user-1', 'GET', '/me/notifications?unread=1'));
        self::assertSame(['Second'], array_column($unread['items'], 'title'));

        $json = self::json($this->asUser('user-1', 'POST', '/me/notifications/' . $first . '/unread'));
        self::assertSame(2, $json['unread_count']);

        $json = self::json($this->asUser('user-1', 'POST', '/me/notifications/read-all'));
        self::assertSame(2, $json['updated']);
        self::assertSame(0, self::json($this->asUser('user-1', 'GET', '/me/notifications/unread-count'))['count']);
    }

    public function testCannotTouchTheNotificationsOfOthers(): void
    {
        $id = $this->notify('user-2', 'Not mine');

        self::assertSame(404, $this->asUser('user-1', 'POST', '/me/notifications/' . $id . '/read')->getStatusCode());
        self::assertSame(404, $this->asUser('user-1', 'DELETE', '/me/notifications/' . $id)->getStatusCode());
        self::assertSame(1, self::json($this->asUser('user-2', 'GET', '/me/notifications/unread-count'))['count']);
    }

    public function testDeleteKeepsAWaitingEmail(): void
    {
        $plain = $this->notify('user-1', 'Plain');
        $withEmail = $this->publish([
            'type' => 'test',
            'user' => 'user-1',
            'title' => 'With email',
            'email' => ['to' => 'a@example.com', 'subject' => 'S', 'text' => 'x'],
        ])['id'];

        self::assertSame(200, $this->asUser('user-1', 'DELETE', '/me/notifications/' . $plain)->getStatusCode());
        self::assertSame(200, $this->asUser('user-1', 'DELETE', '/me/notifications/' . $withEmail)->getStatusCode());

        self::assertSame([], self::json($this->asUser('user-1', 'GET', '/me/notifications'))['items']);
        self::assertNull($this->app->notifications()->findByUuid($plain));
        // Out of the inbox, still sent
        self::assertNull($this->app->notifications()->findByUuid($withEmail)?->userId);
        $this->app->mailWorker()->run();
        self::assertCount(1, $this->transport->sent);
    }

    public function testNotificationOfAPermissionReachesEveryUserHavingIt(): void
    {
        $id = $this->publish([
            'type' => 'membership.request.new',
            'permission' => 'membership.request.edit',
            'title' => 'Nouvelle demande',
            'link' => '/membership/campaign/1/requests/42',
        ])['id'];
        $staff = ['permissions' => ['membership.request.view', 'membership.request.edit']];

        foreach (['staff-1', 'staff-2'] as $user) {
            $json = self::json($this->asUser($user, 'GET', '/me/notifications', $staff));
            self::assertSame(['Nouvelle demande'], array_column($json['items'], 'title'));
            self::assertSame(1, $json['unread_count']);
        }
        // Not without the permission
        self::assertSame([], self::json($this->asUser('member', 'GET', '/me/notifications', ['permissions' => ['membership.request.view']]))['items']);
        self::assertSame(404, $this->asUser('member', 'POST', '/me/notifications/' . $id . '/read')->getStatusCode());

        // Read and removed by each user on their own
        self::assertSame(0, self::json($this->asUser('staff-1', 'POST', '/me/notifications/' . $id . '/read', $staff))['unread_count']);
        self::assertSame(1, self::json($this->asUser('staff-2', 'GET', '/me/notifications/unread-count', $staff))['count']);
        self::assertTrue(self::json($this->asUser('staff-1', 'GET', '/me/notifications', $staff))['items'][0]['read']);
        self::assertSame(1, self::json($this->asUser('staff-1', 'POST', '/me/notifications/' . $id . '/unread', $staff))['unread_count']);

        self::assertSame(200, $this->asUser('staff-1', 'DELETE', '/me/notifications/' . $id, $staff)->getStatusCode());
        self::assertSame([], self::json($this->asUser('staff-1', 'GET', '/me/notifications', $staff))['items']);
        self::assertSame(1, self::json($this->asUser('staff-2', 'GET', '/me/notifications', $staff))['unread_count']);

        // Read all: the notifications of the user and those of their permissions
        $this->notify('staff-2', 'Personnelle');
        $json = self::json($this->asUser('staff-2', 'POST', '/me/notifications/read-all', $staff));
        self::assertSame(2, $json['updated']);
        self::assertSame(0, $json['unread_count']);
        self::assertSame(0, self::json($this->asUser('staff-2', 'POST', '/me/notifications/read-all', $staff))['updated']);

        // Purged with their receipts
        $this->db->execute("UPDATE notifications_notification SET created_at = '2000-01-01 00:00:00'");
        self::assertSame(2, $this->app->notifications()->purge(new \DateTimeImmutable('-1 day')));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) AS n FROM notifications_receipt')['n']);
    }

    public function testCors(): void
    {
        $response = $this->send('OPTIONS', '/me/notifications', ['Origin' => 'https://club.test']);
        self::assertSame(204, $response->getStatusCode());
        self::assertStringContainsString('Authorization', (string) $response->headers->get('Access-Control-Allow-Headers'));
        self::assertSame('https://club.test', $response->headers->get('Access-Control-Allow-Origin'));

        $response = $this->send('GET', '/me/notifications', ['Origin' => 'https://evil.test']);
        self::assertNull($response->headers->get('Access-Control-Allow-Origin'));
    }
}
