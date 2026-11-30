<?php

declare(strict_types=1);

namespace App\Controller\Billing;

use App\Controller\AbstractApiController;
use App\Domain\Security\Scope;
use App\Domain\Wallet\LedgerType;
use App\Domain\Wallet\WalletType;
use App\Http\ApiException;
use App\Service\Billing\BillingQueries;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1/wallets')]
final class WalletController extends AbstractApiController
{
    public function __construct(private readonly BillingQueries $queries)
    {
    }

    #[Route('', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $this->requireScope(Scope::BillingRead->value);
        $customer = $this->customer();
        $data = [];
        foreach (WalletType::cases() as $type) {
            $data[] = $this->queries->wallet($customer->id, $type, false);
        }

        return $this->ok(['object' => 'list', 'data' => $data]);
    }

    #[Route('/{type}', methods: ['GET'])]
    public function show(string $type): JsonResponse
    {
        $this->requireScope(Scope::BillingRead->value);

        return $this->ok($this->queries->wallet($this->customer()->id, $this->type($type), true));
    }

    #[Route('/{type}/lots', methods: ['GET'])]
    public function lots(string $type, Request $request): JsonResponse
    {
        $this->requireScope(Scope::BillingRead->value);
        $includeEmpty = 'true' === $request->query->get('include_empty');

        return $this->ok(['object' => 'list', 'data' => $this->queries->lots($this->customer()->id, $this->type($type), $includeEmpty)]);
    }

    #[Route('/{type}/ledger', methods: ['GET'])]
    public function ledger(string $type, Request $request): JsonResponse
    {
        $this->requireScope(Scope::BillingRead->value);
        $entryType = $request->query->get('type');
        if (null !== $entryType && null === LedgerType::tryFrom((string) $entryType)) {
            throw ApiException::badRequest('Unknown ledger entry type.', 'invalid_type', 'type');
        }

        return $this->ok($this->queries->ledger(
            $this->customer()->id,
            $this->type($type),
            $this->queryDate($request, 'from'),
            $this->queryDate($request, 'to', true),
            null !== $entryType ? (string) $entryType : null,
            $request->query->get('starting_after') ? (string) $request->query->get('starting_after') : null,
            $this->queryLimit($request),
        ));
    }

    private function type(string $type): WalletType
    {
        return WalletType::tryFrom($type) ?? throw ApiException::notFound('Unknown wallet. Use "text" or "embedding".');
    }
}
