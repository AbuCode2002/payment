<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Payment Reliability Sandbox')</title>
    <style>
        /* Self-contained on purpose: no CDN, no build step, works offline. */
        :root {
            --bg: #0f1216;
            --panel: #171b21;
            --panel-2: #1d222a;
            --line: #2a313b;
            --text: #e6e9ee;
            --muted: #98a2b3;
            --accent: #5b9dff;
            --ok: #3fb950;
            --warn: #d29922;
            --bad: #f85149;
            --info: #a371f7;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0; background: var(--bg); color: var(--text);
            font: 14px/1.55 ui-sans-serif, -apple-system, "Segoe UI", Roboto, Arial, sans-serif;
        }
        a { color: var(--accent); text-decoration: none; }
        a:hover { text-decoration: underline; }
        code, .mono { font-family: ui-monospace, "SF Mono", Menlo, Consolas, monospace; font-size: 12px; }
        header {
            border-bottom: 1px solid var(--line); background: var(--panel);
            padding: 14px 20px; display: flex; gap: 18px; align-items: baseline; flex-wrap: wrap;
        }
        header h1 { font-size: 15px; margin: 0; font-weight: 600; letter-spacing: .2px; }
        header .sub { color: var(--muted); font-size: 12px; }
        header nav { margin-left: auto; display: flex; gap: 14px; font-size: 13px; }
        main { max-width: 1180px; margin: 0 auto; padding: 20px; }
        .grid { display: grid; gap: 16px; }
        .grid.two { grid-template-columns: repeat(auto-fit, minmax(340px, 1fr)); }
        .card {
            background: var(--panel); border: 1px solid var(--line);
            border-radius: 10px; padding: 16px; margin-bottom: 16px;
        }
        .card h2 { margin: 0 0 4px; font-size: 13px; text-transform: uppercase; letter-spacing: .6px; color: var(--muted); }
        .card .hint { color: var(--muted); font-size: 12px; margin: 0 0 12px; }
        label { display: block; font-size: 12px; color: var(--muted); margin: 10px 0 4px; }
        input, select, textarea {
            width: 100%; padding: 8px 10px; background: var(--panel-2); color: var(--text);
            border: 1px solid var(--line); border-radius: 6px; font: inherit;
        }
        input:focus, select:focus { outline: 2px solid var(--accent); outline-offset: -1px; }
        button {
            padding: 8px 14px; border-radius: 6px; border: 1px solid var(--line);
            background: var(--accent); color: #08111f; font: inherit; font-weight: 600; cursor: pointer;
        }
        button.ghost { background: var(--panel-2); color: var(--text); font-weight: 500; }
        button.danger { background: var(--bad); color: #1a0505; }
        .row { display: flex; gap: 10px; flex-wrap: wrap; align-items: flex-end; }
        .row > * { flex: 1 1 140px; }
        .row > .narrow { flex: 0 0 auto; }
        .checks { display: flex; gap: 16px; flex-wrap: wrap; margin: 12px 0 4px; }
        .checks label { display: flex; align-items: center; gap: 6px; margin: 0; color: var(--text); font-size: 13px; }
        .checks input { width: auto; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; }
        th, td { text-align: left; padding: 8px 10px; border-bottom: 1px solid var(--line); vertical-align: top; }
        th { color: var(--muted); font-weight: 500; font-size: 11px; text-transform: uppercase; letter-spacing: .5px; }
        tbody tr:last-child td { border-bottom: 0; }
        .scroll { overflow-x: auto; }
        .badge {
            display: inline-block; padding: 2px 8px; border-radius: 999px;
            font-size: 11px; font-weight: 600; border: 1px solid transparent; white-space: nowrap;
        }
        .b-ok   { color: var(--ok);   background: #3fb95018; border-color: #3fb95040; }
        .b-warn { color: var(--warn); background: #d2992218; border-color: #d2992240; }
        .b-bad  { color: var(--bad);  background: #f8514918; border-color: #f8514940; }
        .b-info { color: var(--info); background: #a371f718; border-color: #a371f740; }
        .b-mute { color: var(--muted); background: #98a2b318; border-color: #98a2b340; }
        .flash { border-radius: 8px; padding: 12px 14px; margin-bottom: 16px; white-space: pre-wrap; }
        .flash.ok  { background: #3fb95015; border: 1px solid #3fb95050; }
        .flash.err { background: #f8514915; border: 1px solid #f8514950; }
        .muted { color: var(--muted); }
        .kv { display: grid; grid-template-columns: max-content 1fr; gap: 4px 16px; font-size: 13px; }
        .kv dt { color: var(--muted); }
        .kv dd { margin: 0; }
        .stat { display: flex; gap: 22px; flex-wrap: wrap; }
        .stat div span { display: block; }
        .stat .n { font-size: 20px; font-weight: 600; }
        .stat .l { font-size: 11px; color: var(--muted); text-transform: uppercase; letter-spacing: .5px; }
        .timeline { list-style: none; margin: 0; padding: 0; font-size: 13px; }
        .timeline li { padding: 8px 0 8px 14px; border-left: 2px solid var(--line); position: relative; }
        .timeline li::before {
            content: ''; position: absolute; left: -5px; top: 14px;
            width: 8px; height: 8px; border-radius: 50%; background: var(--line);
        }
        .timeline .when { color: var(--muted); font-size: 11px; }
        details summary { cursor: pointer; color: var(--muted); font-size: 12px; }
        pre { margin: 8px 0 0; padding: 10px; background: var(--panel-2); border-radius: 6px; overflow-x: auto; font-size: 11px; }
        form.inline { display: inline; }
    </style>
</head>
<body>
<header>
    <h1><a href="{{ route('panel.index') }}" style="color:inherit">Payment Reliability Sandbox</a></h1>
    <span class="sub">операторская панель</span>
    <nav>
        <a href="{{ route('panel.index') }}">Заказы</a>
        <a href="/horizon" target="_blank" rel="noopener">Horizon</a>
        <a href="/up" target="_blank" rel="noopener">Health</a>
        @if (session(config('panel.session_key')) === true)
            <form method="POST" action="{{ route('panel.logout') }}" style="display:inline">
                @csrf
                <button type="submit" class="ghost" style="padding:2px 10px;font-size:13px">Выйти</button>
            </form>
        @endif
    </nav>
</header>

<main>
    @if (session('status'))
        <div class="flash ok">{{ session('status') }}</div>
    @endif
    @if (session('error'))
        <div class="flash err">{{ session('error') }}</div>
    @endif
    @if ($errors->any())
        <div class="flash err">{{ implode("\n", $errors->all()) }}</div>
    @endif

    @if (isset($simulator) && ! $simulator->isEnabled())
        <div class="flash err">Симулятор провайдеров выключен (PAYMENTS_SIMULATOR=false). Оплата пойдёт в реальные Stripe/PayPal — нужны боевые ключи в .env.</div>
    @endif

    @yield('content')
</main>
</body>
</html>
