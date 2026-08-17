<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Chaos\ChaosMonkey;
use App\Enums\Provider;
use App\Jobs\ProbePaymentStatus;
use App\Models\Dispute;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAuditLog;
use App\Models\Refund;
use App\Models\WebhookEvent;
use App\Payments\Services\OrderService;
use App\Payments\Services\PaymentService;
use App\Payments\Services\RefundService;
use App\Reporting\RevenueReport;
use App\Sandbox\ProviderSimulator;
use App\Sandbox\WebhookSimulator;
use App\Support\Money;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Operator panel for driving the sandbox by hand.
 *
 * It deliberately calls the same services the API does — no shortcuts, no
 * direct status writes. Every button here goes through the real charge path,
 * the real refund path or a real signed HTTP webhook, so what you see in the
 * audit log is what the system would do in production.
 */
class PanelController extends Controller
{
    public function __construct(private readonly ProviderSimulator $simulator) {}

    public function index(RevenueReport $report): View
    {
        return view('panel.index', [
            'orders' => Order::query()->withCount('payments')->latest('id')->limit(25)->get(),
            'revenue' => $report->build(now()->subDays(30), now()->addDay()),
            'simulator' => $this->simulator,
            'counts' => [
                'orders' => Order::count(),
                'payments' => Payment::count(),
                'events' => WebhookEvent::count(),
                'audit' => PaymentAuditLog::count(),
            ],
        ]);
    }

    public function showOrder(Order $order): View
    {
        return view('panel.order', [
            'order' => $order,
            'payments' => $order->payments()->orderBy('attempt')->get(),
            'refunds' => $order->refunds()->latest('id')->get(),
            'disputes' => $order->disputes()->latest('id')->get(),
            'events' => WebhookEvent::where('order_id', $order->id)->latest('id')->limit(40)->get(),
            'audit' => PaymentAuditLog::where('order_id', $order->id)->latest('id')->limit(80)->get(),
            'simulator' => $this->simulator,
            'webhookTemplates' => WebhookSimulator::templates(),
        ]);
    }

    public function storeOrder(Request $request, OrderService $orders): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'currency' => ['required', Rule::in(config('payments.supported_currencies'))],
            'customer_email' => ['nullable', 'email'],
        ]);

        // The form takes a human amount; it becomes minor units here and stays
        // an integer everywhere after this line.
        $order = $orders->create(
            amount: Money::fromDecimal((string) $data['amount'], (string) $data['currency']),
            customerEmail: $data['customer_email'] ?? null,
        );

        return redirect()
            ->route('panel.orders.show', $order)
            ->with('status', "Заказ {$order->reference} создан: {$order->money()->format()} → {$order->baseMoney()->format()} по курсу {$order->exchange_rate}");
    }

    public function pay(Request $request, Order $order, PaymentService $payments, ChaosMonkey $chaos): RedirectResponse
    {
        $data = $request->validate([
            'provider' => ['required', Rule::in(array_column(Provider::cases(), 'value'))],
            'chaos' => ['nullable', Rule::in(ChaosMonkey::modes())],
        ]);

        if (! empty($data['chaos'])) {
            $chaos->force((string) $data['chaos']);
        }

        $payment = $payments->pay(
            order: $order,
            provider: Provider::from((string) $data['provider']),
            options: ['description' => "Panel charge for {$order->reference}"],
        );

        return redirect()
            ->route('panel.orders.show', $order)
            ->with('status', "Попытка #{$payment->attempt} → статус [{$payment->status->value}]".
                ($payment->failure_message ? ": {$payment->failure_message}" : ''));
    }

    public function refund(Request $request, Payment $payment, RefundService $refunds): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['nullable', 'numeric', 'min:0.01'],
            'reason' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
        ]);

        try {
            $refund = $refunds->refund(
                payment: $payment,
                // Always in the payment's own currency; the service rejects
                // anything else outright.
                amount: isset($data['amount'])
                    ? Money::fromDecimal((string) $data['amount'], $payment->currency_code)
                    : null,
                reason: $data['reason'] ?? null,
                // Blank field means "no caller-supplied key", not an empty one.
                requestKey: ($data['idempotency_key'] ?? null) ?: null,
            );
        } catch (DomainException $e) {
            return redirect()
                ->route('panel.orders.show', $payment->order)
                ->with('error', $e->getMessage());
        }

        return redirect()
            ->route('panel.orders.show', $payment->order)
            ->with('status', "Возврат {$refund->money()->format()} → [{$refund->status->value}]");
    }

    public function webhook(Request $request, Payment $payment, WebhookSimulator $webhooks): RedirectResponse
    {
        $data = $request->validate([
            'template' => ['required', 'string'],
            'redeliver' => ['nullable', 'boolean'],
            'break_signature' => ['nullable', 'boolean'],
            'offset_seconds' => ['nullable', 'integer', 'between:-86400,86400'],
        ]);

        $result = $webhooks->deliver(
            payment: $payment,
            template: (string) $data['template'],
            redeliver: (bool) ($data['redeliver'] ?? false),
            breakSignature: (bool) ($data['break_signature'] ?? false),
            occurredOffsetSeconds: (int) ($data['offset_seconds'] ?? 0),
        );

        $key = $result['status'] === 200 ? 'status' : 'error';

        return redirect()
            ->route('panel.orders.show', $payment->order)
            ->with($key, "Вебхук {$data['template']} → HTTP {$result['status']} {$result['body']}");
    }

    /** Runs the ambiguity probe immediately instead of waiting for the queue. */
    public function probe(Payment $payment): RedirectResponse
    {
        ProbePaymentStatus::dispatchSync($payment->id, 1);

        $payment->refresh();

        return redirect()
            ->route('panel.orders.show', $payment->order)
            ->with('status', "Проба статуса → [{$payment->status->value}]".
                ($payment->provider_payment_id ? " ({$payment->provider_payment_id})" : ''));
    }

    public function scenario(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'scenario' => ['required', Rule::in(array_keys(ProviderSimulator::scenarios()))],
        ]);

        $this->simulator->setScenario((string) $data['scenario']);

        return back()->with('status', 'Сценарий провайдера: '.ProviderSimulator::scenarios()[$data['scenario']]);
    }

    public function reconcile(): RedirectResponse
    {
        $exitCode = Artisan::call('payments:reconcile', ['--days' => 7]);

        return back()->with($exitCode === 0 ? 'status' : 'error', trim(Artisan::output()));
    }

    public function reset(): RedirectResponse
    {
        abort_unless($this->simulator->isEnabled(), 403, 'Reset is only available while the simulator is on.');

        // Children first: the audit log holds foreign keys into all of them.
        DB::transaction(function (): void {
            // Dropping to the query builder on purpose — the model forbids
            // deletes, and that guard should only ever be stepped around here,
            // wiping a sandbox, never from application code.
            PaymentAuditLog::query()->getQuery()->delete();
            WebhookEvent::query()->update(['duplicate_of_id' => null]);
            WebhookEvent::query()->delete();
            Dispute::query()->delete();
            Refund::query()->delete();
            Payment::query()->delete();
            Order::query()->delete();
        });

        return redirect()->route('panel.index')->with('status', 'Данные песочницы очищены.');
    }
}
