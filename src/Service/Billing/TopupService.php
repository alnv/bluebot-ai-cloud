<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Domain\Money\MicroCredits;
use App\Domain\Topup\TopupPackageCatalog;
use App\Domain\Wallet\WalletType;
use App\Entity\Customer;
use App\Entity\Topup;
use App\Http\ApiException;
use App\Infrastructure\Paddle\PaddleApiException;
use App\Infrastructure\Paddle\PaddleClientInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final class TopupService
{
    /** @param array{checkout_url: string} $paddleConfig */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TopupPackageCatalog $packages,
        private readonly PaddleClientInterface $paddle,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $billingLogger,
        private readonly array $paddleConfig,
    ) {
    }

    public function create(Customer $customer, string $packageId): Topup
    {
        if (!$customer->isActive()) {
            throw ApiException::forbidden('Only active accounts can top up.', 'account_not_active');
        }
        $package = $this->packages->get($packageId);
        if (null === $package) {
            throw ApiException::validation(['package_id' => [\sprintf('Unknown package. Available: %s.', implode(', ', array_keys($this->packages->all())))]]);
        }
        if ('' === $package->priceId) {
            $this->billingLogger->critical('Paddle price id for package {package} is not configured.', ['package' => $package->id]);
            throw new ApiException(503, 'package_unavailable', 'This package is temporarily unavailable.');
        }

        try {
            $this->syncPaddleCustomer($customer);
            $topup = new Topup($customer, $package->wallet->value, $package->id, $package->amountMicro, $package->priceId, $this->clock->now());
            $txn = $this->paddle->createTransaction($package->priceId, (string) $customer->paddleCustomerId, $customer->paddleBusinessId, [
                'customer_id' => $customer->id,
                'wallet_type' => $package->wallet->value,
                'package_id' => $package->id,
                'topup_id' => $topup->id,
            ], self::normalizeCheckoutUrl($this->paddleConfig['checkout_url']));
        } catch (PaddleApiException $e) {
            $this->billingLogger->error('Paddle transaction could not be created: {message}', ['message' => $e->getMessage(), 'customer_id' => $customer->id]);
            throw new ApiException(502, 'payment_provider_error', 'The payment provider is currently unavailable. Please retry later.');
        }

        $topup->paddleTransactionId = $txn['id'];
        $topup->checkoutUrl = $txn['checkout_url'];
        $this->em->persist($topup);
        $this->em->flush();

        return $topup;
    }

    /**
     * Collapses duplicate slashes in the path: PADDLE_CHECKOUT_URL is usually "${APP_PUBLIC_URL}/checkout",
     * and APP_PUBLIC_URL with a trailing slash would give "https://host//checkout" (404 after the payment link).
     */
    public static function normalizeCheckoutUrl(string $url): string
    {
        $url = trim($url);
        if ('' === $url) {
            return '';
        }
        $parts = parse_url($url);
        if (false === $parts || !isset($parts['path'])) {
            return $url;
        }
        $path = preg_replace('#/{2,}#', '/', $parts['path']) ?? $parts['path'];
        $prefix = substr($url, 0, strpos($url, $parts['path'], isset($parts['host']) ? strpos($url, $parts['host']) : 0));

        return $prefix.$path.substr($url, \strlen($prefix) + \strlen($parts['path']));
    }

    public function invoiceUrl(Topup $topup): string
    {
        if (!\in_array($topup->status, [Topup::COMPLETED, Topup::REFUNDED, Topup::PARTIALLY_REFUNDED], true) || null === $topup->paddleTransactionId) {
            throw ApiException::conflict('An invoice is only available for completed top-ups.', 'invoice_not_available');
        }
        try {
            return $this->paddle->getInvoiceUrl($topup->paddleTransactionId);
        } catch (PaddleApiException $e) {
            $this->billingLogger->error('Paddle invoice lookup failed: {message}', ['message' => $e->getMessage()]);
            throw new ApiException(502, 'payment_provider_error', 'The invoice is currently unavailable. Please retry later.');
        }
    }

    /** Creates/updates the Paddle customer (and business for B2B with company data) so Paddle can calculate taxes. */
    private function syncPaddleCustomer(Customer $customer): void
    {
        if (null === $customer->paddleCustomerId) {
            $customer->paddleCustomerId = $this->paddle->createCustomer($customer->email, $customer->name, ['customer_id' => $customer->id]);
        }
        if ($customer->isBusiness() && null !== $customer->companyName) {
            if (null === $customer->paddleBusinessId) {
                $customer->paddleBusinessId = $this->paddle->createBusiness($customer->paddleCustomerId, $customer->companyName, $customer->vatId);
            } else {
                $this->paddle->updateBusiness($customer->paddleCustomerId, $customer->paddleBusinessId, $customer->companyName, $customer->vatId);
            }
        } else {
            $customer->paddleBusinessId = null;
        }
        $this->em->flush();
    }

    /** @return array<string, mixed> */
    public static function toArray(Topup $t): array
    {
        return [
            'id' => $t->id,
            'object' => 'topup',
            'status' => $t->status,
            'wallet' => WalletType::fromIdentifier($t->walletType)?->value ?? $t->walletType,
            'package_id' => $t->packageId,
            'amount' => MicroCredits::toDecimal($t->amount),
            'currency' => 'EUR',
            'refunded_amount' => MicroCredits::toDecimal($t->refundedAmount),
            'checkout_url' => Topup::PENDING === $t->status ? $t->checkoutUrl : null,
            'paddle_transaction_id' => $t->paddleTransactionId,
            'created_at' => $t->createdAt->format(\DATE_ATOM),
            'completed_at' => $t->completedAt?->format(\DATE_ATOM),
        ];
    }
}
