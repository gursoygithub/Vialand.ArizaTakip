{{--
    Shared shell of the error and maintenance pages, in the look of the login
    page. Standalone on purpose (no Vite, no panel, no icon package): it must
    render even when the app itself is failing.
--}}
@php
    $maintenance = $code === 503;
    $paths = [
        401 => 'M16.5 10.5V7a4.5 4.5 0 1 0-9 0v3.500M6 10.500h12v10H6z',
        403 => 'M16.5 10.5V7a4.5 4.5 0 1 0-9 0v3.500M6 10.500h12v10H6z',
        404 => 'M10.5 4a6.5 6.5 0 1 0 0 13 6.5 6.5 0 0 0 0-13zM15.3 15.3 20.5 20.5',
        419 => 'M12 3.500a8.5 8.5 0 1 0 0 17 8.5 8.5 0 0 0 0-17zM12 7.500V12l3 2',
        429 => 'M12 3.500a8.5 8.5 0 1 0 0 17 8.5 8.5 0 0 0 0-17zM12 7.500V12l3 2',
        503 => 'M14.7 6.300a4 4 0 0 1 5.2-1l-2.9 2.9 1.8 1.8 2.9-2.900a4 4 0 0 1-5.3 5.200l-8.2 8.200a1.9 1.9 0 0 1-2.7-2.700l8.2-8.200a4 4 0 0 1 1-3.300z',
    ];
    $path = $paths[$code] ?? 'M12 8v5M12 16.5v.01M10.300 4 2.800 17.300A2 2 0 0 0 4.500 20.300h15a2 2 0 0 0 1.700-3L13.700 4a2 2 0 0 0-3.400 0z';
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $title }} · {{ config('app.name') }}</title>
    <link rel="icon" type="image/svg+xml" href="/img/talep-mark.svg">
    <style>
        :root { --card: #ffffff; --text: #0f172a; --muted: #475569; --line: #dbe2ea; --soft: #eff6ff; --accent: #1d4ed8; }
        @media (prefers-color-scheme: dark) {
            :root { --card: #111827; --text: #f1f5f9; --muted: #a7b3c5; --line: rgba(148,163,184,.28); --soft: rgba(59,130,246,.16); --accent: #60a5fa; }
        }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 26px; padding: 24px 16px; color: var(--text); font-family: Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
            background: radial-gradient(circle at 78% 108%, rgba(255,255,255,.09) 0 230px, transparent 231px), radial-gradient(circle at 78% 108%, rgba(255,255,255,.06) 0 360px, transparent 361px), linear-gradient(160deg, #1d4ed8, #1e3a8a); }
        /* Half of the company logo is transparent with dark lettering. */
        .lockup { display: inline-flex; align-items: center; gap: 16px; padding: 12px 18px 12px 12px; border-radius: 16px; background: #fff; box-shadow: 0 10px 30px rgba(15,23,42,.28); }
        .lockup img { display: block; width: auto; }
        .lockup i { align-self: stretch; width: 1px; background: #dbe2ea; }
        .card { width: 100%; max-width: 500px; background: var(--card); border-radius: 22px; padding: 36px 32px; text-align: center; box-shadow: 0 24px 60px -20px rgba(2,6,23,.55); }
        .icon { display: inline-flex; align-items: center; justify-content: center; width: 76px; height: 76px; border-radius: 22px; background: var(--soft); color: var(--accent); }
        .icon svg { width: 38px; height: 38px; }
        h1 { font-size: 1.5rem; letter-spacing: -.01em; margin: 20px 0 10px; }
        p { color: var(--muted); line-height: 1.6; margin: 0 0 6px; }
        .bar { height: 6px; margin: 24px 0 12px; border-radius: 99px; background: var(--soft); overflow: hidden; }
        .bar span { display: block; width: 38%; height: 100%; border-radius: 99px; background: var(--accent); animation: slide 1.8s ease-in-out infinite; }
        .work svg { animation: turn 2.4s ease-in-out infinite; transform-origin: 50% 50%; }
        @keyframes slide { 0% { transform: translateX(-105%); } 100% { transform: translateX(270%); } }
        @keyframes turn { 0%, 100% { transform: rotate(-10deg); } 50% { transform: rotate(14deg); } }
        .small { font-size: .85rem; }
        .actions { display: flex; flex-wrap: wrap; gap: 12px; justify-content: center; margin-top: 24px; }
        .btn { display: inline-block; padding: 11px 20px; border-radius: 12px; font-weight: 600; text-decoration: none; border: 1px solid var(--line); color: var(--text); font-size: .95rem; }
        .btn-primary { background: #1d4ed8; border-color: #1d4ed8; color: #fff; }
        .foot { font-size: .8rem; color: rgba(255,255,255,.7); }
        @media (prefers-reduced-motion: reduce) { .bar span { animation: none; width: 100%; opacity: .5; } .work svg { animation: none; } }
    </style>
</head>
<body>
    <span class="lockup">
        <img src="/img/talep-mark.svg" alt="" height="52"><i></i>
        <img src="/img/gursoygrup-logo-wide.png" alt="Gürsoy Grup" height="46">
    </span>
    <main class="card">
        <div class="icon{{ $maintenance ? ' work' : '' }}" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="{{ $path }}"/></svg>
        </div>
        <h1>{{ $title }}</h1>
        <p>{{ $message }}</p>
        @isset($hint)
            <p>{{ $hint }}</p>
        @endisset

        @if ($maintenance)
            <div class="bar" aria-hidden="true"><span></span></div>
            <p class="small" role="status">{{ __('ui.error_503_waiting') }}</p>
            <div class="actions"><a class="btn" href="">{{ __('ui.error_try_now') }}</a></div>
            {{-- Opens by itself: asks every 10 seconds whether it is over. --}}
            <script>
                setInterval(function () {
                    fetch(location.href, { cache: 'no-store', redirect: 'manual' })
                        .then(function (answer) { if (answer.status !== 503) { location.replace(location.href); } })
                        .catch(function () {});
                }, 10000);
            </script>
        @else
            <div class="actions">
                <a class="btn" href="javascript:history.back()">{{ __('ui.error_go_back') }}</a>
                @if ($code === 419)
                    <a class="btn btn-primary" href="{{ url()->current() }}">{{ __('ui.error_reload') }}</a>
                @else
                    <a class="btn btn-primary" href="{{ url('/') }}">{{ __('ui.error_go_home') }}</a>
                @endif
            </div>
        @endif
    </main>
    {{-- The number helps whoever is asked for help; it means nothing here. --}}
    <div class="foot">{{ config('app.name') }}@unless ($maintenance) · {{ __('ui.error_code', ['code' => $code]) }}@endunless</div>
</body>
</html>
