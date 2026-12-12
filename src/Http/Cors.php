<?php

namespace App\Http;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Browser applications (club) read the inbox of the user with a bearer
 * token: no cookie is used.
 */
final class Cors
{
    private const METHODS = 'GET, POST, DELETE, OPTIONS';
    private const HEADERS = 'Authorization, Content-Type';

    /**
     * @param string[] $allowedOrigins "*" allows every origin
     */
    public function __construct(private array $allowedOrigins)
    {
    }

    public function preflight(Request $request): Response
    {
        $response = new Response('', 204);
        $response->headers->set('Access-Control-Allow-Methods', self::METHODS);
        $response->headers->set('Access-Control-Allow-Headers', self::HEADERS);
        $response->headers->set('Access-Control-Max-Age', '86400');

        return $response;
    }

    public function apply(Request $request, Response $response): void
    {
        if (in_array('*', $this->allowedOrigins, true)) {
            $response->headers->set('Access-Control-Allow-Origin', '*');

            return;
        }
        $origin = $request->headers->get('Origin');
        if ($origin !== null && in_array($origin, $this->allowedOrigins, true)) {
            $response->headers->set('Access-Control-Allow-Origin', $origin);
        }
        $response->setVary('Origin', false);
    }
}
