<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class ErrorResponder
{
    public static function isOpenAiPath(Request $request): bool
    {
        return str_starts_with($request->getPathInfo(), '/v1/') || '/v1' === $request->getPathInfo();
    }

    public function fromException(Request $request, ApiException $e): JsonResponse
    {
        if (self::isOpenAiPath($request)) {
            $response = $this->openAi($e->status, $e->getMessage(), $e->openAiType ?? $this->defaultOpenAiType($e->status), $e->errorCode, $e->param);
        } else {
            $response = $this->problem($e->status, $e->errorCode, $e->getMessage(), $e->extra);
        }
        foreach ($e->headers as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }

    public function openAi(int $status, string $message, string $type, ?string $code, ?string $param = null): JsonResponse
    {
        return new JsonResponse(['error' => [
            'message' => $message,
            'type' => $type,
            'param' => $param,
            'code' => $code,
        ]], $status);
    }

    /** @param array<string, mixed> $extra */
    public function problem(int $status, string $code, string $detail, array $extra = []): JsonResponse
    {
        $body = [
            'type' => 'urn:bluebot:problem:'.$code,
            'title' => Response::$statusTexts[$status] ?? 'Error',
            'status' => $status,
            'detail' => $detail,
            'code' => $code,
        ] + $extra;

        return new JsonResponse($body, $status, ['Content-Type' => 'application/problem+json']);
    }

    public function forRequest(Request $request, int $status, string $code, string $message): JsonResponse
    {
        return $this->fromException($request, new ApiException($status, $code, $message, $this->defaultOpenAiType($status)));
    }

    private function defaultOpenAiType(int $status): string
    {
        return match (true) {
            401 === $status => 'invalid_request_error',
            402 === $status => 'insufficient_quota',
            403 === $status => 'permission_error',
            429 === $status => 'rate_limit_error',
            $status >= 500 => 'api_error',
            default => 'invalid_request_error',
        };
    }
}
