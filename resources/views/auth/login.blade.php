@php
    $keycloakEnabled = \App\Http\Controllers\KeycloakController::enabled();
    $passwordFormOpen = ! $keycloakEnabled || filled(old('username'));
    $passwordLabel = config('auth.ldap_login_enabled') ? __('ui.login_with_password') : __('ui.login_admin_only');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>{{ __('ui.login') }} · {{ config('app.name') }}</title>

    <link rel="icon" type="image/svg+xml" href="/img/talep-mark.svg">
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700" rel="stylesheet" />

    {{-- Self-contained: the page must not depend on the Vite build being current. --}}
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        :root {
            --brand: #1d4ed8;
            --brand-dark: #1e3a8a;
            --brand-hover: #1e40af;
            --ink: #0f172a;
            --muted: #64748b;
            --line: #e2e8f0;
            --surface: #ffffff;
            --bg: #f1f5f9;
            --danger-bg: #fef2f2;
            --danger-line: #fecaca;
            --danger-ink: #b91c1c;
        }
        html, body { margin: 0; height: 100%; }
        body {
            font-family: 'Inter', ui-sans-serif, system-ui, -apple-system, 'Segoe UI', sans-serif;
            color: var(--ink);
            background: var(--bg);
            -webkit-font-smoothing: antialiased;
        }
        .layout { display: flex; min-height: 100vh; }

        .brand-panel {
            display: none;
            position: relative;
            overflow: hidden;
            flex: 1 1 50%;
            padding: 56px;
            color: #fff;
            background: linear-gradient(150deg, var(--brand) 0%, var(--brand-dark) 100%);
            flex-direction: column;
            justify-content: space-between;
        }
        .brand-panel::after {
            content: '';
            position: absolute;
            right: -160px;
            bottom: -160px;
            width: 480px;
            height: 480px;
            border-radius: 50%;
            border: 1px solid rgba(255, 255, 255, .12);
            box-shadow: 0 0 0 80px rgba(255, 255, 255, .03), 0 0 0 160px rgba(255, 255, 255, .02);
        }
        .brand-mark { display: flex; align-items: center; gap: 12px; font-weight: 600; font-size: 15px; letter-spacing: .01em; }
        /* The system's mark beside the company's own logo, on white: half of
           the company logo is transparent with dark lettering. */
        .lockup { display: inline-flex; align-items: center; gap: 18px; padding: 14px 20px 14px 14px; border-radius: 16px; background: #fff; box-shadow: 0 10px 30px rgba(15, 23, 42, .28); }
        .lockup img { display: block; width: auto; }
        .lockup .own { height: 68px; }
        .lockup .company { height: 60px; }
        .lockup i { align-self: stretch; width: 1px; background: #dbe2ea; }
        .mobile-mark .lockup { gap: 12px; padding: 0; border-radius: 0; background: none; box-shadow: none; }
        .mobile-mark .lockup .own { height: 44px; }
        .mobile-mark .lockup .company { height: 38px; }
        .brand-mark .logo {
            display: grid; place-items: center;
            width: 40px; height: 40px; border-radius: 10px;
            background: rgba(255, 255, 255, .14);
        }
        .brand-copy h2 { margin: 0 0 12px; font-size: 32px; line-height: 1.2; font-weight: 700; max-width: 420px; }
        .brand-copy p { margin: 0; font-size: 15px; line-height: 1.6; color: rgba(255, 255, 255, .78); max-width: 400px; }
        .brand-foot { font-size: 13px; color: rgba(255, 255, 255, .6); }

        .form-panel {
            flex: 1 1 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 32px 16px;
        }
        .form-box { width: 100%; max-width: 400px; }
        .mobile-mark { display: flex; flex-direction: column; align-items: flex-start; gap: 12px; margin-bottom: 32px; font-weight: 600; color: var(--brand); }

        h1 { margin: 0 0 6px; font-size: 26px; font-weight: 700; letter-spacing: -.01em; }
        .lead { margin: 0 0 28px; color: var(--muted); font-size: 15px; }

        .alert {
            display: flex; gap: 10px; align-items: flex-start;
            margin-bottom: 20px; padding: 12px 14px;
            border: 1px solid var(--danger-line); border-radius: 10px;
            background: var(--danger-bg); color: var(--danger-ink);
            font-size: 14px; line-height: 1.45;
        }
        .alert svg { flex: none; margin-top: 1px; }

        .btn {
            display: flex; align-items: center; justify-content: center; gap: 10px;
            width: 100%; height: 48px; padding: 0 16px;
            border-radius: 10px; border: 1px solid transparent;
            font: inherit; font-size: 15px; font-weight: 600;
            text-decoration: none; cursor: pointer;
            transition: background-color .15s, border-color .15s, box-shadow .15s;
        }
        .btn:focus-visible { outline: none; box-shadow: 0 0 0 3px rgba(29, 78, 216, .3); }
        .btn-primary { background: var(--brand); color: #fff; box-shadow: 0 1px 2px rgba(15, 23, 42, .12); }
        .btn-primary:hover { background: var(--brand-hover); }
        .btn-secondary { background: var(--surface); color: var(--ink); border-color: var(--line); }
        .btn-secondary:hover { border-color: #cbd5e1; background: #f8fafc; }

        .divider { display: flex; align-items: center; gap: 12px; margin: 24px 0; color: var(--muted); font-size: 13px; }
        .divider::before, .divider::after { content: ''; flex: 1; height: 1px; background: var(--line); }

        details > summary { list-style: none; }
        details > summary::-webkit-details-marker { display: none; }
        details[open] > summary { display: none; }

        .field { margin-bottom: 16px; }
        .field label { display: block; margin-bottom: 6px; font-size: 14px; font-weight: 500; }
        .input-wrap { position: relative; }
        .input-wrap input {
            width: 100%; height: 46px; padding: 0 44px 0 14px;
            border: 1px solid #cbd5e1; border-radius: 10px;
            background: var(--surface); color: var(--ink);
            font: inherit; font-size: 15px;
            transition: border-color .15s, box-shadow .15s;
        }
        .input-wrap input::placeholder { color: #94a3b8; }
        .input-wrap input:focus { outline: none; border-color: var(--brand); box-shadow: 0 0 0 3px rgba(29, 78, 216, .15); }
        .toggle-password {
            position: absolute; top: 0; right: 0; height: 46px; width: 44px;
            display: grid; place-items: center;
            border: 0; background: none; color: var(--muted); cursor: pointer;
        }
        .toggle-password:hover { color: var(--ink); }
        .password-form .btn { margin-top: 8px; }

        .footnote { margin-top: 28px; font-size: 13px; color: var(--muted); text-align: center; }

        @media (min-width: 960px) {
            .brand-panel { display: flex; }
            .mobile-mark { display: none; }
        }
    </style>
</head>

<body>
    <div class="layout">
        <aside class="brand-panel">
            <div class="brand-mark">
                <span class="lockup">
                    <img src="/img/talep-mark.svg" alt="" class="own"><i></i>
                    <img src="{{ config('app.logo_url') }}" alt="{{ __('ui.gursoy_group') }}" class="company">
                </span>
            </div>

            <div class="brand-copy">
                <h2>{{ config('app.name') }}</h2>
                <p>{{ __('ui.login_tagline') }}</p>
            </div>

            <div class="brand-foot">© {{ now()->year }} {{ __('ui.gursoy_group') }}</div>
        </aside>

        <main class="form-panel">
            <div class="form-box">
                <div class="mobile-mark">
                    <span class="lockup">
                        <img src="/img/talep-mark.svg" alt="" class="own"><i></i>
                        <img src="{{ config('app.logo_url') }}" alt="{{ __('ui.gursoy_group') }}" class="company">
                    </span>
                    <span>{{ config('app.name') }}</span>
                </div>

                <h1>{{ __('ui.login') }}</h1>
                <p class="lead">{{ __('ui.corporate_login_hint') }}</p>

                @if ($errors->any())
                    <div class="alert" role="alert">
                        <svg width="18" height="18" fill="currentColor" viewBox="0 0 20 20" aria-hidden="true">
                            <path fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16zm-.75-11.5a.75.75 0 0 1 1.5 0v4a.75.75 0 0 1-1.5 0v-4zM10 14.5a1 1 0 1 0 0-2 1 1 0 0 0 0 2z" clip-rule="evenodd" />
                        </svg>
                        <span>{{ $errors->first() }}</span>
                    </div>
                @endif

                @if ($keycloakEnabled)
                    <a href="{{ route('login.keycloak') }}" class="btn btn-primary">
                        <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 3l7 3v5c0 4.5-3 8.3-7 10-4-1.7-7-5.5-7-10V6l7-3z" />
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4" />
                        </svg>
                        {{ __('ui.keycloak_login_button') }}
                    </a>

                    <div class="divider">{{ __('ui.or') }}</div>
                @endif

                <details @if ($passwordFormOpen) open @endif>
                    <summary class="btn btn-secondary">{{ $passwordLabel }}</summary>

                    <form method="POST" action="{{ route('login.submit') }}" class="password-form">
                        @csrf

                        <div class="field">
                            <label for="username">{{ __('ui.username') }}</label>
                            <div class="input-wrap">
                                <input type="text" name="username" id="username" value="{{ old('username') }}" required
                                    autocomplete="username" placeholder="{{ __('ui.enter_username') }}"
                                    @if (! $keycloakEnabled || filled(old('username'))) autofocus @endif>
                            </div>
                        </div>

                        <div class="field">
                            <label for="password">{{ __('ui.password') }}</label>
                            <div class="input-wrap">
                                <input type="password" name="password" id="password" required
                                    autocomplete="current-password" placeholder="{{ __('ui.enter_password') }}">
                                <button type="button" class="toggle-password" data-toggle-password
                                    aria-label="{{ __('ui.show_password') }}"
                                    data-label-show="{{ __('ui.show_password') }}"
                                    data-label-hide="{{ __('ui.hide_password') }}">
                                    <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.5 12C3.8 7.9 7.5 5 12 5s8.2 2.9 9.5 7c-1.3 4.1-5 7-9.5 7s-8.2-2.9-9.5-7z" />
                                        <circle cx="12" cy="12" r="3" />
                                    </svg>
                                </button>
                            </div>
                        </div>

                        <button type="submit" class="btn {{ $keycloakEnabled ? 'btn-secondary' : 'btn-primary' }}">
                            {{ __('ui.login') }}
                        </button>
                    </form>
                </details>

                <p class="footnote">{{ __('ui.login_help') }}</p>
            </div>
        </main>
    </div>

    <script>
        document.querySelectorAll('[data-toggle-password]').forEach(function (button) {
            button.addEventListener('click', function () {
                var input = document.getElementById('password');
                var show = input.type === 'password';
                input.type = show ? 'text' : 'password';
                button.setAttribute('aria-label', show ? button.dataset.labelHide : button.dataset.labelShow);
            });
        });
    </script>
</body>

</html>
