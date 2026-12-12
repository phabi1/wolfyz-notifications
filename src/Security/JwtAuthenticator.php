<?php

namespace App\Security;

use App\Http\ApiException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Symfony\Component\HttpFoundation\Request;

/**
 * User of the inbox: access token of the auth server
 * ("Authorization: Bearer <token>"), as the API checks it (RS256 signature,
 * validity period, issuer, scope). The user is the subject of the token;
 * its "permissions" claim gives the notifications published for a permission.
 */
final class JwtAuthenticator
{
    /** Tolerated clock difference between the servers, in seconds. */
    private const LEEWAY = 30;

    public function __construct(
        private Jwks $jwks,
        private ?string $issuer,
        private string $requiredScope = 'api',
    ) {
    }

    /**
     * @return Reader subject and permissions of the user
     *
     * @throws ApiException 401 when the token is missing or not valid
     */
    public function authenticate(Request $request): Reader
    {
        if ($this->issuer === null || $this->issuer === '') {
            error_log('[notifications] JWT: no issuer configured (security.jwt.issuer)');
            throw self::unauthenticated();
        }

        $header = (string) $request->headers->get('Authorization', '');
        if (!preg_match('/^Bearer +([A-Za-z0-9\-_]+\.[A-Za-z0-9\-_]+\.[A-Za-z0-9\-_]+)$/', $header, $matches)) {
            throw self::unauthenticated();
        }

        $claims = $this->decode($matches[1]);
        $scopes = $claims['scopes'] ?? null;
        $subject = $claims['sub'] ?? null;
        if (($claims['iss'] ?? null) !== $this->issuer) {
            throw self::unauthenticated('Token of another issuer');
        }
        // Access tokens only: ID tokens have no "scopes" claim
        if (!is_array($scopes) || !in_array($this->requiredScope, $scopes, true)) {
            throw self::unauthenticated(sprintf('Token without the "%s" scope', $this->requiredScope));
        }
        if (!is_string($subject) || $subject === '') {
            throw self::unauthenticated('Token without subject');
        }
        // client_credentials tokens: the client is its own subject, no inbox
        if (in_array($subject, (array) ($claims['aud'] ?? []), true)) {
            throw ApiException::accessDenied('Clients have no inbox');
        }

        $permissions = $claims['permissions'] ?? [];

        return new Reader($subject, is_array($permissions) ? array_values(array_filter($permissions, 'is_string')) : []);
    }

    /** @return array<string, mixed> */
    private function decode(string $token): array
    {
        $previousLeeway = JWT::$leeway;
        JWT::$leeway = self::LEEWAY;
        try {
            foreach ([false, true] as $reload) {
                $keys = $this->jwks->keys($reload);
                if ($keys === []) {
                    if ($reload) {
                        error_log(sprintf('[notifications] JWT: no public key of the auth server (%s: %s)', $this->jwks->getUri(), $this->jwks->getError()));
                        throw self::unauthenticated();
                    }
                    continue;
                }
                try {
                    $claims = json_decode((string) json_encode(JWT::decode($token, $keys)), true);

                    return is_array($claims) ? $claims : throw self::unauthenticated();
                } catch (ExpiredException) {
                    throw self::unauthenticated('Token expired');
                } catch (\UnexpectedValueException $e) {
                    // Unknown key id: the auth server may have rotated its keys
                    if (!$reload && str_contains($e->getMessage(), '"kid"')) {
                        continue;
                    }
                    throw self::unauthenticated('Invalid token');
                } catch (ApiException $e) {
                    throw $e;
                } catch (\Throwable) {
                    throw self::unauthenticated('Invalid token');
                }
            }

            throw self::unauthenticated();
        } finally {
            JWT::$leeway = $previousLeeway;
        }
    }

    private static function unauthenticated(string $message = 'Authentication required'): ApiException
    {
        return new ApiException(401, 'Unauthenticated', $message, ['WWW-Authenticate' => 'Bearer']);
    }
}
