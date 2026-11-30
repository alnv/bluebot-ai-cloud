<?php

declare(strict_types=1);

namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Assigns a request id, enforces the body size limit, adds the X-Request-Id header.
 */
final class RequestIdListener
{
    public const ATTRIBUTE = '_request_id';

    public function __construct(private readonly int $maxBodyBytes)
    {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 4096)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $request->attributes->set(self::ATTRIBUTE, 'req_'.bin2hex(random_bytes(12)));

        $length = $request->headers->get('Content-Length');
        if (null !== $length && (int) $length > $this->maxBodyBytes) {
            throw new HttpException(413, \sprintf('Request body exceeds the limit of %d bytes.', $this->maxBodyBytes));
        }
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -100)]
    public function onResponse(ResponseEvent $event): void
    {
        $id = $event->getRequest()->attributes->get(self::ATTRIBUTE);
        if (\is_string($id)) {
            $event->getResponse()->headers->set('X-Request-Id', $id);
        }
        $event->getResponse()->headers->set('X-Content-Type-Options', 'nosniff');
    }
}
