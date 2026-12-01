@php
    $sections = [
        'id_token' => __('ui.keycloak_claims_id_token'),
        'access_token' => __('ui.keycloak_claims_access_token'),
        'userinfo' => __('ui.keycloak_claims_userinfo'),
    ];
    $highlighted = ['sub', 'preferred_username', 'email', 'name', 'employeeID', 'employeeid', 'tc_kimlik_no', 'user_id'];
    $show = fn (mixed $value): string => is_string($value)
        ? $value
        : (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('ui.keycloak_claims_title') }} · {{ config('app.name') }}</title>

    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body { margin: 0; padding: 32px 16px; background: #f1f5f9; color: #0f172a; font: 14px/1.5 ui-sans-serif, system-ui, -apple-system, 'Segoe UI', sans-serif; }
        .wrap { max-width: 960px; margin: 0 auto; }
        h1 { margin: 0 0 4px; font-size: 22px; }
        .lead { margin: 0 0 24px; color: #64748b; }
        .card { margin-bottom: 20px; background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; overflow: hidden; }
        .card h2 { margin: 0; padding: 12px 16px; font-size: 15px; background: #f8fafc; border-bottom: 1px solid #e2e8f0; }
        table { width: 100%; border-collapse: collapse; }
        td { padding: 8px 16px; border-top: 1px solid #f1f5f9; vertical-align: top; }
        tr:first-child td { border-top: 0; }
        td.key { width: 32%; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; color: #334155; }
        td.value { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; white-space: pre-wrap; word-break: break-all; }
        tr.important td { background: #eff6ff; }
        tr.important td.key { font-weight: 700; color: #1d4ed8; }
        .empty { padding: 16px; color: #64748b; }
        .notice { margin-bottom: 20px; padding: 12px 16px; border: 1px solid #fde68a; border-radius: 10px; background: #fffbeb; color: #92400e; }
        textarea { display: block; width: 100%; min-height: 120px; margin: 0; padding: 12px 16px; border: 0; font: 12px/1.5 ui-monospace, SFMono-Regular, Menlo, monospace; resize: vertical; }
        .bar { display: flex; justify-content: flex-end; padding: 8px 16px; border-top: 1px solid #e2e8f0; }
        button { padding: 6px 12px; border: 1px solid #cbd5e1; border-radius: 8px; background: #fff; font: inherit; cursor: pointer; }
        button:hover { background: #f8fafc; }
        a { color: #1d4ed8; }
    </style>
</head>

<body>
    <div class="wrap">
        <h1>{{ __('ui.keycloak_claims_title') }}</h1>
        <p class="lead">{{ __('ui.keycloak_claims_lead') }} · <a href="{{ url('/') }}">{{ __('ui.back_to_panel') }}</a></p>

        @if (! $claims)
            <div class="notice">{{ __('ui.keycloak_claims_none') }}</div>
        @else
            @foreach ($sections as $key => $title)
                <section class="card">
                    <h2>{{ $title }}</h2>
                    @if (empty($claims[$key]))
                        <div class="empty">{{ __('ui.keycloak_claims_section_empty') }}</div>
                    @else
                        <table>
                            @foreach ($claims[$key] as $name => $value)
                                <tr @class(['important' => in_array($name, $highlighted, true)])>
                                    <td class="key">{{ $name }}</td>
                                    <td class="value">{{ $show($value) }}</td>
                                </tr>
                            @endforeach
                        </table>
                    @endif
                </section>
            @endforeach

            @if ($idToken)
                <section class="card">
                    <h2>{{ __('ui.keycloak_claims_raw_id_token') }}</h2>
                    <textarea id="raw-id-token" readonly>{{ $idToken }}</textarea>
                    <div class="bar">
                        <button type="button" onclick="navigator.clipboard.writeText(document.getElementById('raw-id-token').value); this.textContent = @js(__('ui.copied'));">{{ __('ui.copy') }}</button>
                    </div>
                </section>
            @endif
        @endif
    </div>
</body>

</html>
