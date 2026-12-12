<?php

namespace App\Test;

use App\Security\Signer;
use PHPUnit\Framework\TestCase;

final class SignerTest extends TestCase
{
    /**
     * Reference signature, also checked by the copy of the signer in the
     * API (tests/Notification/SignerTest.php): change both together.
     */
    public function testReferenceSignature(): void
    {
        $signature = Signer::sign(
            'reference-secret-0123456789',
            'post',
            '/notifications',
            ['b' => '2', 'a' => 'x y'],
            '{"type":"test"}',
            'NKREFERENCE0000000',
            1767225600,
        );

        self::assertSame(
            implode("\n", [
                'NOTIFICATIONS-HMAC-SHA256',
                'POST',
                '/notifications',
                'a=x%20y&b=2',
                hash('sha256', '{"type":"test"}'),
                'NKREFERENCE0000000',
                '1767225600',
            ]),
            Signer::stringToSign('post', '/notifications', ['b' => '2', 'a' => 'x y'], '{"type":"test"}', 'NKREFERENCE0000000', 1767225600),
        );
        self::assertSame(hash_hmac('sha256', Signer::stringToSign('POST', '/notifications', ['a' => 'x y', 'b' => '2'], '{"type":"test"}', 'NKREFERENCE0000000', 1767225600), 'reference-secret-0123456789'), $signature);
        self::assertSame('615b43f54a22ed1422e038c25c6eb7b324143e0aa965fd8244dd3338f6254438', $signature);
    }
}
