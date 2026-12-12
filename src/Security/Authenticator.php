<?php

namespace App\Security;

use App\Http\ApiException;
use Symfony\Component\HttpFoundation\Request;

/**
 * Finds the access key of a request signed by a publisher (headers).
 */
final class Authenticator
{
    /**
     * @param int $maxExpires longest accepted lifetime of a signature, in seconds
     * @param (\Closure(): int)|null $clock
     */
    public function __construct(
        private AccessKeyRepository $keys,
        private int $maxExpires,
        private ?\Closure $clock = null,
    ) {
    }

    /**
     * @throws ApiException when the request is not signed, or not validly
     */
    public function authenticate(Request $request): AccessKey
    {
        $keyId = $request->headers->get(Signer::KEY);
        $expires = $request->headers->get(Signer::EXPIRES);
        $signature = $request->headers->get(Signer::SIGNATURE);

        if (!is_string($keyId) || !is_string($expires) || !is_string($signature) || $keyId === '' || $signature === '') {
            throw new ApiException(401, 'Unauthenticated', sprintf(
                'Signed requests need the %s, %s and %s headers',
                Signer::KEY,
                Signer::EXPIRES,
                Signer::SIGNATURE,
            ));
        }
        if (!ctype_digit($expires)) {
            throw ApiException::accessDenied(Signer::EXPIRES . ' must be a Unix timestamp');
        }

        $now = $this->clock ? ($this->clock)() : time();
        $expiresAt = (int) $expires;
        if ($expiresAt < $now) {
            throw new ApiException(403, 'RequestExpired', 'The request has expired');
        }
        if ($expiresAt > $now + $this->maxExpires) {
            throw new ApiException(403, 'ExpiresTooFar', sprintf('A signature lasts at most %d seconds', $this->maxExpires));
        }

        $key = $this->keys->findByKeyId($keyId);
        if ($key === null) {
            throw new ApiException(403, 'InvalidAccessKeyId', 'Unknown access key');
        }

        try {
            $expected = Signer::sign(
                $key->secret,
                $request->getMethod(),
                rawurldecode($request->getPathInfo()),
                $request->query->all(),
                $request->getContent(),
                $keyId,
                $expiresAt,
            );
        } catch (\InvalidArgumentException $e) {
            throw ApiException::badRequest('InvalidQuery', $e->getMessage());
        }

        if (!hash_equals($expected, strtolower($signature))) {
            throw new ApiException(403, 'SignatureDoesNotMatch', 'The signature does not match');
        }

        return $key;
    }
}
