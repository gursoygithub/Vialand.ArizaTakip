{{--
    Team performance report: the verdict first, then why, then the tables
    behind it. Own CSS on purpose: Filament's prebuilt CSS does not scan
    custom page views (see app/Filament/CLAUDE.md).
--}}
@php
    use App\Services\TeamPerformanceService as P;

    $s = $report['summary'];
    $num = fn ($v, int $d = 1): string => $v === null ? '—' : number_format($v, $d, ',', '.');
    $pct = fn ($v): string => $v === null ? '—' : '%'.$num($v);
    $tone = fn (array $r): string => P::tone($r['compliance'], $r['target'], $r['total']);
    $initials = fn (string $name): string => collect(preg_split('/\s+/u', trim($name)))->filter()->take(2)->map(fn ($p) => mb_substr($p, 0, 1))->implode('');
    $verdict = ['success' => __('ui.report_above_target'), 'warning' => __('ui.report_near_target'), 'danger' => __('ui.report_below_target'), 'gray' => __('ui.report_few')][$tone($s)];
    $owners = [
        ['personal_breaches', __('ui.report_owner_person'), 'var(--bad)', __('ui.report_short_person')],
        ['handover_breaches', __('ui.report_owner_handover'), 'var(--mid)', __('ui.report_short_handover')],
        ['dispatch_delays', __('ui.report_owner_dispatch'), 'var(--info)', __('ui.report_short_dispatch')],
    ];
    $circle = 2 * M_PI * 52;
    $tabs = [
        'teams' => [__('ui.teams'), count($report['teams'])],
        'people' => [__('ui.report_people'), count($report['people'])],
        'late' => [__('ui.report_late_list'), count($report['late'])],
        'split' => [__('ui.report_split'), null],
    ];
@endphp

<x-filament-panels::page>
<style>
    .pr{--ok:#15803d;--mid:#b45309;--bad:#b91c1c;--info:#1d4ed8;--none:#64748b;--line:rgba(148,163,184,.28);--soft:rgba(148,163,184,.12);--mut:#64748b;display:flex;flex-direction:column;gap:20px;min-width:0}
    .dark .pr{--ok:#4ade80;--mid:#fbbf24;--bad:#f87171;--info:#60a5fa;--none:#94a3b8;--mut:#94a3b8}
    .pr .t-success{color:var(--ok)}.pr .t-warning{color:var(--mid)}.pr .t-danger{color:var(--bad)}.pr .t-gray{color:var(--none)}
    .pr .b-success{background:var(--ok)}.pr .b-warning{background:var(--mid)}.pr .b-danger{background:var(--bad)}.pr .b-gray{background:var(--none)}
    .pr .mut{color:var(--mut)}
    .pr-pills{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:16px}
    .pr-pill{padding:6px 14px;border-radius:99px;border:1px solid var(--line);font-size:.82rem;font-weight:600}
    .pr-pill:hover{background:var(--soft)}
    .pr-pill.on{background:#2563eb;border-color:#2563eb;color:#fff}
    .pr-top{display:grid;grid-template-columns:minmax(0,1.15fr) minmax(0,1fr);gap:20px}
    @media(max-width:1100px){.pr-top{grid-template-columns:minmax(0,1fr)}}
    .pr-hero{display:flex;gap:24px;align-items:center;flex-wrap:wrap}
    .pr-hero>div:last-child{flex:1;min-width:230px}
    .pr-ring{position:relative;width:148px;height:148px;flex:none}
    .pr-ring b{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;font-size:1.65rem;font-variant-numeric:tabular-nums}
    .pr-stack{display:flex;height:10px;border-radius:99px;overflow:hidden;gap:2px;margin:8px 0 10px}
    .pr-stack span{min-width:6px}
    .pr-legend{display:flex;flex-direction:column;gap:4px;font-size:.85rem}
    .pr-legend div{display:flex;align-items:center;gap:8px}
    .pr-legend i{width:9px;height:9px;border-radius:3px;flex:none}
    .pr-legend b{margin-left:auto;font-variant-numeric:tabular-nums}
    .pr-bars{display:flex;gap:10px;align-items:flex-end;height:150px}
    .pr-bar{flex:1;display:flex;flex-direction:column;align-items:center;justify-content:flex-end;height:100%;gap:5px;min-width:0;font-size:.75rem}
    .pr-bar .col{position:relative;width:100%;max-width:46px;height:96px;background:var(--soft);border-radius:8px;overflow:hidden}
    .pr-bar .fill{position:absolute;left:0;right:0;bottom:0;border-radius:8px}
    .pr-bar .goal{position:absolute;left:0;right:0;border-top:2px dashed var(--mut);opacity:.7}
    .pr-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(165px,1fr));gap:12px}
    .pr-card{border:1px solid var(--line);border-radius:12px;padding:14px 16px}
    .pr-card .v{font-size:1.35rem;font-weight:700;font-variant-numeric:tabular-nums;line-height:1.35}
    .pr-card .l{font-size:.8rem;font-weight:600}.pr-card .h{font-size:.75rem;color:var(--mut)}
    .pr-tabs{display:flex;gap:4px;overflow-x:auto;overflow-y:hidden;border-bottom:1px solid var(--line);margin-bottom:14px}
    .pr-tabs button{padding:10px 14px;font-weight:600;font-size:.88rem;border-bottom:2px solid transparent;white-space:nowrap;color:var(--mut)}
    .pr-tabs button[aria-selected=true]{color:var(--info);border-color:var(--info)}
    .pr-tabs small{background:var(--soft);border-radius:99px;padding:1px 8px;margin-left:6px;font-size:.72rem}
    .pr-scroll{overflow-x:auto}
    .pr table{width:100%;border-collapse:collapse;font-size:.86rem}
    .pr th,.pr td{padding:10px;border-bottom:1px solid var(--line);text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}
    .pr th{font-size:.75rem;color:var(--mut);font-weight:600}
    .pr th:first-child,.pr td:first-child,.pr .l{text-align:left}
    .pr tbody tr:hover{background:var(--soft)}
    .pr tbody tr:last-child td{border-bottom:0}
    .pr th button{font:inherit;color:inherit}.pr th button:hover{color:var(--info)}
    .pr th[aria-sort=ascending] button::after{content:' ↑'}.pr th[aria-sort=descending] button::after{content:' ↓'}
    .pr td .sub{display:block;font-size:.75rem;color:var(--mut);font-weight:400}
    .pr a:hover,.pr .lnk:hover{text-decoration:underline}
    .pr a,.pr .lnk{color:var(--info);font-weight:600}
    .pr-rate{display:inline-flex;align-items:center;gap:10px;font-weight:700}
    .pr-rate .tr{width:64px;height:6px;border-radius:99px;background:var(--soft);overflow:hidden}
    .pr-rate .tr i{display:block;height:100%;border-radius:99px}
    .pr-who{display:flex;align-items:center;gap:10px}
    .pr-who .av{width:32px;height:32px;border-radius:99px;background:rgba(37,99,235,.14);color:var(--info);display:flex;align-items:center;justify-content:center;font-size:.72rem;font-weight:700;flex:none}
    .pr-search{width:100%;max-width:340px;padding:8px 12px;border:1px solid var(--line);border-radius:8px;background:transparent;font-size:.86rem;margin-bottom:10px}
    .pr-split{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,380px),1fr));gap:24px}
    .pr h3{font-weight:700;font-size:.92rem;margin-bottom:4px}
    .pr-empty{padding:28px 10px;text-align:center;color:var(--mut)}
</style>

<div class="pr">
    <x-filament::section>
        <div class="pr-pills">
            @foreach ($periodNames as $name)
                <button type="button" wire:click="usePeriod('{{ $name }}')" @class(['pr-pill', 'on' => $chosen === $name])>{{ __('ui.report_period_'.$name) }}</button>
            @endforeach
        </div>
        {{ $this->form }}
    </x-filament::section>

    <div class="pr-top">
        <x-filament::section :heading="__('ui.report_overview')" :description="$period">
            <div class="pr-hero">
                <div class="pr-ring">
                    <svg viewBox="0 0 120 120" width="148" height="148" role="img" aria-label="{{ __('ui.report_compliance') }} {{ $pct($s['compliance']) }}">
                        <circle cx="60" cy="60" r="52" fill="none" stroke="var(--soft)" stroke-width="11"/>
                        @if ($s['compliance'])
                            <circle cx="60" cy="60" r="52" fill="none" class="t-{{ $tone($s) }}" stroke="currentColor" stroke-width="11" stroke-linecap="round"
                                    stroke-dasharray="{{ round($circle * $s['compliance'] / 100, 1) }} {{ round($circle, 1) }}" transform="rotate(-90 60 60)"/>
                        @endif
                        @if ($s['target'])
                            <line x1="60" y1="1" x2="60" y2="16" stroke="currentColor" stroke-width="2.5" transform="rotate({{ round($s['target'] * 3.6, 1) }} 60 60)"/>
                        @endif
                    </svg>
                    <b class="t-{{ $tone($s) }}">{{ $pct($s['compliance']) }}</b>
                </div>
                <div>
                    @if ($s['total'] === 0)
                        <div class="mut">{{ __('ui.report_empty') }}</div>
                    @else
                        <div style="font-weight:700;font-size:1.05rem;">{{ __('ui.report_compliance_hint', ['on' => $s['on_time'], 'total' => $s['total']]) }}</div>
                        <div class="mut" style="font-size:.85rem;">{{ $verdict }} {{ __('ui.report_target', ['value' => $num($s['target'], fmod((float) $s['target'], 1.0) === 0.0 ? 0 : 1)]) }}</div>
                        @if ($s['open_late'] + $s['waiting'] > 0)
                            <div class="mut" style="font-size:.8rem;margin-top:4px;">{{ __('ui.report_open_part', ['late' => $s['open_late'], 'waiting' => $s['waiting']]) }}</div>
                        @endif
                        <div style="margin-top:14px;">
                            @if ($s['breached'] === 0)
                                <span class="t-success" style="font-weight:600;font-size:.88rem;">{{ __('ui.report_late_none') }}</span>
                            @else
                                <div style="font-size:.85rem;font-weight:700;">{{ __('ui.report_late_why') }} <span class="mut" style="font-weight:500;">{{ $s['breached'] }} {{ mb_strtolower(__('ui.report_breached')) }}</span></div>
                                <div class="pr-stack">
                                    @foreach ($owners as [$key, $label, $color])
                                        @if ($s[$key] > 0)<span title="{{ $label }}: {{ $s[$key] }}" style="flex:{{ $s[$key] }};background:{{ $color }};"></span>@endif
                                    @endforeach
                                </div>
                                <div class="pr-legend">
                                    @foreach ($owners as [$key, $label, $color])
                                        <div><i style="background:{{ $color }};"></i>{{ $label }}<b>{{ $s[$key] }}</b></div>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endif
                </div>
            </div>
        </x-filament::section>

        <x-filament::section :heading="__('ui.report_trend')" :description="__('ui.report_trend_hint')">
            <div class="pr-bars">
                @foreach ($trend as $month)
                    <div class="pr-bar" title="{{ $month['month']->translatedFormat('F Y') }}: {{ $pct($month['compliance']) }} · {{ $month['total'] }}">
                        <strong class="t-{{ $tone($month) }}">{{ $month['compliance'] === null ? '—' : '%'.$num($month['compliance'], 0) }}</strong>
                        <div class="col">
                            @if ($month['compliance'] !== null)
                                <div class="fill b-{{ $tone($month) }}" style="height:{{ max(2, $month['compliance']) }}%;"></div>
                                <div class="goal" style="bottom:{{ $month['target'] }}%;"></div>
                            @endif
                        </div>
                        <span style="font-weight:600;">{{ $month['month']->translatedFormat('M') }}</span>
                        <span class="mut">{{ $month['total'] }}{{ $month['running'] ? ' · '.__('ui.report_trend_running') : '' }}</span>
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    </div>

    <x-filament::section>
        <div class="pr-cards">
            @foreach ([
                [__('ui.report_avg_resolution'), $minutes($s['avg_resolution_minutes']), '', ''],
                [__('ui.report_response_breached'), $s['response_breached'], __('ui.report_response_hint'), $s['response_breached'] > 0 ? 't-warning' : ''],
                [__('ui.report_holds'), $s['holds'], $s['holds'] === 0 ? __('ui.report_holds_hint') : $minutes($s['hold_minutes']).' · '.collect($report['hold_reasons'])->take(2)->map(fn ($count, $reason) => $reason.': '.$count)->implode(' · '), ''],
                [__('ui.report_reopen_rate'), $pct($s['reopen_rate']), __('ui.report_reopen_hint', ['count' => $s['reopened'], 'rejections' => $s['rejections']]), ''],
                [__('ui.report_satisfaction'), $s['satisfaction'] === null ? '—' : $num($s['satisfaction']).' / 5', __('ui.report_rated', ['count' => $s['rated']]), ''],
                [__('ui.report_exempted'), $s['exempted'], __('ui.report_cancelled_after_breach', ['count' => $s['cancelled_after_breach']]), ''],
            ] as [$label, $value, $hint, $class])
                <div class="pr-card">
                    <div class="l">{{ $label }}</div>
                    <div class="v {{ $class }}">{{ $value }}</div>
                    <div class="h">{{ $hint }}</div>
                </div>
            @endforeach
        </div>
    </x-filament::section>

    {{-- A new key per result: sorting moves rows, so a changed table is drawn afresh. --}}
    <x-filament::section>
        <div wire:key="tables-{{ md5(json_encode($filters).json_encode($s)) }}"
             x-data="{
                tab: $persist('teams').as('team-report-tab'),
                find: '',
                sort(th) {
                    const down = th.getAttribute('aria-sort') !== 'descending';
                    const at = [...th.parentNode.children].indexOf(th);
                    const body = th.closest('table').tBodies[0];
                    const value = (row) => row.children[at].dataset.v ?? '';
                    th.parentNode.querySelectorAll('th').forEach((other) => other.removeAttribute('aria-sort'));
                    th.setAttribute('aria-sort', down ? 'descending' : 'ascending');
                    [...body.rows].sort((a, b) => {
                        const [x, y] = [value(a), value(b)];
                        if (x === '' || y === '') return (x === '') - (y === '');
                        const order = isNaN(x) || isNaN(y) ? x.localeCompare(y, 'tr') : x - y;
                        return down ? -order : order;
                    }).forEach((row) => body.appendChild(row));
                },
             }">
            <div class="pr-tabs" role="tablist">
                @foreach ($tabs as $key => [$label, $count])
                    <button type="button" role="tab" x-on:click="tab = '{{ $key }}'" x-bind:aria-selected="tab === '{{ $key }}'">{{ $label }}@if ($count !== null)<small>{{ $count }}</small>@endif</button>
                @endforeach
            </div>

            <div x-show="tab === 'teams'" class="pr-scroll">
                @if (count($filters['team_ids'] ?? []) > 0)
                    <button type="button" class="lnk" style="font-size:.82rem;margin-bottom:8px;" wire:click="onlyTeam">← {{ __('ui.report_all_teams') }}</button>
                @endif
                @if ($report['teams'] === [])
                    <div class="pr-empty">{{ __('ui.report_empty') }}</div>
                @else
                    <table>
                        <thead><tr>
                            @foreach ([__('ui.team'), __('ui.report_sealed'), __('ui.report_compliance'), __('ui.report_breached'), __('ui.report_response_breached'), __('ui.report_avg_resolution'), __('ui.report_holds'), __('ui.report_reopen_rate'), __('ui.report_satisfaction')] as $head)
                                <th><button type="button" x-on:click="sort($el.closest('th'))" title="{{ __('ui.report_sort') }}">{{ $head }}</button></th>
                            @endforeach
                        </tr></thead>
                        <tbody>
                        @foreach ($report['teams'] as $r)
                            <tr>
                                <td data-v="{{ $r['name'] }}"><button type="button" class="lnk" wire:click="onlyTeam({{ $r['id'] }})" title="{{ __('ui.report_only_team') }}">{{ $r['name'] }}</button><span class="sub">{{ $r['type'] }}</span></td>
                                <td data-v="{{ $r['total'] }}">{{ $r['total'] }}</td>
                                <td data-v="{{ $r['compliance'] }}"><span class="pr-rate t-{{ $tone($r) }}"><span class="tr"><i class="b-{{ $tone($r) }}" style="width:{{ $r['compliance'] ?? 0 }}%;"></i></span>{{ $pct($r['compliance']) }}</span></td>
                                <td data-v="{{ $r['breached'] }}">{{ $r['breached'] }}@if ($r['breached'] > 0)<span class="sub">{{ collect($owners)->filter(fn ($o) => $r[$o[0]] > 0)->map(fn ($o) => $o[3].' '.$r[$o[0]])->implode(' · ') }}</span>@endif</td>
                                <td data-v="{{ $r['response_breached'] }}">{{ $r['response_breached'] }}</td>
                                <td data-v="{{ $r['avg_resolution_minutes'] }}">{{ $minutes($r['avg_resolution_minutes']) }}</td>
                                <td data-v="{{ $r['hold_minutes'] }}">{{ $r['holds'] }}@if ($r['holds'] > 0)<span class="sub">{{ $minutes($r['hold_minutes']) }}</span>@endif</td>
                                <td data-v="{{ $r['reopen_rate'] }}">{{ $pct($r['reopen_rate']) }}</td>
                                <td data-v="{{ $r['satisfaction'] }}">{{ $num($r['satisfaction']) }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                @endif
            </div>

            <div x-show="tab === 'people'" x-cloak class="pr-scroll">
                <p class="mut" style="font-size:.82rem;margin-bottom:8px;">{{ __('ui.report_people_hint') }}</p>
                @if ($report['people'] === [])
                    <div class="pr-empty">{{ __('ui.report_empty') }}</div>
                @else
                    <table>
                        <thead><tr>
                            @foreach ([__('ui.name'), __('ui.report_sealed'), __('ui.report_performance'), __('ui.report_personal_breaches'), __('ui.report_avg_own_time'), __('ui.report_holds'), __('ui.report_reopened'), __('ui.report_rejections'), __('ui.report_satisfaction')] as $head)
                                <th><button type="button" x-on:click="sort($el.closest('th'))" title="{{ __('ui.report_sort') }}">{{ $head }}</button></th>
                            @endforeach
                        </tr></thead>
                        <tbody>
                        @foreach ($report['people'] as $r)
                            <tr>
                                <td data-v="{{ $r['name'] }}"><div class="pr-who"><span class="av">{{ $initials($r['name']) }}</span><span>@if ($url = $personUrl($r['id']))<a href="{{ $url }}">{{ $r['name'] }}</a>@else<strong>{{ $r['name'] }}</strong>@endif<span class="sub">{{ $r['company'] }}</span></span></div></td>
                                <td data-v="{{ $r['total'] }}">{{ $r['total'] }}</td>
                                <td data-v="{{ $r['compliance'] }}"><span class="pr-rate t-{{ $tone($r) }}"><span class="tr"><i class="b-{{ $tone($r) }}" style="width:{{ $r['compliance'] }}%;"></i></span>{{ $pct($r['compliance']) }}</span></td>
                                <td data-v="{{ $r['personal_breaches'] }}">{{ $r['personal_breaches'] }}</td>
                                <td data-v="{{ $r['avg_resolution_minutes'] }}">{{ $minutes($r['avg_resolution_minutes']) }}</td>
                                <td data-v="{{ $r['hold_minutes'] }}">{{ $r['holds'] }}@if ($r['holds'] > 0)<span class="sub">{{ $minutes($r['hold_minutes']) }}</span>@endif</td>
                                <td data-v="{{ $r['reopened'] }}">{{ $r['reopened'] }}</td>
                                <td data-v="{{ $r['rejections'] }}">{{ $r['rejections'] }}</td>
                                <td data-v="{{ $r['satisfaction'] }}">{{ $num($r['satisfaction']) }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                @endif
            </div>

            <div x-show="tab === 'late'" x-cloak class="pr-scroll">
                <p class="mut" style="font-size:.82rem;margin-bottom:8px;">{{ __('ui.report_late_list_hint') }}</p>
                @if ($report['late'] === [])
                    <div class="pr-empty">{{ __('ui.report_late_none') }}</div>
                @else
                    <input type="search" class="pr-search" x-model="find" placeholder="{{ __('ui.report_search') }}" aria-label="{{ __('ui.report_search') }}">
                    <table>
                        <thead><tr>
                            @foreach ([[__('ui.ticket_no'), ''], [__('ui.team'), 'l'], [__('ui.priority'), 'l'], [__('ui.status'), 'l'], [__('ui.report_late_owner'), 'l'], [__('ui.report_late_by'), '']] as [$head, $class])
                                <th class="{{ $class }}"><button type="button" x-on:click="sort($el.closest('th'))" title="{{ __('ui.report_sort') }}">{{ $head }}</button></th>
                            @endforeach
                        </tr></thead>
                        <tbody>
                        @foreach ($report['late'] as $r)
                            @php $owner = $r['people'] !== [] ? implode(', ', $r['people']) : $r['attribution']->getLabel(); @endphp
                            <tr x-show="$el.dataset.find.includes(find.toLocaleLowerCase('tr'))" data-find="{{ \Illuminate\Support\Str::of($r['ticket_no'].' '.$r['title'].' '.$r['team'].' '.$owner)->replace(['I', 'İ'], ['ı', 'i'])->lower() }}">
                                <td data-v="{{ $r['ticket_no'] }}">@if ($r['url'])<a href="{{ $r['url'] }}">{{ $r['ticket_no'] }}</a><span class="sub">{{ \Illuminate\Support\Str::limit((string) $r['title'], 60) }}</span>@else<strong>{{ $r['ticket_no'] }}</strong><span class="sub">{{ __('ui.report_late_hidden') }}</span>@endif</td>
                                <td class="l" data-v="{{ $r['team'] }}">{{ $r['team'] }}</td>
                                <td class="l" data-v="{{ $r['priority']->value }}">{{ $r['priority']->getLabel() }}</td>
                                <td class="l" data-v="{{ $r['status']?->getLabel() }}">{{ $r['status']?->getLabel() }}</td>
                                <td class="l" data-v="{{ $owner }}">{{ $owner }}</td>
                                <td data-v="{{ $r['overdue_minutes'] }}"><strong class="t-danger">{{ $minutes($r['overdue_minutes']) }}</strong></td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                @endif
            </div>

            <div x-show="tab === 'split'" x-cloak>
                <div class="pr-split">
                    @foreach ([[__('ui.report_by_type'), $report['types']], [__('ui.report_by_priority'), $report['priorities']], [__('ui.report_by_category'), $report['categories']], [__('ui.report_companies'), $report['companies']]] as [$title, $rows])
                        <div class="pr-scroll">
                            <h3>{{ $title }}</h3>
                            @if ($rows === [])
                                <div class="pr-empty">{{ __('ui.report_empty') }}</div>
                            @else
                                <table>
                                    <thead><tr><th>{{ __('ui.name') }}</th><th>{{ __('ui.report_sealed') }}</th><th>{{ $loop->last ? __('ui.report_performance') : __('ui.report_compliance') }}</th></tr></thead>
                                    <tbody>
                                    @foreach ($rows as $r)
                                        <tr>
                                            <td>{{ $r['name'] }}</td>
                                            <td>{{ $r['total'] }}</td>
                                            <td><span class="pr-rate t-{{ $tone($r) }}"><span class="tr"><i class="b-{{ $tone($r) }}" style="width:{{ $r['compliance'] }}%;"></i></span>{{ $pct($r['compliance']) }}</span></td>
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </x-filament::section>

    <p class="mut" style="font-size:.78rem;">{{ __('ui.report_rules') }}</p>
</div>
</x-filament-panels::page>
