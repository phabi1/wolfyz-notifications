<?php

namespace App\Http;

use App\Application;
use App\Http\Controller\InboxController;
use App\Http\Controller\PublishController;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Routes:
 *
 *   GET    /health                           service up (no authentication)
 *
 * Publishers (signed request, App\Security\Signer):
 *   POST   /notifications                    publish (App\Notification\Publisher)
 *   DELETE /notifications?group=...          delete the notifications of a group
 *   GET    /notifications/{id}               notification and email status
 *   DELETE /notifications/{id}               delete it (and its unsent emails)
 *
 * Users (access token of the auth server):
 *   GET    /me/notifications                 inbox (?limit, before, unread=1)
 *   GET    /me/notifications/unread-count
 *   POST   /me/notifications/read-all
 *   POST   /me/notifications/{id}/read
 *   POST   /me/notifications/{id}/unread
 *   DELETE /me/notifications/{id}
 */
final class Kernel
{
    private const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    public function __construct(private Application $app)
    {
    }

    public function run(): void
    {
        $this->handle(Request::createFromGlobals())->send();
    }

    public function handle(Request $request): Response
    {
        try {
            $response = $request->getMethod() === 'OPTIONS'
                ? $this->app->cors()->preflight($request)
                : $this->dispatch($request);
        } catch (ApiException $e) {
            $response = self::error($e->getStatus(), $e->getErrorCode(), $e->getMessage());
            $response->headers->add($e->getHeaders());
        } catch (BadRequestException $e) {
            $response = self::error(400, 'BadRequest', $e->getMessage());
        } catch (\Throwable $e) {
            error_log('[notifications] ' . $e);
            $response = self::error(500, 'InternalError', $this->app->debug() ? $e->getMessage() : 'Internal error');
        }

        $this->app->cors()->apply($request, $response);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'no-store');
        $response->prepare($request);

        return $response;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function json(array $data, int $status = 200): JsonResponse
    {
        $response = new JsonResponse($data, $status);
        $response->setEncodingOptions(JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $response;
    }

    public static function error(int $status, string $code, string $message): JsonResponse
    {
        return self::json(['success' => false, 'error' => ['code' => $code, 'message' => $message]], $status);
    }

    private function dispatch(Request $request): Response
    {
        $method = $request->getMethod();
        $path = '/' . trim(rawurldecode($request->getPathInfo()), '/');

        if ($path === '/health') {
            self::allow($method, ['GET']);

            return self::json(['success' => true]);
        }

        if ($path === '/notifications') {
            self::allow($method, ['POST', 'DELETE']);
            $key = $this->app->authenticator()->authenticate($request);
            $controller = new PublishController($this->app);

            return $method === 'DELETE' ? $controller->deleteGroup($request, $key) : $controller->publish($request, $key);
        }
        if (preg_match('#^/notifications/(' . self::UUID . ')$#', $path, $m)) {
            self::allow($method, ['GET', 'DELETE']);
            $key = $this->app->authenticator()->authenticate($request);
            $controller = new PublishController($this->app);

            return $method === 'DELETE' ? $controller->delete($key, $m[1]) : $controller->show($key, $m[1]);
        }

        if (str_starts_with($path . '/', '/me/notifications/')) {
            $inbox = new InboxController($this->app);
            $routes = [
                '#^/me/notifications$#' => ['GET', fn () => $inbox->list($request, $this->user($request))],
                '#^/me/notifications/unread-count$#' => ['GET', fn () => $inbox->unreadCount($this->user($request))],
                '#^/me/notifications/read-all$#' => ['POST', fn () => $inbox->readAll($this->user($request))],
                '#^/me/notifications/(' . self::UUID . ')/read$#' => ['POST', fn (string $id) => $inbox->read($this->user($request), $id, true)],
                '#^/me/notifications/(' . self::UUID . ')/unread$#' => ['POST', fn (string $id) => $inbox->read($this->user($request), $id, false)],
                '#^/me/notifications/(' . self::UUID . ')$#' => ['DELETE', fn (string $id) => $inbox->delete($this->user($request), $id)],
            ];
            foreach ($routes as $pattern => [$allowed, $action]) {
                if (preg_match($pattern, $path, $m)) {
                    self::allow($method, [$allowed]);

                    return $action(...array_slice($m, 1));
                }
            }
        }

        throw ApiException::notFound(sprintf('No route for %s %s', $method, $path));
    }

    private function user(Request $request): \App\Security\Reader
    {
        return $this->app->jwtAuthenticator()->authenticate($request);
    }

    /**
     * @param string[] $allowed
     */
    private static function allow(string $method, array $allowed): void
    {
        if (!in_array($method, $allowed, true) && !($method === 'HEAD' && in_array('GET', $allowed, true))) {
            throw ApiException::methodNotAllowed([...$allowed, 'OPTIONS']);
        }
    }
}
