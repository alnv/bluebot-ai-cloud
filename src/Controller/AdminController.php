<?php

declare(strict_types=1);

namespace App\Controller;

use App\Domain\Money\MicroCredits;
use App\Domain\Wallet\LedgerType;
use App\Domain\Wallet\WalletType;
use App\Entity\ApiKey;
use App\Entity\Customer;
use App\Http\ApiException;
use App\Http\JsonInput;
use App\Service\Account\ApiKeyService;
use App\Service\Account\CustomerProfile;
use App\Service\Billing\BillingQueries;
use App\Service\Idempotency\IdempotencyService;
use App\Service\Wallet\WalletService;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

#[Route('/admin/v1')]
final class AdminController extends AbstractApiController
{
    /** @param array{terms_version: string, privacy_version: string} $legalConfig */
    public function __construct(
        private readonly CustomerProfile    $profile,
        private readonly ApiKeyService      $keys,
        private readonly WalletService      $wallets,
        private readonly BillingQueries     $queries,
        private readonly IdempotencyService $idempotency,
        private readonly ClockInterface     $clock,
        private readonly LoggerInterface    $billingLogger,
        private readonly array              $legalConfig,
    )
    {
    }

    #[Route('/customers', methods: ['POST'])]
    public function createCustomer(Request $request): JsonResponse
    {
        return $this->idempotency->run($request, 'admin', function () use ($request): JsonResponse {
            $in = JsonInput::fromRequest($request);
            $email = $in->email('email');
            $data = $this->profile->readProfile($in, true);
            $in->assertValid();
            if (null !== $this->em->getRepository(Customer::class)->findOneBy(['email' => $email])) {
                throw ApiException::conflict('A customer with this e-mail address already exists.', 'customer_exists');
            }
            $now = $this->clock->now();
            $customer = new Customer((string)$email, (string)$data['customer_type'], (string)$data['name'], $this->legalConfig['terms_version'], $this->legalConfig['privacy_version'], $now);
            $this->profile->apply($customer, $data);
            $customer->status = Customer::STATUS_ACTIVE;
            $customer->verifiedAt = $now;
            $this->em->persist($customer);
            [$key, $plain] = $this->keys->create($customer, 'Default', null, null, false);
            $this->em->flush();
            $this->wallets->createWallets($customer->id);
            $this->billingLogger->info('Admin created customer.', ['customer_id' => $customer->id]);

            return $this->ok(['customer' => $this->profile->toArray($customer), 'api_key' => ApiKeyService::toArray($key, $plain)], 201);
        });
    }

    #[Route('/customers/{id}', methods: ['GET'])]
    public function showCustomer(string $id): JsonResponse
    {
        $customer = $this->findCustomer($id);
        $data = $this->profile->toArray($customer);
        $data['suspended_at'] = $customer->suspendedAt?->format(\DATE_ATOM);
        $data['suspended_reason'] = $customer->suspendedReason;
        $data['paddle_customer_id'] = $customer->paddleCustomerId;
        $data['wallets'] = $this->queries->walletList($customer->id, true);
        $data['api_keys'] = array_map(static fn(ApiKey $k) => ApiKeyService::toArray($k), $this->em->getRepository(ApiKey::class)->findBy(['customer' => $customer]));

        return $this->ok($data);
    }

    #[Route('/customers/{id}/adjustments', methods: ['POST'])]
    public function adjust(string $id, Request $request): JsonResponse
    {
        return $this->idempotency->run($request, 'admin', function () use ($id, $request): JsonResponse {
            $customer = $this->findCustomer($id);
            $in = JsonInput::fromRequest($request);
            $identifier = $in->string('wallet', true, 100);
            $wallet = null !== $identifier ? WalletType::fromIdentifier($identifier) : null;
            if (null !== $identifier && null === $wallet) {
                $in->add('wallet', 'Unknown wallet. Use "prosearch".');
            }
            $amount = $in->string('amount', true, 20);
            $reason = $in->string('reason', true, 500, 3);
            if (null !== $amount && !preg_match('/^-?\d+(\.\d{1,6})?$/', $amount)) {
                $in->add('amount', 'Amount must be a decimal string in EUR, e.g. "10.00" or "-2.50".');
            }
            $in->assertValid();
            \assert($wallet instanceof WalletType);
            $micro = MicroCredits::fromDecimal((string)$amount);
            if (0 === $micro) {
                throw ApiException::validation(['amount' => ['Amount must not be zero.']]);
            }
            $w = $this->wallets->getWallet($customer->id, $wallet);
            $ref = 'adj_' . Uuid::v7()->toBase58();
            $meta = ['reason' => $reason, 'actor' => 'admin'];
            $result = $micro > 0
                ? $this->wallets->credit($w['id'], $micro, LedgerType::Adjustment, 'adjustment', null, 'admin_adjustment', $ref, $meta)
                : $this->wallets->debit($w['id'], -$micro, LedgerType::Adjustment, null, 'admin_adjustment', $ref, $meta);
            $this->billingLogger->notice('Admin adjustment booked.', ['customer_id' => $customer->id, 'amount' => $micro, 'reference' => $ref]);

            return $this->ok([
                'object' => 'adjustment',
                'id' => $ref,
                'customer_id' => $customer->id,
                'wallet' => $wallet->value,
                'amount' => MicroCredits::toDecimal($micro),
                'balance_after' => MicroCredits::toDecimal($result['balance_after']),
                'ledger_entry_id' => $result['ledger_id'],
                'reason' => $reason,
            ], 201);
        });
    }

    #[Route('/customers/{id}/suspend', methods: ['POST'])]
    public function suspend(string $id, Request $request): JsonResponse
    {
        $customer = $this->findCustomer($id);
        $in = JsonInput::fromRequest($request, true);
        $reason = $in->string('reason', false, 500);
        $in->assertValid();
        if (Customer::STATUS_ACTIVE !== $customer->status) {
            throw ApiException::conflict('Only active customers can be suspended.', 'invalid_status');
        }
        $customer->status = Customer::STATUS_SUSPENDED;
        $customer->suspendedAt = $this->clock->now();
        $customer->suspendedReason = $reason;
        $this->em->flush();

        return $this->showCustomer($id);
    }

    #[Route('/customers/{id}/unsuspend', methods: ['POST'])]
    public function unsuspend(string $id): JsonResponse
    {
        $customer = $this->findCustomer($id);
        if (Customer::STATUS_SUSPENDED !== $customer->status) {
            throw ApiException::conflict('The customer is not suspended.', 'invalid_status');
        }
        $customer->status = Customer::STATUS_ACTIVE;
        $customer->suspendedAt = null;
        $customer->suspendedReason = null;
        $this->em->flush();

        return $this->showCustomer($id);
    }

    #[Route('/reports/margin', methods: ['GET'])]
    public function margin(Request $request): JsonResponse
    {
        $groupBy = (string)$request->query->get('group_by', 'model');
        if (!\in_array($groupBy, ['model', 'day', 'month'], true)) {
            throw ApiException::badRequest('group_by must be one of: model, day, month.', 'invalid_group_by', 'group_by');
        }

        return $this->ok($this->queries->marginReport($groupBy, $this->queryDate($request, 'from'), $this->queryDate($request, 'to', true)));
    }

    private function findCustomer(string $id): Customer
    {
        return $this->em->find(Customer::class, $id) ?? throw ApiException::notFound('Customer not found.');
    }
}
