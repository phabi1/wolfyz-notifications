<?php

namespace App\Http;

/**
 * Error returned to the client as JSON:
 * {"success": false, "error": {"code": "...", "message": "..."}}
 */
class ApiException extends \RuntimeException
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        private int $status,
        private string $errorCode,
        string $message,
        private array $headers = [],
    ) {
        parent::__construct($message);
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public static function badRequest(string $code, string $message): self
    {
        return new self(400, $code, $message);
    }

    public static function accessDenied(string $message = 'Access denied'): self
    {
        return new self(403, 'AccessDenied', $message);
    }

    public static function notFound(string $message = 'Not found'): self
    {
        return new self(404, 'NotFound', $message);
    }

    /**
     * @param string[] $allowed
     */
    public static function methodNotAllowed(array $allowed): self
    {
        return new self(405, 'MethodNotAllowed', 'Method not allowed', ['Allow' => implode(', ', $allowed)]);
    }
}
