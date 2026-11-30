<?php

declare(strict_types=1);

namespace App\Controller\Webhook;

use App\Http\ErrorResponder;
use App\Infrastructure\Paddle\PaddleSignatureVerifier;
use App\Message\ProcessPaddleEvent;
use App\Service\Billing\PaddleEventProcessor;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Verifies, stores (idempotent via event_id) and acknowledges quickly; processing happens asynchronously.
 */
final class PaddleWebhookController
{
    public function __construct(
        private readonly PaddleSignatureVerifier $verifier,
        private readonly PaddleEventProcessor $processor,
        private readonly MessageBusInterface $bus,
        private readonly ErrorResponder $errors,
        private readonly LoggerInterface $billingLogger,
    ) {
    }

    #[Route('/webhooks/paddle', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        $raw = $request->getContent();
        if (!$this->verifier->verify($raw, $request->headers->get('Paddle-Signature'))) {
            $this->billingLogger->warning('Rejected Paddle webhook with invalid signature.');

            return $this->errors->problem(401, 'invalid_signature', 'Invalid webhook signature.');
        }
        $eventId = $this->processor->store($raw);
        if (null === $eventId) {
            return $this->errors->problem(400, 'invalid_payload', 'Invalid event payload.');
        }
        if ('' !== $eventId) {
            $this->bus->dispatch(new ProcessPaddleEvent($eventId));
        }

        return new JsonResponse(['received' => true, 'duplicate' => '' === $eventId]);
    }
}
