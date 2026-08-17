@extends('panel.layout')

@section('title', 'Заказы — Payment Reliability Sandbox')

@section('content')

    <div class="card">
        <h2>Сценарий провайдера</h2>
        <p class="hint">
            Как симулированный Stripe/PayPal ответит на следующее <em>новое</em> списание.
            Повтор с тем же ключом идемпотентности всегда вернёт первоначальный ответ — сценарий на это не влияет,
            в этом и смысл.
        </p>
        <form method="POST" action="{{ route('panel.scenario') }}">
            @csrf
            <div class="row">
                <div>
                    <select name="scenario">
                        @foreach (\App\Sandbox\ProviderSimulator::scenarios() as $key => $label)
                            <option value="{{ $key }}" @selected($simulator->scenario() === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="narrow"><button type="submit">Применить</button></div>
            </div>
        </form>
    </div>

    <div class="grid two">
        <div class="card">
            <h2>Новый заказ</h2>
            <p class="hint">Сумма вводится по-человечески, дальше живёт целым числом минорных единиц.</p>
            <form method="POST" action="{{ route('panel.orders.store') }}">
                @csrf
                <div class="row">
                    <div>
                        <label for="amount">Сумма</label>
                        <input id="amount" name="amount" value="100.00" inputmode="decimal">
                    </div>
                    <div>
                        <label for="currency">Валюта</label>
                        <select id="currency" name="currency">
                            @foreach (config('payments.supported_currencies') as $code)
                                <option value="{{ $code }}">{{ $code }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <label for="customer_email">E-mail покупателя</label>
                <input id="customer_email" name="customer_email" type="email" placeholder="buyer@example.com">
                <div style="margin-top:14px"><button type="submit">Создать заказ</button></div>
            </form>
        </div>

        <div class="card">
            <h2>Выручка за 30 дней</h2>
            <p class="hint">Каждый заказ пересчитан по курсу на момент его создания, а не по сегодняшнему.</p>
            <div class="stat">
                <div>
                    <span class="n">{{ $revenue['totals']['gross']['amount'] }} {{ $revenue['base_currency'] }}</span>
                    <span class="l">Gross</span>
                </div>
                <div>
                    <span class="n">{{ $revenue['totals']['refunded']['amount'] }}</span>
                    <span class="l">Возвраты</span>
                </div>
                <div>
                    <span class="n">{{ $revenue['totals']['net']['amount'] }}</span>
                    <span class="l">Net</span>
                </div>
                <div>
                    <span class="n">{{ $revenue['orders'] }}</span>
                    <span class="l">Заказов учтено</span>
                </div>
            </div>

            @if ($revenue['by_currency'])
                <div class="scroll" style="margin-top:14px">
                    <table>
                        <thead><tr><th>Валюта</th><th>Заказов</th><th>Gross</th><th>В базовой</th></tr></thead>
                        <tbody>
                        @foreach ($revenue['by_currency'] as $code => $row)
                            <tr>
                                <td class="mono">{{ $code }}</td>
                                <td>{{ $row['orders'] }}</td>
                                <td class="mono">{{ $row['gross']['amount'] }}</td>
                                <td class="mono">{{ $row['gross_in_base']['amount'] }} {{ $revenue['base_currency'] }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>

    <div class="card">
        <h2>Заказы</h2>
        <p class="hint">
            {{ $counts['orders'] }} заказов · {{ $counts['payments'] }} платежей ·
            {{ $counts['events'] }} вебхук-событий · {{ $counts['audit'] }} записей аудита
        </p>

        <div class="scroll">
            <table>
                <thead>
                <tr>
                    <th>Заказ</th><th>Сумма</th><th>В базовой</th><th>Курс</th>
                    <th>Попыток</th><th>Статус</th><th>Создан</th>
                </tr>
                </thead>
                <tbody>
                @forelse ($orders as $order)
                    <tr>
                        <td><a href="{{ route('panel.orders.show', $order) }}" class="mono">{{ $order->reference }}</a></td>
                        <td class="mono">{{ $order->money()->format() }}</td>
                        <td class="mono">{{ $order->baseMoney()->format() }}</td>
                        <td class="mono muted">{{ rtrim(rtrim($order->exchange_rate, '0'), '.') }}</td>
                        <td>{{ $order->payments_count }}</td>
                        <td>@include('panel.badge', ['value' => $order->status->value])</td>
                        <td class="muted">{{ $order->created_at?->format('d.m H:i') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="muted">Пока пусто — создайте заказ выше.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="card">
        <h2>Обслуживание</h2>
        <p class="hint">
            Сверка сравнивает наши записи с выгрузкой провайдера и возвращает ненулевой код,
            если нашла расхождения — включая «не смогли прочитать выгрузку».
        </p>
        <div class="row">
            <form class="narrow" method="POST" action="{{ route('panel.reconcile') }}">
                @csrf
                <button type="submit" class="ghost">payments:reconcile --days=7</button>
            </form>
            @if ($simulator->isEnabled())
                <form class="narrow" method="POST" action="{{ route('panel.reset') }}"
                      onsubmit="return confirm('Удалить все заказы, платежи, события и аудит?')">
                    @csrf
                    <button type="submit" class="danger">Очистить песочницу</button>
                </form>
            @endif
        </div>
    </div>

@endsection
