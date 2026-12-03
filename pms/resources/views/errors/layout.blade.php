@php
    $brand = config('app.name');
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <title>@yield('title') · {{ $brand }}</title>
    <style>
        :root { --brand: #3d5a48; --accent: #b2593e; --ink: #161816; --muted: #646b64; --bg: #f4f3ee; --panel: #fff; --line: #e4e2da }
        @media (prefers-color-scheme: dark) { :root { --ink: #ebede7; --muted: #9aa298; --bg: #111312; --panel: #191c1a; --line: #2a2f2b } }
        * { box-sizing: border-box }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px; background: var(--bg); color: var(--ink);
               font: 16px/1.5 Figtree, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif }
        main { width: min(440px, 100%); background: var(--panel); border: 1px solid var(--line); border-radius: 16px; padding: 32px 28px; text-align: center }
        .mark { width: 44px; height: 44px; display: block; margin: 0 auto 18px }
        .code { font-size: 13px; font-weight: 700; letter-spacing: .08em; color: var(--accent) }
        h1 { font-size: 24px; margin: 6px 0 8px; line-height: 1.25 }
        p { color: var(--muted); margin: 0 0 22px }
        .actions { display: flex; gap: 10px; justify-content: center; flex-wrap: wrap }
        a, button { font: inherit; font-weight: 600; text-decoration: none; border-radius: 10px; padding: 10px 18px; cursor: pointer; border: 1px solid var(--line); background: transparent; color: var(--ink) }
        .primary { background: var(--brand); border-color: var(--brand); color: #fff }
        footer { margin-top: 26px; font-size: 13px; color: var(--muted) }
    </style>
</head>
<body>
<main>
    <svg class="mark" viewBox="0 0 32 32" aria-hidden="true"><rect width="32" height="32" rx="8" fill="#161816"/><path d="M11 8.5v15" stroke="#fff" stroke-width="3.6" stroke-linecap="round"/><path d="M11.5 17 21.5 8.5" stroke="#c8694a" stroke-width="3.6" stroke-linecap="round"/><path d="M15 15.5 21.5 23.5" stroke="#93b39d" stroke-width="3.6" stroke-linecap="round"/></svg>
    <div class="code">{{ __('Error :code', ['code' => ($code ?? '') ?: (isset($exception) ? $exception->getStatusCode() : 500)]) }}</div>
    <h1>@yield('title')</h1>
    <p>@yield('message')</p>
    <div class="actions">
        @yield('actions')
        <a class="primary" href="/">{{ __('Ir al inicio') }}</a>
    </div>
    <footer>{{ $brand }}</footer>
</main>
</body>
</html>
