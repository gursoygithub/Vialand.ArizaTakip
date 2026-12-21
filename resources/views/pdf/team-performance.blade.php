{{-- The report on paper: the same tables as the Excel file. --}}
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="utf-8">
    <title>{{ __('ui.team_performance_report') }}</title>
    <style>
        @page { margin: 28px 30px 36px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 9px; color: #1e293b; }
        h1 { font-size: 17px; margin: 0 0 2px; }
        h2 { font-size: 12px; margin: 16px 0 5px; color: #1d4ed8; }
        table { width: 100%; border-collapse: collapse; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        th { background: #f1f5f9; text-align: left; padding: 5px 6px; font-size: 8px; border-bottom: 1px solid #cbd5e1; }
        td { padding: 4px 6px; border-bottom: 1px solid #e2e8f0; }
        .n { text-align: right; }
        .muted { color: #64748b; }
        .half { width: 55%; }
    </style>
</head>
<body>
    <h1>{{ __('ui.team_performance_report') }}</h1>
    <div class="muted">{{ $period }}</div>
    @foreach ($tables as $table)
        <h2>{{ $table['title'] }}</h2>
        @if ($table['rows'] === [])
            <div class="muted">{{ __('ui.report_empty') }}</div>
        @else
            <table @class(['half' => $loop->first])>
                @unless ($loop->first)
                    <thead><tr>@foreach ($table['head'] as $head)<th>{{ $head }}</th>@endforeach</tr></thead>
                @endunless
                <tbody>
                @foreach ($table['rows'] as $row)
                    <tr>
                        @foreach ($row as $value)
                            <td @class(['n' => ! $loop->parent->parent->first && (is_int($value) || is_float($value))])>{{ is_float($value) ? str_replace('.', ',', (string) $value) : ($value ?? '—') }}</td>
                        @endforeach
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    @endforeach
    <p class="muted">{{ __('ui.report_rules') }}</p>
</body>
</html>
