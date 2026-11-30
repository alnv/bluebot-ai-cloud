<?php

declare(strict_types=1);

namespace App\Domain\Wallet;

/**
 * Balance-changing ledger entry types. Reservations live in their own table (see ARCHITEKTUR.md §3).
 */
enum LedgerType: string
{
    case Topup = 'topup';
    case Usage = 'usage';
    case Refund = 'refund';
    case Chargeback = 'chargeback';
    case ChargebackReverse = 'chargeback_reverse';
    case Adjustment = 'adjustment';
    case Expiry = 'expiry';
}
