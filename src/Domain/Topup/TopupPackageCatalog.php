<?php

declare(strict_types=1);

namespace App\Domain\Topup;

use App\Domain\Money\MicroCredits;
use App\Domain\Wallet\WalletType;

final class TopupPackageCatalog
{
    /** @var array<string, TopupPackage> */
    private array $packages = [];

    /**
     * @param array<string, array{wallet: string, amount_eur: string|int, price_id: string}> $packages
     */
    public function __construct(array $packages)
    {
        foreach ($packages as $id => $cfg) {
            $amount = (string) $cfg['amount_eur'];
            $this->packages[$id] = new TopupPackage($id, WalletType::from($cfg['wallet']), $amount, MicroCredits::fromDecimal($amount), (string) $cfg['price_id']);
        }
    }

    public function get(string $id): ?TopupPackage
    {
        return $this->packages[$id] ?? null;
    }

    public function findByPriceId(string $priceId): ?TopupPackage
    {
        foreach ($this->packages as $package) {
            if ('' !== $package->priceId && hash_equals($package->priceId, $priceId)) {
                return $package;
            }
        }

        return null;
    }

    /** @return array<string, TopupPackage> */
    public function all(): array
    {
        return $this->packages;
    }
}
