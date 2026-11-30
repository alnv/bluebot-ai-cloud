<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Http\ApiException;
use App\Http\ErrorResponder;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Every error is JSON: OpenAI format below /v1, RFC 7807 elsewhere.
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, priority: -10)]
final class ExceptionListener
{
    public function __construct(private readonly ErrorResponder $responder, private readonly LoggerInterface $logger)
    {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        $e = $event->getThrowable();
        $request = $event->getRequest();

        if ($e instanceof AuthenticationException || $e instanceof AccessDeniedException) {
            return; // handled by the security component (entry points / authenticators)
        }

        if (!$e instanceof ApiException) {
            if ($e instanceof HttpExceptionInterface) {
                $status = $e->getStatusCode();
                $code = match ($status) {
                    404 => 'not_found',
                    405 => 'method_not_allowed',
                    413 => 'payload_too_large',
                    415 => 'unsupported_media_type',
                    default => 'http_error',
                };
                $message = $status >= 500 ? 'Internal server error.' : ('' !== $e->getMessage() && 404 !== $status ? $e->getMessage() : (404 === $status ? 'Not found.' : 'Request error.'));
                $e = new ApiException($status, $code, $message, headers: $e->getHeaders());
            } else {
                $this->logger->error('Unhandled exception: {class}: {message}', [
                    'class' => $e::class,
                    'message' => $e->getMessage(),
                    'file' => $e->getFile().':'.$e->getLine(),
                ]);
                $e = new ApiException(500, 'internal_error', 'Internal server error.', 'api_error');
            }
        }

        $event->setResponse($this->responder->fromException($request, $e));
    }
}
