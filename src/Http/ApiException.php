<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Domain-level API error. Rendered as OpenAI error (/v1/*) or RFC 7807 problem (everything else).
 */
class ApiException extends \RuntimeException
{
    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>  $extra
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly ?string $openAiType = null,
        public readonly array $headers = [],
        public readonly array $extra = [],
        public readonly ?string $param = null,
    ) {
        parent::__construct($message);
    }

    public static function badRequest(string $message, string $code = 'invalid_request', ?string $param = null): self
    {
        return new self(400, $code, $message, 'invalid_request_error', param: $param);
    }

    /** @param array<string, list<string>> $violations */
    public static function validation(array $violations, string $message = 'The request is invalid.'): self
    {
        return new self(422, 'validation_failed', $message, 'invalid_request_error', extra: ['violations' => $violations]);
    }

    public static function notFound(string $message = 'Not found.'): self
    {
        return new self(404, 'not_found', $message, 'invalid_request_error');
    }

    public static function forbidden(string $message, string $code = 'forbidden'): self
    {
        return new self(403, $code, $message, 'permission_error');
    }

    public static function conflict(string $message, string $code = 'conflict'): self
    {
        return new self(409, $code, $message, 'invalid_request_error');
    }

    public static function tooManyRequests(int $retryAfter, string $message = 'Rate limit exceeded. Please retry later.', string $code = 'rate_limit_exceeded'): self
    {
        return new self(429, $code, $message, 'rate_limit_error', ['Retry-After' => (string) max(1, $retryAfter)]);
    }
}
