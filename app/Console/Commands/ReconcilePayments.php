<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\PaymentStatus;
use App\Enums\Provider;
use App\Models\Payment;
use App\Payments\Contracts\ProvidesTransactionFeed;
use App\Payments\Exceptions\ProviderException;
use App\Payments\Providers\ProviderRegistry;
use App\Payments\Services\PaymentAuditLogger;
use App\Support\Money;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;

/**
 * Three-way check between what we think happened, what the provider recorded,
 * and what we are still unsure about.
 *
 * This is the safety net under everything else: idempotency keys, webhooks and
 * status probes all reduce the chance of divergence, but only a periodic
 * comparison against the provider's own ledger can prove it did not happen.
 */
class ReconcilePayments extends Command
{
    protected $signature = 'payments:reconcile
        {--days=1 : Window size in days, counting back from now}
        {--from= : Explicit start (any parseable date)}
        {--to= : Explicit end (any parseable date)}
        {--provider= : Limit to one provider (stripe|paypal)}
        {--json : Emit machine-readable output instead of tables}';

    protected $description = 'Compare local payment records against the providers\' transaction feeds and report discrepancies.';

    public function handle(ProviderRegistry $registry, PaymentAuditLogger $audit): int
    {
        [$from, $to] = $this->window();

        $this->info(sprintf('Reconciling %s → %s', $from->toDateTimeString(), $to->toDateTimeString()));

        $only = $this->option('provider');
        $discrepancies = [];

        foreach ($registry->all() as $name => $provider) {
            if ($only !== null && $only !== $name) {
                continue;
            }

            if (! $provider instanceof ProvidesTransactionFeed) {
                $this->warn("[{$name}] does not expose a transaction feed; skipping.");

                continue;
            }

            try {
                $discrepancies = array_merge(
                    $discrepancies,
                    $this->reconcileProvider(Provider::from($name), $provider, $from, $to),
                );
            } catch (ProviderException $e) {
                $this->error("[{$name}] feed unavailable: {$e->getMessage()}");
                // A provider we could not read is itself a finding — reporting
                // "all clear" here would be the worst possible outcome.
                $discrepancies[] = [
                    'provider' => $name,
                    'kind' => 'feed_unavailable',
                    'reference' => '-',
                    'detail' => $e->getMessage(),
                ];
            }
        }

        $discrepancies = array_merge($discrepancies, $this->unresolvedLocalPayments($from, $to, $only));

        foreach ($discrepancies as $row) {
            $audit->record(
                action: 'reconciliation.discrepancy',
                actor: 'command:payments:reconcile',
                context: $row,
            );
        }

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'from' => $from->toIso8601String(),
                'to' => $to->toIso8601String(),
                'discrepancies' => $discrepancies,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } elseif ($discrepancies === []) {
            $this->info('No discrepancies. Local records and provider ledgers agree.');
        } else {
            $this->newLine();
            $this->error(count($discrepancies).' discrepancies found:');
            $this->table(['Provider', 'Kind', 'Reference', 'Detail'], array_map(
                fn (array $row) => [$row['provider'], $row['kind'], $row['reference'], $row['detail']],
                $discrepancies,
            ));
        }

        // Non-zero exit so cron/CI can alert on it.
        return $discrepancies === [] ? self::SUCCESS : self::FAILURE;
    }

    /** @return list<array{provider: string, kind: string, reference: string, detail: string}> */
    private function reconcileProvider(
        Provider $provider,
        ProvidesTransactionFeed $feed,
        CarbonInterface $from,
        CarbonInterface $to,
    ): array {
        $remote = [];

        foreach ($feed->transactionsBetween($from, $to) as $transaction) {
            if (! $this->isChargeLike($transaction->type)) {
                continue;
            }

            $key = $transaction->providerPaymentId ?? $transaction->transactionId;
            $remote[$key] = $transaction;
        }

        $local = Payment::query()
            ->where('provider', $provider->value)
            ->whereBetween('created_at', [$from, $to])
            ->get()
            ->keyBy(fn (Payment $p) => $p->provider_capture_id ?? $p->provider_payment_id ?? 'unmatched:'.$p->public_id);

        $rows = [];

        // Present at the provider, absent here: money moved and we do not know
        // about it. The worst kind — a customer paid for something nobody will
        // ship.
        foreach ($remote as $key => $transaction) {
            if ($local->has($key)) {
                continue;
            }

            $rows[] = [
                'provider' => $provider->value,
                'kind' => 'missing_locally',
                'reference' => (string) $key,
                'detail' => sprintf(
                    '%s at the provider (%s, %s) has no local payment record',
                    $transaction->amount->format(),
                    $transaction->type,
                    $transaction->occurredAt->toDateTimeString(),
                ),
            ];
        }

        foreach ($local as $key => $payment) {
            /** @var Payment $payment */
            $transaction = $remote[$key] ?? null;

            if ($transaction === null) {
                // Only a problem if we believe we took the money.
                if ($payment->status === PaymentStatus::Succeeded) {
                    $rows[] = [
                        'provider' => $provider->value,
                        'kind' => 'missing_at_provider',
                        'reference' => (string) $key,
                        'detail' => sprintf(
                            'local payment %s is marked succeeded (%s) but the provider ledger has no matching transaction',
                            $payment->public_id,
                            $payment->money()->format(),
                        ),
                    ];
                }

                continue;
            }

            if ($payment->status !== PaymentStatus::Succeeded) {
                $rows[] = [
                    'provider' => $provider->value,
                    'kind' => 'status_mismatch',
                    'reference' => (string) $key,
                    'detail' => sprintf(
                        'provider settled %s but we recorded status [%s]',
                        $transaction->amount->format(),
                        $payment->status->value,
                    ),
                ];
            }

            $localAmount = $payment->money();
            $remoteAmount = $transaction->amount;

            if ($remoteAmount->currency !== $localAmount->currency
                || abs($remoteAmount->amount) !== $localAmount->amount) {
                $rows[] = [
                    'provider' => $provider->value,
                    'kind' => 'amount_mismatch',
                    'reference' => (string) $key,
                    'detail' => sprintf('local %s vs provider %s', $localAmount->format(), $remoteAmount->format()),
                ];
            }
        }

        return $rows;
    }

    /**
     * Payments we ourselves flagged as unresolved. They are not a mismatch with
     * the provider — they are an admission that we do not know, and they must
     * keep showing up in this report until a human deals with them.
     *
     * @return list<array{provider: string, kind: string, reference: string, detail: string}>
     */
    private function unresolvedLocalPayments(CarbonInterface $from, CarbonInterface $to, ?string $only): array
    {
        return Payment::query()
            ->whereNotNull('ambiguous_at')
            ->whereBetween('created_at', [$from, $to])
            ->when($only !== null, fn ($q) => $q->where('provider', $only))
            ->get()
            ->map(fn (Payment $payment) => [
                'provider' => $payment->provider->value,
                'kind' => 'unresolved_outcome',
                'reference' => $payment->idempotency_key,
                'detail' => sprintf(
                    'payment %s (%s) has been ambiguous since %s after %d probes',
                    $payment->public_id,
                    $payment->money()->format(),
                    $payment->ambiguous_at?->toDateTimeString() ?? '?',
                    $payment->probe_attempts,
                ),
            ])
            ->all();
    }

    private function isChargeLike(string $type): bool
    {
        return in_array($type, [
            // Stripe balance transaction types
            'charge', 'payment',
            // PayPal transaction event codes for a completed payment
            'T0006', 'T0000', 'T0001',
        ], true);
    }

    /** @return array{0: CarbonInterface, 1: CarbonInterface} */
    private function window(): array
    {
        $to = $this->option('to') !== null ? Carbon::parse((string) $this->option('to')) : Carbon::now();
        $from = $this->option('from') !== null
            ? Carbon::parse((string) $this->option('from'))
            : $to->copy()->subDays(max(1, (int) $this->option('days')));

        return [$from, $to];
    }
}
