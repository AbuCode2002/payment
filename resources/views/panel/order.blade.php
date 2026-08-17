@extends('panel.layout')

@section('title', $order->reference.' — Payment Reliability Sandbox')

@section('content')

    <p class="muted"><a href="{{ route('panel.index') }}">← ко всем заказам</a></p>

    <div class="grid two">
        <div class="card">
            <h2>Заказ {{ $order->reference }}</h2>
            <dl class="kv">
                <dt>Статус</dt><dd>@include('panel.badge', ['value' => $order->status->value])</dd>
                <dt>Сумма</dt><dd class="mono">{{ $order->money()->format() }} ({{ $order->amount_minor }} мин. ед.)</dd>
                <dt>В базовой</dt><dd class="mono">{{ $order->baseMoney()->format() }}</dd>
                <dt>Курс на момент заказа</dt>
                <dd class="mono">{{ $order->exchange_rate }} <span class="muted">от {{ $order->exchange_rate_date->toDateString() }}</span></dd>
                <dt>Оплачено</dt><dd class="mono">{{ $order->paid_amount_minor }}</dd>
                <dt>Возвращено</dt><dd class="mono">{{ $order->refunded_amount_minor }}</dd>
                <dt>Покупатель</dt><dd>{{ $order->customer_email ?? '—' }}</dd>
                <dt>ID</dt><dd class="mono muted">{{ $order->public_id }}</dd>
            </dl>
        </div>

        <div class="card">
            <h2>Оплатить</h2>
            <p class="hint">
                Жмите дважды — второй раз вернёт тот же платёж, а не спишет повторно.
                Chaos-режим ломает исходящий вызов детерминированно.
            </p>
            <form method="POST" action="{{ route('panel.pay', $order) }}">
                @csrf
                <div class="row">
                    <div>
                        <label for="provider">Провайдер</label>
                        <select id="provider" name="provider">
                            @foreach (\App\Enums\Provider::cases() as $provider)
                                <option value="{{ $provider->value }}"
                                        @selected($provider->value === config('payments.default_provider'))>
                                    {{ $provider->label() }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="chaos">Chaos</label>
                        <select id="chaos" name="chaos">
                            <option value="">— без сбоя —</option>
                            <option value="timeout">timeout — запрос не дошёл</option>
                            <option value="lost_response">lost_response — провайдер списал, ответ потерян</option>
                            <option value="failure">failure — обрыв соединения</option>
                        </select>
                    </div>
                </div>
                <div style="margin-top:14px"><button type="submit">Оплатить</button></div>
            </form>

            <p class="hint" style="margin-top:14px">
                <strong>lost_response</strong> — самый ценный сценарий: деньги ушли, мы об этом не знаем.
                После него нажмите «Проба статуса» у платежа и убедитесь, что второго списания не появилось.
            </p>
        </div>
    </div>

    <div class="card">
        <h2>Платежи</h2>
        <div class="scroll">
            <table>
                <thead>
                <tr>
                    <th>#</th><th>Провайдер</th><th>Статус</th><th>Сумма</th>
                    <th>Ключ идемпотентности</th><th>ID у провайдера</th><th>Действия</th>
                </tr>
                </thead>
                <tbody>
                @forelse ($payments as $payment)
                    <tr>
                        <td>{{ $payment->attempt }}</td>
                        <td>{{ $payment->provider->label() }}</td>
                        <td>
                            @include('panel.badge', ['value' => $payment->status->value])
                            @if ($payment->ambiguous_at)
                                <div class="muted mono" style="font-size:11px;margin-top:4px">
                                    ambiguous с {{ $payment->ambiguous_at->format('H:i:s') }}, проб: {{ $payment->probe_attempts }}
                                </div>
                            @endif
                            @if ($payment->failure_message)
                                <div class="muted" style="font-size:11px;margin-top:4px">{{ $payment->failure_message }}</div>
                            @endif
                        </td>
                        <td class="mono">{{ $payment->money()->format() }}</td>
                        <td class="mono muted" style="font-size:11px">{{ $payment->idempotency_key }}</td>
                        <td class="mono muted" style="font-size:11px">
                            {{ $payment->provider_payment_id ?? '—' }}
                            @if ($payment->provider_capture_id)
                                <div>{{ $payment->provider_capture_id }}</div>
                            @endif
                        </td>
                        <td>
                            @if ($payment->isAmbiguous())
                                <form class="inline" method="POST" action="{{ route('panel.probe', $payment) }}">
                                    @csrf
                                    <button type="submit" class="ghost">Проба статуса</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="muted">Оплаты ещё не было.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @php $target = $payments->firstWhere('status', \App\Enums\PaymentStatus::Succeeded) ?? $payments->last(); @endphp

    @if ($target)
        <div class="grid two">
            <div class="card">
                <h2>Вебхук от провайдера</h2>
                <p class="hint">
                    Payload собирается, подписывается и уходит на наш же эндпоинт по настоящему HTTP —
                    через проверку подписи, дедупликацию и очередь.
                </p>
                <form method="POST" action="{{ route('panel.webhook', $target) }}">
                    @csrf
                    <label for="template">Событие ({{ $target->provider->label() }})</label>
                    <select id="template" name="template">
                        @foreach ($webhookTemplates[$target->provider->value] as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>

                    <label for="offset_seconds">Сдвиг времени события, сек</label>
                    <input id="offset_seconds" name="offset_seconds" type="number" value="0" step="10">
                    <p class="hint" style="margin-top:4px">
                        Отрицательный сдвиг = событие произошло раньше уже применённого.
                        Так воспроизводится out-of-order: сначала «succeeded», потом «processing» со сдвигом −600.
                    </p>

                    <div class="checks">
                        <label><input type="checkbox" name="redeliver" value="1"> повторная доставка (тот же event_id)</label>
                        <label><input type="checkbox" name="break_signature" value="1"> испортить подпись</label>
                    </div>

                    <div style="margin-top:10px"><button type="submit">Отправить вебхук</button></div>
                </form>
            </div>

            <div class="card">
                <h2>Возврат</h2>
                <p class="hint">
                    Пусто = вернуть всё оставшееся. Валюта всегда {{ $target->currency_code }} — валюта исходного платежа.
                    Доступно к возврату: <span class="mono">{{ $target->refundableMoney()->format() }}</span>
                </p>
                <form method="POST" action="{{ route('panel.refund', $target) }}">
                    @csrf
                    <div class="row">
                        <div>
                            <label for="refund_amount">Сумма</label>
                            <input id="refund_amount" name="amount" placeholder="всё оставшееся" inputmode="decimal">
                        </div>
                        <div>
                            <label for="reason">Причина</label>
                            <input id="reason" name="reason" placeholder="requested_by_customer">
                        </div>
                    </div>
                    <label for="idempotency_key">Ключ идемпотентности запроса</label>
                    <input id="idempotency_key" name="idempotency_key" placeholder="например ui-click-42 — повтор с тем же ключом не вернёт дважды">
                    <div style="margin-top:14px"><button type="submit">Вернуть</button></div>
                </form>
            </div>
        </div>
    @endif

    @if ($refunds->isNotEmpty() || $disputes->isNotEmpty())
        <div class="grid two">
            @if ($refunds->isNotEmpty())
                <div class="card">
                    <h2>Возвраты</h2>
                    <div class="scroll">
                        <table>
                            <thead><tr><th>Сумма</th><th>Статус</th><th>ID у провайдера</th></tr></thead>
                            <tbody>
                            @foreach ($refunds as $refund)
                                <tr>
                                    <td class="mono">{{ $refund->money()->format() }}</td>
                                    <td>@include('panel.badge', ['value' => $refund->status->value])</td>
                                    <td class="mono muted" style="font-size:11px">{{ $refund->provider_refund_id ?? '—' }}</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif

            @if ($disputes->isNotEmpty())
                <div class="card">
                    <h2>Диспуты</h2>
                    <div class="scroll">
                        <table>
                            <thead><tr><th>Сумма</th><th>Статус</th><th>Причина</th><th>Ответить до</th></tr></thead>
                            <tbody>
                            @foreach ($disputes as $dispute)
                                <tr>
                                    <td class="mono">{{ $dispute->money()->format() }}</td>
                                    <td>@include('panel.badge', ['value' => $dispute->status->value])</td>
                                    <td class="muted">{{ $dispute->reason ?? '—' }}</td>
                                    <td class="muted">{{ $dispute->evidence_due_at?->format('d.m.Y') ?? '—' }}</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif
        </div>
    @endif

    <div class="card">
        <h2>Вебхук-события</h2>
        <p class="hint">
            <code>duplicate</code> — повторная доставка, ничего не изменила.
            <code>superseded</code> — событие описывает состояние, которое мы уже прошли.
        </p>
        <div class="scroll">
            <table>
                <thead>
                <tr><th>Тип</th><th>event_id</th><th>Статус</th><th>Произошло</th><th>Получено</th></tr>
                </thead>
                <tbody>
                @forelse ($events as $event)
                    <tr>
                        <td class="mono">{{ $event->event_type }}</td>
                        <td class="mono muted" style="font-size:11px">{{ $event->provider_event_id }}</td>
                        <td>@include('panel.badge', ['value' => $event->status->value])</td>
                        <td class="muted">{{ $event->occurred_at?->format('d.m H:i:s') ?? '—' }}</td>
                        <td class="muted">{{ $event->received_at?->format('d.m H:i:s') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="muted">Событий ещё не приходило.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="card">
        <h2>Аудит</h2>
        <p class="hint">Неизменяемая история: строки нельзя ни изменить, ни удалить.</p>
        <ul class="timeline">
            @forelse ($audit as $entry)
                <li>
                    <span class="when">{{ $entry->created_at?->format('d.m H:i:s') }} · {{ $entry->actor }}</span>
                    <div>
                        <strong class="mono">{{ $entry->action }}</strong>
                        @if ($entry->from_status || $entry->to_status)
                            <span class="muted">{{ $entry->from_status ?? '∅' }} → {{ $entry->to_status ?? '∅' }}</span>
                        @endif
                    </div>
                    @if ($entry->context)
                        <details>
                            <summary>context</summary>
                            <pre>{{ json_encode($entry->context, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                        </details>
                    @endif
                </li>
            @empty
                <li class="muted">Пока пусто.</li>
            @endforelse
        </ul>
    </div>

@endsection
