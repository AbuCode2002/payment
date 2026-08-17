<?php

declare(strict_types=1);

namespace App\Payments\Contracts;

use App\Payments\DTO\ProviderTransaction;
use Carbon\CarbonInterface;

/**
 * Kept separate from PaymentProviderInterface: taking money and exporting a
 * ledger are different jobs, and only `payments:reconcile` needs the latter.
 */
interface ProvidesTransactionFeed
{
    /**
     * @return iterable<ProviderTransaction> every settled money movement the
     *                                       provider recorded in the window
     */
    public function transactionsBetween(CarbonInterface $from, CarbonInterface $to): iterable;
}
