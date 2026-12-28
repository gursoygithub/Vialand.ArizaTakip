{{-- Outlook draws mail with Word: tables and inline styles only. --}}
@php
    $isFixed = $kind === \App\Services\SystemHealth::FIXED;
    $accent = $isFixed ? '#15803d' : '#b91c1c';
    $soft = $isFixed ? '#ecfdf3' : '#fdf0f0';
@endphp
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $heading }}</title>
</head>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #333; margin: 0; padding: 0; background-color: #f5f5f5;">
<table width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #f5f5f5;">
    <tr>
        <td align="center" style="padding: 24px 12px;">
            <table width="560" cellpadding="0" cellspacing="0" border="0" style="background-color: #ffffff; border-radius: 8px; border: 1px solid #e0e0e0;">
                <tr>
                    <td style="border-top: 4px solid {{ $accent }}; padding: 24px 28px 18px; border-bottom: 1px solid #e0e0e0;">
                        <span style="font-size: 12px; color: #666;">{{ config('app.name') }} · {{ parse_url((string) config('app.url'), PHP_URL_HOST) }}</span>
                        <h1 style="margin: 10px 0 0; font-size: 20px; line-height: 28px; font-weight: 700; color: #111;">{{ $heading }}</h1>
                    </td>
                </tr>
                <tr>
                    <td style="padding: 24px 28px 8px; font-size: 14px;">
                        <p style="margin: 0 0 6px; font-size: 15px; color: #111;">Merhaba <strong>{{ $name }}</strong>,</p>
                        <p style="margin: 0 0 20px; color: #555;">{{ __("ui.system_mail_intro_{$kind}") }}</p>
                        @foreach ($statuses as $status)
                            <table width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-bottom: 14px;">
                                <tr>
                                    <td style="border-left: 4px solid {{ $accent }}; background-color: {{ $soft }}; padding: 12px 16px; font-size: 14px; color: #333;">
                                        <strong style="font-size: 15px;">{{ $isFixed ? $status['check']->label() : $status['check']->problem() }}</strong><br>
                                        @if ($isFixed)
                                            {{ __('ui.system_mail_state') }}: {{ $status['state'] }}
                                        @else
                                            <strong>{{ __('ui.system_mail_impact') }}:</strong> {{ $status['check']->impact() }}<br>
                                            <strong>{{ __('ui.system_mail_reason') }}:</strong> {{ $status['reason'] }}<br>
                                            @if ($status['last_success_at'])
                                                <strong>{{ __('ui.system_mail_last_success') }}:</strong> {{ $status['last_success_at']->translatedFormat('d F Y H:i') }}<br>
                                            @endif
                                            <strong>{{ __('ui.system_mail_advice') }}:</strong> {{ $status['advice'] }}
                                        @endif
                                    </td>
                                </tr>
                            </table>
                        @endforeach
                        <p style="margin: 20px 0; text-align: center;">
                            <a href="{{ config('app.url') }}" style="display: inline-block; padding: 12px 32px; font-weight: 700; color: #ffffff; background-color: #1d4ed8; border-radius: 6px; text-decoration: none;">{{ __('ui.system_mail_open_panel') }}</a>
                        </p>
                    </td>
                </tr>
                <tr>
                    <td align="center" style="background-color: #f9f9f9; padding: 14px 28px; border-top: 1px solid #e0e0e0; font-size: 12px; color: #666;">{{ __('ui.system_mail_footer') }}</td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
