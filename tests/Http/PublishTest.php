<?php

namespace App\Test\Http;

use App\Security\Signer;
use App\Test\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class PublishTest extends TestCase
{
    public function testUnsignedRequestIsRefused(): void
    {
        $response = $this->send('POST', '/notifications', [], '{}');

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('Unauthenticated', self::json($response)['error']['code']);
    }

    public function testAlteredBodyIsRefused(): void
    {
        $key = $this->key();
        $body = (string) json_encode(['type' => 'test', 'user' => 'u1', 'title' => 'Hello']);
        $expires = time() + 300;
        $response = $this->send('POST', '/notifications', [
            Signer::KEY => $key->keyId,
            Signer::EXPIRES => (string) $expires,
            Signer::SIGNATURE => Signer::sign($key->secret, 'POST', '/notifications', [], $body, $key->keyId, $expires),
        ], str_replace('u1', 'u2', $body));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('SignatureDoesNotMatch', self::json($response)['error']['code']);
    }

    public function testExpiredAndTooLongSignaturesAreRefused(): void
    {
        $key = $this->key();
        foreach ([time() - 10 => 'RequestExpired', time() + 3600 => 'ExpiresTooFar'] as $expires => $code) {
            $response = $this->send('POST', '/notifications', [
                Signer::KEY => $key->keyId,
                Signer::EXPIRES => (string) $expires,
                Signer::SIGNATURE => Signer::sign($key->secret, 'POST', '/notifications', [], '{}', $key->keyId, $expires),
            ], '{}');
            self::assertSame($code, self::json($response)['error']['code']);
        }
    }

    public function testPublishesInAppNotificationAndEmail(): void
    {
        $response = $this->signed('POST', '/notifications', $this->key(), [
            'type' => 'membership.request.approved',
            'user' => 'user-1',
            'title' => 'Adhésion validée',
            'body' => 'Bienvenue au club',
            'link' => 'https://club.test/membership',
            'data' => ['request' => 42],
            'email' => [
                'to' => 'member@example.com',
                'to_name' => 'Camille Exemple',
                'subject' => 'Votre adhésion',
                'html' => '<p>Bienvenue</p>',
                'text' => 'Bienvenue',
                'reply_to' => ['email' => 'contact@example.com', 'name' => 'Club'],
                'bcc' => ['archive@example.com'],
                'attachments' => [['filename' => 'facture.pdf', 'content_type' => 'application/pdf', 'content' => base64_encode('%PDF-1.4')]],
            ],
        ]);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $json = self::json($response);
        self::assertTrue($json['in_app']);
        self::assertFalse($json['duplicate']);
        self::assertCount(1, $json['emails']);
        self::assertSame('pending', $json['emails'][0]['status']);
        self::assertSame('member@example.com', $json['emails'][0]['to']);

        $notification = $this->app->notifications()->findByUuid($json['id']);
        self::assertNotNull($notification);
        self::assertSame('user-1', $notification->userId);
        self::assertSame(['request' => 42], $notification->data);

        $email = $this->app->emails()->forNotification($notification->id)[0];
        self::assertSame(['email' => 'contact@example.com', 'name' => 'Club'], $email->replyTo);
        self::assertSame(['archive@example.com'], $email->bcc);
        $attachments = $this->app->emails()->attachments($email);
        self::assertSame('%PDF-1.4', $attachments[0]->content);
    }

    public function testEmailOnly(): void
    {
        $json = $this->publish([
            'type' => 'auth.password-reset',
            'email' => ['to' => 'someone@example.com', 'subject' => 'Reset', 'text' => 'Link'],
        ]);

        self::assertFalse($json['in_app']);
        self::assertCount(1, $json['emails']);
    }

    public function testIdempotencyKeyPublishesOnce(): void
    {
        $body = [
            'type' => 'test',
            'idempotency_key' => 'request-42-approved',
            'user' => 'user-1',
            'title' => 'Once',
            'email' => ['to' => 'a@example.com', 'subject' => 'Once', 'text' => 'Once'],
        ];
        $first = $this->publish($body);
        $response = $this->signed('POST', '/notifications', $this->key(), $body);

        self::assertSame(200, $response->getStatusCode());
        $second = self::json($response);
        self::assertTrue($second['duplicate']);
        self::assertSame($first['id'], $second['id']);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) AS n FROM notifications_email')['n']);

        // Another publisher may use the same key
        $other = $this->publish($body, $this->key('wordpress'));
        self::assertNotSame($first['id'], $other['id']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidInputs(): iterable
    {
        yield 'no type' => [['user' => 'u', 'title' => 'T'], '"type" is required'];
        yield 'bad type' => [['type' => 'Bad Type', 'user' => 'u', 'title' => 'T'], '"type" must be'];
        yield 'no recipient' => [['type' => 't', 'title' => 'T'], 'Give "user"'];
        yield 'bad group' => [['type' => 't', 'user' => 'u', 'title' => 'T', 'group' => 'a b'], '"group" must be'];
        yield 'user and permission' => [['type' => 't', 'user' => 'u', 'permission' => 'p', 'title' => 'T'], 'not both'];
        yield 'permission without title' => [['type' => 't', 'permission' => 'membership.request.edit'], '"title" is required'];
        yield 'user without title' => [['type' => 't', 'user' => 'u'], '"title" is required'];
        yield 'javascript link' => [['type' => 't', 'user' => 'u', 'title' => 'T', 'link' => 'javascript:alert(1)'], '"link" must be'];
        yield 'data list' => [['type' => 't', 'user' => 'u', 'title' => 'T', 'data' => [1, 2]], '"data" must be'];
        yield 'bad address' => [['type' => 't', 'email' => ['to' => 'nope', 'subject' => 'S', 'text' => 'x']], '"email.to" must be'];
        yield 'no content' => [['type' => 't', 'email' => ['to' => 'a@example.com', 'subject' => 'S']], 'needs "html", "text"'];
        yield 'no subject' => [['type' => 't', 'email' => ['to' => 'a@example.com', 'text' => 'x']], '"email.subject" is required'];
        yield 'bad base64' => [['type' => 't', 'email' => ['to' => 'a@example.com', 'subject' => 'S', 'text' => 'x', 'attachments' => [['filename' => 'a.txt', 'content' => '***']]]], 'must be base64'];
        yield 'attachments too large' => [['type' => 't', 'email' => ['to' => 'a@example.com', 'subject' => 'S', 'text' => 'x', 'attachments' => [['filename' => 'a.bin', 'content' => base64_encode(str_repeat('x', 2000))]]]], 'limited to 1024 bytes'];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidInputs')]
    public function testInvalidInputIsRefused(array $body, string $message): void
    {
        $response = $this->signed('POST', '/notifications', $this->key(), $body);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString($message, self::json($response)['error']['message']);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) AS n FROM notifications_notification')['n']);
    }

    public function testInvalidJsonIsRefused(): void
    {
        $response = $this->signed('POST', '/notifications', $this->key(), '[1, 2');

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('InvalidJson', self::json($response)['error']['code']);
    }

    public function testStatusIsVisibleToThePublisherOnly(): void
    {
        $json = $this->publish(['type' => 't', 'email' => ['to' => 'a@example.com', 'subject' => 'S', 'text' => 'x']]);

        $response = $this->signed('GET', '/notifications/' . $json['id'], $this->key());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('pending', self::json($response)['emails'][0]['status']);

        $response = $this->signed('GET', '/notifications/' . $json['id'], $this->key('other'));
        self::assertSame(404, $response->getStatusCode());
    }

    public function testThePublisherDeletesItsNotification(): void
    {
        $json = $this->publish([
            'type' => 't',
            'permission' => 'membership.request.edit',
            'title' => 'Bientôt supprimée',
            'email' => ['to' => 'a@example.com', 'subject' => 'S', 'text' => 'x'],
        ]);
        $staff = ['permissions' => ['membership.request.edit']];
        $this->asUser('staff-1', 'POST', '/me/notifications/' . $json['id'] . '/read', $staff);

        // Another key: as if it did not exist
        self::assertSame(404, $this->signed('DELETE', '/notifications/' . $json['id'], $this->key('other'))->getStatusCode());

        $response = $this->signed('DELETE', '/notifications/' . $json['id'], $this->key());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['success' => true, 'deleted' => true, 'cancelled_emails' => 1], self::json($response));

        self::assertSame([], self::json($this->asUser('staff-2', 'GET', '/me/notifications', $staff))['items']);
        self::assertSame(404, $this->signed('GET', '/notifications/' . $json['id'], $this->key())->getStatusCode());
        self::assertSame(404, $this->signed('DELETE', '/notifications/' . $json['id'], $this->key())->getStatusCode());
        foreach (['notifications_email', 'notifications_receipt', 'notifications_notification'] as $table) {
            self::assertSame(0, (int) $this->db->fetchOne("SELECT COUNT(*) AS n FROM $table")['n'], $table);
        }
        // The cancelled email is not sent
        $this->app->mailWorker()->run();
        self::assertSame([], $this->transport->sent);
    }

    public function testThePublisherDeletesAGroup(): void
    {
        $staff = ['permissions' => ['membership.request.edit']];
        $new = $this->publish(['type' => 'membership.request.new', 'group' => 'membership-request-42', 'permission' => 'membership.request.edit', 'title' => 'Nouvelle']);
        $this->publish(['type' => 'membership.request.updated', 'group' => 'membership-request-42', 'permission' => 'membership.request.edit', 'title' => 'Modifiée']);
        $this->publish(['type' => 'membership.request.new', 'group' => 'membership-request-43', 'permission' => 'membership.request.edit', 'title' => 'Autre demande']);
        // Same group name, another publisher: not touched
        $this->publish(['type' => 't', 'group' => 'membership-request-42', 'permission' => 'membership.request.edit', 'title' => 'Autre éditeur'], $this->key('other'));
        self::assertSame('membership-request-42', self::json($this->signed('GET', '/notifications/' . $new['id'], $this->key()))['group']);

        $response = $this->signed('DELETE', '/notifications', $this->key(), null, [], ['group' => 'membership-request-42']);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['success' => true, 'deleted' => 2], self::json($response));
        self::assertSame(
            ['Autre éditeur', 'Autre demande'],
            array_column(self::json($this->asUser('staff-1', 'GET', '/me/notifications', $staff))['items'], 'title'),
        );

        // Again: nothing left
        self::assertSame(0, self::json($this->signed('DELETE', '/notifications', $this->key(), null, [], ['group' => 'membership-request-42']))['deleted']);
        // The group is required, and signed with the query
        self::assertSame(400, $this->signed('DELETE', '/notifications', $this->key())->getStatusCode());
        self::assertSame(400, $this->signed('DELETE', '/notifications', $this->key(), null, [], ['group' => 'bad group'])->getStatusCode());
    }

    public function testHealthAndUnknownRoutes(): void
    {
        self::assertSame(200, $this->send('GET', '/health')->getStatusCode());
        self::assertSame(404, $this->send('GET', '/nothing')->getStatusCode());
        self::assertSame(405, $this->signed('PUT', '/notifications', $this->key(), '{}')->getStatusCode());
    }
}
