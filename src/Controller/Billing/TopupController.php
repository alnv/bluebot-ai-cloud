<?php

declare(strict_types=1);

namespace App\Controller\Billing;

use App\Controller\AbstractApiController;
use App\Domain\Security\Scope;
use App\Domain\Topup\TopupPackageCatalog;
use App\Domain\Wallet\WalletType;
use App\Entity\Topup;
use App\Http\ApiException;
use App\Http\JsonInput;
use App\Service\Billing\TopupService;
use App\Service\Idempotency\IdempotencyService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1')]
final class TopupController extends AbstractApiController
{
    public function __construct(
        private readonly TopupService $topups,
        private readonly TopupPackageCatalog $packages,
        private readonly IdempotencyService $idempotency,
    ) {
    }

    #[Route('/topup-packages', methods: ['GET'])]
    public function packages(): JsonResponse
    {
        $this->apiUser();
        $data = [];
        foreach ($this->packages->all() as $p) {
            $data[] = [
                'id' => $p->id,
                'object' => 'topup_package',
                'wallet' => $p->wallet->value,
                'amount' => $p->amountEur,
                'credit' => $p->amountEur,
                'currency' => 'EUR',
                'tax' => 'Prices are net. VAT is added at checkout depending on your country and customer type (reverse charge for EU businesses with a valid VAT ID).',
                'validity_months' => 12,
            ];
        }

        return $this->ok(['object' => 'list', 'data' => $data]);
    }

    #[Route('/topups', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $user = $this->requireScope(Scope::BillingWrite->value);

        return $this->idempotency->run($request, 'customer:'.$user->customerId, function () use ($request): JsonResponse {
            $in = JsonInput::fromRequest($request);
            $packageId = $in->string('package_id', true, 50);
            $wallet = $in->string('wallet', false, 20);
            $in->assertValid();
            $package = $this->packages->get((string) $packageId);
            if (null !== $package && null !== $wallet && WalletType::fromIdentifier($wallet) !== $package->wallet) {
                throw ApiException::validation(['wallet' => [\sprintf('Package %s belongs to wallet "%s".', $package->id, $package->wallet->value)]]);
            }
            $topup = $this->topups->create($this->customer(), (string) $packageId);

            return $this->ok(TopupService::toArray($topup), 201);
        });
    }

    #[Route('/topups', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $this->requireScope(Scope::BillingRead->value);
        $limit = $this->queryLimit($request);
        $qb = $this->em->getRepository(Topup::class)->createQueryBuilder('t')
            ->where('t.customer = :c')->setParameter('c', $this->customer())
            ->orderBy('t.id', \SortDirection::Descending)
            ->setMaxResults($limit + 1);
        if ($after = $request->query->get('starting_after')) {
            $qb->andWhere('t.id < :after')->setParameter('after', (string) $after);
        }
        if ($status = $request->query->get('status')) {
            $qb->andWhere('t.status = :s')->setParameter('s', (string) $status);
        } else {
            // a pending top-up is only an opened checkout (often abandoned): not listed unless asked for with ?status=pending
            $qb->andWhere('t.status <> :pending')->setParameter('pending', Topup::PENDING);
        }
        /** @var list<Topup> $rows */
        $rows = $qb->getQuery()->getResult();
        $hasMore = \count($rows) > $limit;
        $rows = \array_slice($rows, 0, $limit);

        return $this->ok([
            'object' => 'list',
            'data' => array_map(static fn (Topup $t) => TopupService::toArray($t), $rows),
            'has_more' => $hasMore,
            'next_cursor' => $hasMore && [] !== $rows ? $rows[array_key_last($rows)]->id : null,
        ]);
    }

    #[Route('/topups/{id}', methods: ['GET'])]
    public function show(string $id): JsonResponse
    {
        $this->requireScope(Scope::BillingRead->value);

        return $this->ok(TopupService::toArray($this->find($id)));
    }

    #[Route('/topups/{id}/invoice', methods: ['GET'])]
    public function invoice(string $id): JsonResponse
    {
        $this->requireScope(Scope::BillingRead->value);
        $topup = $this->find($id);

        return $this->ok([
            'object' => 'invoice',
            'topup_id' => $topup->id,
            'url' => $this->topups->invoiceUrl($topup),
            'expires_in' => 3600,
            'notice' => 'Invoices are issued by Paddle (merchant of record). The link expires after one hour.',
        ]);
    }

    private function find(string $id): Topup
    {
        $topup = $this->em->getRepository(Topup::class)->findOneBy(['id' => $id, 'customer' => $this->customer()]);

        return $topup ?? throw ApiException::notFound('Top-up not found.');
    }
}
