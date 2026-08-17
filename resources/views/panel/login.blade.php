@extends('panel.layout')

@section('title', 'Вход — Payment Reliability Sandbox')

@section('content')

    <div class="card" style="max-width:460px;margin:40px auto">
        <h2>Вход в панель</h2>
        <p class="hint">
            Панель создаёт заказы, двигает деньги и умеет очищать песочницу,
            поэтому она закрыта паролем из <code>PANEL_PASSWORD</code>.
        </p>

        <form method="POST" action="{{ route('panel.login.store') }}">
            @csrf
            <label for="password">Пароль</label>
            <input id="password" name="password" type="password" autofocus autocomplete="current-password">
            <div style="margin-top:16px"><button type="submit">Войти</button></div>
        </form>

        @if (app()->environment('local'))
            <p class="hint" style="margin-top:18px">
                В Codespaces пароль сгенерирован при старте — он напечатан в логе создания
                и лежит в <code>.env</code>.
            </p>
        @endif
    </div>

@endsection
