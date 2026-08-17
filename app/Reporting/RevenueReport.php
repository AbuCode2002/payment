<?php

declare(strict_types=1);

namespace App\Reporting;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Support\Money;
use Carbon\CarbonInterface;

/**
 * Revenue aggregated into one base currency.
 *
 * Each order is converted with the rate stored *on that order*, captured when
 * it was placed — never with today's rate. Two consequences worth stating out
 * loud, because they are the whole reason the snapshot exists:
 *
 *  - running this report twice a year apart gives identical numbers;
 *  - the sum of converted rows is not the conversion of the summed rows, and
 *    the former is the correct one.
 */
class RevenueReport
{
    /** @return array<string, mixed> */
    public function build(CarbonInterface $from, CarbonInterface $to, ?string $baseCurrency = null): array
    {
        $base = strtoupper($baseCurrency ?? (string) config('payments.base_currency'));

        $grossBase = Money::zero($base);
        $refundedBase = Money::zero($base);
        $byCurrency = [];
        $orderCount = 0;

        Order::query()
            ->whereBetween('created_at', [$from, $to])
            ->whereIn('status', [
                OrderStatus::Paid->value,
                OrderStatus::PartiallyRefunded->value,
                OrderStatus::Refunded->value,
                OrderStatus::Disputed->value,
                OrderStatus::ChargebackLost->value,
            ])
            ->orderBy('id')
            ->chunkById(500, function ($orders) use (&$grossBase, &$refundedBase, &$byCurrency, &$orderCount, $base): void {
                foreach ($orders as $order) {
                    /** @var Order $order */
                    $gross = Money::of($order->paid_amount_minor, $order->currency_code);
                    $refunded = Money::of($order->refunded_amount_minor, $order->currency_code);

                    $rate = $base === $order->base_currency_code
                        ? (string) $order->exchange_rate
                        : null;

                    // The stored rate converts into the order's own base
                    // currency. Asking for a different base is a different
                    // question, and we refuse to fake an answer for it.
                    if ($rate === null) {
                        continue;
                    }

                    $grossConverted = $gross->convertTo($base, $rate);
                    $refundedConverted = $refunded->convertTo($base, $rate);

                    $grossBase = $grossBase->plus($grossConverted);
                    $refundedBase = $refundedBase->plus($refundedConverted);
                    $orderCount++;

                    $code = $order->currency_code;
                    $byCurrency[$code] ??= [
                        'orders' => 0,
                        'gross' => Money::zero($code),
                        'refunded' => Money::zero($code),
                        'gross_base' => Money::zero($base),
                        'refunded_base' => Money::zero($base),
                    ];

                    $byCurrency[$code]['orders']++;
                    $byCurrency[$code]['gross'] = $byCurrency[$code]['gross']->plus($gross);
                    $byCurrency[$code]['refunded'] = $byCurrency[$code]['refunded']->plus($refunded);
                    $byCurrency[$code]['gross_base'] = $byCurrency[$code]['gross_base']->plus($grossConverted);
                    $byCurrency[$code]['refunded_base'] = $byCurrency[$code]['refunded_base']->plus($refundedConverted);
                }
            });

        return [
            'base_currency' => $base,
            'period' => ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String()],
            'orders' => $orderCount,
            'totals' => [
                'gross' => $grossBase->jsonSerialize(),
                'refunded' => $refundedBase->jsonSerialize(),
                'net' => $grossBase->minus($refundedBase)->jsonSerialize(),
            ],
            'by_currency' => array_map(fn (array $row) => [
                'orders' => $row['orders'],
                'gross' => $row['gross']->jsonSerialize(),
                'refunded' => $row['refunded']->jsonSerialize(),
                'gross_in_base' => $row['gross_base']->jsonSerialize(),
                'refunded_in_base' => $row['refunded_base']->jsonSerialize(),
                'net_in_base' => $row['gross_base']->minus($row['refunded_base'])->jsonSerialize(),
            ], $byCurrency),
            'note' => 'Each order is converted at the rate captured when it was placed, not at the current rate.',
        ];
    }
}
