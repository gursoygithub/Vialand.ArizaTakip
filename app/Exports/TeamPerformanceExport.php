<?php

namespace App\Exports;

use App\Exports\Sheets\ReportSheet;
use App\Filament\Resources\TeamTicketResource;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * The team performance report as tables: one sheet each in Excel, one
 * section each in the PDF. Both read the same rows as the screen.
 */
class TeamPerformanceExport implements WithMultipleSheets
{
    /**
     * @param  array<string, mixed>  $report  TeamPerformanceService::report()
     * @param  array<string, string>  $about  period, teams, type, created
     */
    public function __construct(private array $report, private array $about) {}

    /**
     * @return array<int, ReportSheet>
     */
    public function sheets(): array
    {
        return array_map(
            fn (array $table): ReportSheet => new ReportSheet($table['title'], $table['head'], $table['rows']),
            $this->tables(),
        );
    }

    /**
     * @return array<int, array{title: string, head: array<int, string>, rows: array<int, array<int, mixed>>}>
     */
    public function tables(): array
    {
        $time = fn (?int $minutes): ?string => $minutes === null ? null : TeamTicketResource::workingDuration($minutes);
        $s = $this->report['summary'];

        $figures = [__('ui.report_sealed'), __('ui.report_on_time'), __('ui.report_breached'), __('ui.report_compliance').' (%)'];
        $figure = fn (array $r): array => [$r['total'], $r['on_time'], $r['breached'], $r['compliance']];

        $split = fn (string $title, array $rows): array => array_map(fn (array $r): array => [$title, $r['name'], ...$figure($r)], $rows);

        return [
            [
                'title' => __('ui.report_overview'),
                'head' => ['', ''],
                'rows' => [
                    ...array_map(null, array_keys($this->about), array_values($this->about)),
                    [__('ui.report_sealed'), $s['total']],
                    [__('ui.report_on_time'), $s['on_time']],
                    [__('ui.report_breached'), $s['breached']],
                    [__('ui.report_owner_person'), $s['personal_breaches']],
                    [__('ui.report_owner_handover'), $s['handover_breaches']],
                    [__('ui.report_owner_dispatch'), $s['dispatch_delays']],
                    [__('ui.report_compliance').' (%)', $s['compliance']],
                    [__('ui.employee_sla_goal').' (%)', $s['target']],
                    [__('ui.report_response_breached'), $s['response_breached']],
                    [__('ui.report_avg_resolution'), $time($s['avg_resolution_minutes'])],
                    [__('ui.report_holds'), __('ui.report_holds_value', ['count' => $s['holds'], 'time' => $time($s['hold_minutes'])])],
                    [__('ui.report_reopened'), $s['reopened']],
                    [__('ui.report_rejections'), $s['rejections']],
                    [__('ui.report_satisfaction').' (1–5)', $s['satisfaction']],
                    [__('ui.report_exempted'), $s['exempted']],
                ],
            ],
            [
                'title' => __('ui.teams'),
                'head' => [__('ui.team'), __('ui.ticket_type'), ...$figures, __('ui.report_owner_person'), __('ui.report_owner_handover'), __('ui.report_owner_dispatch'), __('ui.report_response_breached'), __('ui.report_avg_resolution'), __('ui.report_holds'), __('ui.report_reopened'), __('ui.report_satisfaction'), __('ui.report_exempted')],
                'rows' => array_map(fn (array $r): array => [
                    $r['name'], $r['type'], ...$figure($r), $r['personal_breaches'], $r['handover_breaches'], $r['dispatch_delays'],
                    $r['response_breached'], $time($r['avg_resolution_minutes']), $r['holds'], $r['reopened'], $r['satisfaction'], $r['exempted'],
                ], $this->report['teams']),
            ],
            [
                'title' => __('ui.report_people'),
                'head' => [__('ui.name'), __('ui.company'), __('ui.report_sealed'), __('ui.report_on_time'), __('ui.report_personal_breaches'), __('ui.report_performance').' (%)', __('ui.report_resolved'), __('ui.report_avg_own_time'), __('ui.report_holds'), __('ui.report_reopened'), __('ui.report_rejections'), __('ui.report_satisfaction')],
                'rows' => array_map(fn (array $r): array => [
                    $r['name'], $r['company'], $r['total'], $r['on_time'], $r['personal_breaches'], $r['compliance'], $r['resolved'],
                    $time($r['avg_resolution_minutes']), $r['holds'], $r['reopened'], $r['rejections'], $r['satisfaction'],
                ], $this->report['people']),
            ],
            [
                'title' => __('ui.report_late_list'),
                'head' => [__('ui.ticket_no'), __('ui.request_title'), __('ui.team'), __('ui.priority'), __('ui.status'), __('ui.report_late_by'), __('ui.report_late_owner')],
                'rows' => array_map(fn (array $r): array => [
                    $r['ticket_no'], $r['title'], $r['team'], $r['priority']->getLabel(), $r['status']?->getLabel(),
                    $time($r['overdue_minutes']), $r['people'] !== [] ? implode(', ', $r['people']) : $r['attribution']->getLabel(),
                ], $this->report['late']),
            ],
            [
                'title' => __('ui.report_split'),
                'head' => ['', __('ui.name'), ...$figures],
                'rows' => [
                    ...$split(__('ui.report_by_type'), $this->report['types']),
                    ...$split(__('ui.report_by_priority'), $this->report['priorities']),
                    ...$split(__('ui.report_by_category'), $this->report['categories']),
                    ...array_map(fn (array $r): array => [__('ui.company'), $r['name'], $r['total'], $r['on_time'], $r['personal_breaches'], $r['compliance']], $this->report['companies']),
                ],
            ],
        ];
    }
}
