<?php

namespace App\Filament\Resources\TeamTicketResource\Pages;

use App\Enums\ExemptionReasonEnum;
use App\Enums\ExemptionStatusEnum;
use App\Enums\LocationRequirementEnum;
use App\Enums\RejectionReasonEnum;
use App\Enums\TaskStatusEnum;
use App\Exceptions\TicketWorkflowException;
use App\Filament\Resources\TeamResource;
use App\Filament\Resources\TeamTicketResource;
use App\Models\Employee;
use App\Models\HoldReason;
use App\Models\SlaExemption;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketApproval;
use App\Models\TicketHold;
use App\Models\TicketSlaCycle;
use App\Models\TicketStatusHistory;
use App\Services\ApprovalService;
use App\Services\DelegationService;
use App\Services\SlaExemptionService;
use App\Services\TicketActionRules;
use App\Services\TicketCommentService;
use App\Services\TicketViews;
use App\Services\TicketWorkflowService;
use App\Services\WorkCalendarService;
use App\Services\WorkingTimeCalculator;
use App\Support\AreaOptions;
use App\Support\RequesterManagers;
use App\Support\RichText;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Detail page of a team ticket. Every button calls TicketWorkflowService,
 * which re-checks the rule server-side; visibility here is only UX.
 */
class ViewTeamTicket extends ViewRecord
{
    protected static string $resource = TeamTicketResource::class;

    public function getTitle(): string
    {
        return $this->record->ticket_no;
    }

    /**
     * Opening the page counts as a visit ("Görüntüleyenler"); Livewire
     * updates on the open page do not.
     */
    public function mount(int|string $record): void
    {
        parent::mount($record);

        if (auth()->user() !== null) {
            app(TicketViews::class)->record($this->ticket(), auth()->user());
        }
    }

    /**
     * The open page follows the request (RequestNews asks for a redraw when
     * something changed), so whoever may no longer see it leaves the page.
     */
    public function hydrate(): void
    {
        if (static::getResource()::canView($this->ticket())
            && static::getResource()::getEloquentQuery()->whereKey($this->ticket()->id)->exists()) {
            return;
        }

        Notification::make()->title(__('ui.request_no_longer_visible'))->warning()->send();
        $this->redirect(static::getResource()::getUrl('index'));
    }

    /**
     * Draws the page again with what others added; called by the script in
     * filament.partials.request-news.
     */
    public function refreshRequest(): void {}

    /**
     * Keeps the open page up to date and brings notices to their note.
     */
    public function getFooter(): ?View
    {
        return view('filament.partials.request-news', ['ticketId' => $this->ticket()->id, 'pageId' => $this->getId()]);
    }

    private function workflow(): TicketWorkflowService
    {
        return app(TicketWorkflowService::class);
    }

    private function ticket(): Ticket
    {
        return $this->record;
    }

    private function cycle(): ?TicketSlaCycle
    {
        return $this->ticket()->currentCycle()->with('workCalendar', 'breachEmployee')->first();
    }

    /**
     * The same rule the mobile API uses (TicketActionRules).
     */
    /**
     * "Yöneticimi de ekle": only for the requester, only managers not on
     * the request yet.
     *
     * @return array{reachable: Collection<int, Employee>, unreachable: Collection<int, Employee>}
     */
    private function managersToAdd(): array
    {
        $ticket = $this->ticket();
        $none = ['reachable' => collect(), 'unreachable' => collect()];

        if ((int) $ticket->created_by !== (int) auth()->id()) {
            return $none;
        }

        $present = $ticket->watchers()->get()->map(fn (Employee $employee): string => $employee->personKey())->all();
        $managers = RequesterManagers::for(auth()->user());

        return [
            'reachable' => $managers['reachable']->reject(fn (Employee $employee): bool => in_array($employee->personKey(), $present, true))->values(),
            'unreachable' => $managers['unreachable'],
        ];
    }

    /**
     * Who the waiting level is for, by name ("ONUR BOZKURT").
     */
    private function pendingApproverNames(Ticket $ticket): string
    {
        $approval = $ticket->approvals()->where('status', TicketApproval::PENDING)->with('candidates.employee', 'candidates.user')->first();

        return $approval?->candidates->map(fn ($candidate): ?string => $candidate->employee?->name ?? $candidate->user?->name)->filter()->implode(', ')
            ?: __('ui.approval_admins');
    }

    /**
     * Approval levels for the panel: who decided or may decide, and when.
     *
     * @return array<int, array{level: int, status: string, label: string, tone: string, who: string, at: ?string, note: ?string}>
     */
    private function approvalRows(Ticket $ticket): array
    {
        $rows = $ticket->approvals()->with(['candidates.employee', 'candidates.user', 'decidedBy', 'onBehalfOf'])->get()
            ->map(function (TicketApproval $approval): array {
                $candidates = $approval->candidates->map(fn ($candidate): ?string => $candidate->employee?->name ?? $candidate->user?->name)->filter()->implode(', ');
                $decider = $approval->decidedBy?->employee?->name ?? $approval->decidedBy?->name;

                return [
                    'level' => $approval->level,
                    'status' => $approval->status,
                    'label' => __('ui.approval_status_'.$approval->status),
                    'tone' => match ($approval->status) {
                        TicketApproval::APPROVED => 'success',
                        TicketApproval::DECLINED => 'danger',
                        TicketApproval::PENDING => 'warning',
                        default => 'gray',
                    },
                    'who' => match (true) {
                        $approval->isPending() || $decider === null => __('ui.approval_candidates', ['names' => $candidates ?: __('ui.approval_admins')]),
                        $approval->overridden => $decider.' · '.__('ui.approval_overridden').' ('.__('ui.approval_candidates', ['names' => $candidates]).')',
                        default => $decider.($approval->onBehalfOf ? ' ('.__('ui.history_on_behalf_short', ['for' => $approval->onBehalfOf->name]).')' : ''),
                    },
                    'at' => $approval->decided_at?->translatedFormat('d M Y H:i'),
                    'note' => $approval->note,
                ];
            })
            ->all();

        // Levels still to come.
        for ($level = count($rows) + 1; $level <= $ticket->approval_levels; $level++) {
            $rows[] = ['level' => $level, 'status' => 'later', 'label' => __('ui.approval_status_later'), 'tone' => 'gray', 'who' => '—', 'at' => null, 'note' => null];
        }

        return $rows;
    }

    /**
     * What holding means, said before it is done; after a breach also that
     * holding does not lift it.
     */
    /**
     * The reason's own hint; otherwise the general one (for a reason that
     * waits for the requester: their answer puts the request back).
     */
    private function holdNoteHint(?string $code): string
    {
        $reason = filled($code) ? HoldReason::query()->where('code', $code)->first() : null;

        return match (true) {
            filled($reason?->note_hint) => $reason->note_hint,
            (bool) $reason?->waits_for_requester => __('ui.hold_requester_note_help'),
            default => __('ui.hold_note_help'),
        };
    }

    private function holdRules(): string
    {
        $ticket = $this->ticket();
        $alert = (int) ($ticket->team?->hold_alert_minutes ?? 0);
        $rules = $alert > 0
            ? __('ui.hold_rules', ['hours' => rtrim(rtrim(number_format($alert / 60, 1, ',', ''), '0'), ',')])
            : __('ui.hold_rules_no_alert');
        $cycle = $ticket->currentCycle;

        return $cycle && ($cycle->resolution_breached || $cycle->resolution_due_at?->isPast())
            ? $rules.' '.__('ui.hold_after_breach_note')
            : $rules;
    }

    private function allows(string $action): bool
    {
        return app(TicketActionRules::class)->allows($action, $this->ticket(), auth()->user());
    }

    /**
     * Run a workflow step, report the outcome and reload the record.
     */
    private function run(callable $step, string $successTitle): void
    {
        try {
            $this->record = $step($this->workflow(), auth()->user());
            Notification::make()->title($successTitle)->success()->send();
        } catch (TicketWorkflowException $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();
        }

        $this->record = $this->record->fresh();
    }

    /**
     * The requester answers the hold: the answer goes under the question
     * and the request goes on.
     */
    public function answerHoldAction(): Action
    {
        $ticket = $this->ticket();

        return Action::make('answerHold')
            ->label(__('ui.hold_answer'))
            ->icon('heroicon-o-chat-bubble-left-ellipsis')
            ->color('warning')
            ->visible(fn (): bool => auth()->user() !== null && app(TicketCommentService::class)->mayAnswerHold($this->ticket(), auth()->user()))
            ->modalHeading(__('ui.hold_answer_heading'))
            // The question as the assignee wrote it.
            ->modalDescription(fn (): ?string => TicketHold::query()->where('ticket_id', $this->ticket()->id)->open()->latest('id')->value('note'))
            ->modalSubmitActionLabel(__('ui.hold_answer'))
            ->form([
                $this->reasonField('note')
                    ->label(__('ui.hold_answer'))
                    ->helperText(__('ui.hold_answer_help')),
            ])
            ->action(function (array $data): void {
                $hold = $this->ticket()->currentHoldEntry();
                $this->run(function ($wf, $user) use ($data, $hold) {
                    app(TicketCommentService::class)->addComment($this->ticket(), $user, $data['note'], $hold?->id);

                    return $this->ticket()->fresh();
                }, __('ui.action_done'));
            });
    }

    /**
     * "Yanıtla" under a note in "Hareketler" (mounted with the row's id).
     */
    public function replyNoteAction(): Action
    {
        return Action::make('replyNote')
            ->label(__('ui.note_reply'))
            ->modalHeading(__('ui.note_reply_heading'))
            ->modalDescription(fn (array $arguments): ?string => $this->historyRow($arguments)?->note)
            ->visible(fn (array $arguments): bool => ($row = $this->historyRow($arguments)) !== null
                && auth()->user() !== null && app(TicketCommentService::class)->mayReply($row, auth()->user()))
            ->form([$this->reasonField('note')])
            ->action(function (array $data, array $arguments): void {
                $this->run(function ($wf, $user) use ($data, $arguments) {
                    app(TicketCommentService::class)->addComment($this->ticket(), $user, $data['note'], (int) ($arguments['history'] ?? 0));

                    return $this->ticket()->fresh();
                }, __('ui.action_done'));
            });
    }

    /**
     * "Düzenle" on one's own note, for a short while.
     */
    public function editNoteAction(): Action
    {
        return Action::make('editNote')
            ->label(__('ui.note_edit'))
            ->modalHeading(__('ui.note_edit_heading'))
            ->visible(fn (array $arguments): bool => ($row = $this->historyRow($arguments)) !== null
                && auth()->user() !== null && app(TicketCommentService::class)->mayEdit($row, auth()->user()))
            ->fillForm(fn (array $arguments): array => ['note' => $this->historyRow($arguments)?->note])
            ->form([$this->reasonField('note')->helperText(__('ui.note_edit_help'))])
            ->action(function (array $data, array $arguments): void {
                $this->run(function ($wf, $user) use ($data, $arguments) {
                    $row = $this->historyRow($arguments) ?? throw TicketWorkflowException::noteNotEditable();
                    app(TicketCommentService::class)->editNote($row, $user, $data['note']);

                    return $this->ticket()->fresh();
                }, __('ui.action_done'));
            });
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function historyRow(array $arguments): ?TicketStatusHistory
    {
        return TicketStatusHistory::query()
            ->where('ticket_id', $this->ticket()->id)
            ->find((int) ($arguments['history'] ?? 0));
    }

    private function reasonField(string $name = 'reason', bool $required = true): Forms\Components\Textarea
    {
        return Forms\Components\Textarea::make($name)
            ->label(__('ui.note'))
            ->rows(3)
            ->required($required);
    }

    /**
     * Only what this team and request type ask for.
     *
     * @return array<int, Forms\Components\Component>
     */
    private function resolveForm(Ticket $ticket): array
    {
        $topics = $ticket->team?->topics()->active()->pluck('name', 'id')->all() ?? [];
        $location = $ticket->ticketType?->resolve_location_requirement ?? LocationRequirementEnum::Hidden;
        $required = $location === LocationRequirementEnum::Required;

        return array_values(array_filter([
            $topics === [] ? null : Forms\Components\Select::make('topic_id')
                ->label(__('ui.team_topic'))
                ->helperText(__('ui.resolve_topic_help'))
                ->options($topics)
                ->in(array_keys($topics))
                ->searchable()
                ->required(),

            $location === LocationRequirementEnum::Hidden ? null : Forms\Components\Select::make('area_id')
                ->label(__('ui.area'))
                ->options(fn (): array => AreaOptions::grouped(
                    $ticket->createdBy?->employee?->company_id ?? $ticket->area?->company_id,
                    array_filter([$ticket->area_id]),
                ))
                ->searchable()
                ->live()
                ->afterStateUpdated(fn (Forms\Set $set) => $set('sub_area_id', null))
                ->required($required),

            $location === LocationRequirementEnum::Hidden ? null : Forms\Components\Select::make('sub_area_id')
                ->label(__('ui.sub_area'))
                ->options(fn (Forms\Get $get): array => TeamTicketResource::subAreaOptions($get('area_id')))
                ->searchable()
                ->required(fn (Forms\Get $get): bool => $required && TeamTicketResource::subAreaOptions($get('area_id')) !== []),

            $this->reasonField('note')->label(__('ui.resolution_notes')),
        ]));
    }

    protected function getHeaderActions(): array
    {
        $ticket = $this->ticket();

        return [
            // "Sizden bilgi bekleniyor": the requester's answer is the first
            // thing on the page (also in the summary card and a bar that
            // stays in view).
            $this->answerHoldAction(),

            Action::make('selfAssign')
                ->label(__('ui.action_self_assign'))
                ->icon('heroicon-o-hand-raised')
                ->color('primary')
                ->visible(fn (): bool => $this->allows(TicketActionRules::SELF_ASSIGN))
                ->requiresConfirmation()
                ->modalDescription(__('ui.self_assign_confirm'))
                ->action(fn () => $this->run(fn ($wf, $user) => $wf->selfAssign($ticket, $user), __('ui.action_done'))),

            Action::make('assign')
                ->label(fn (): string => $ticket->employee_id ? __('ui.action_reassign') : __('ui.action_assign'))
                ->icon('heroicon-o-user-plus')
                ->color('warning')
                ->visible(fn (): bool => $this->allows(TicketActionRules::ASSIGN))
                ->form([
                    Forms\Components\Select::make('employee_id')
                        ->label(__('ui.assigned_employee'))
                        ->options(fn (): array => $this->assignableEmployees())
                        ->required()
                        ->searchable(),
                    $this->reasonField('note', required: false),
                ])
                ->action(fn (array $data) => $this->run(
                    fn ($wf, $user) => $wf->assign($ticket, Employee::findOrFail($data['employee_id']), $user, $data['note'] ?? null),
                    __('ui.action_done'),
                )),

            Action::make('startWork')
                ->label(__('ui.action_start_work'))
                ->icon('heroicon-o-play')
                ->color('primary')
                ->visible(fn (): bool => $this->allows(TicketActionRules::START_WORK))
                ->requiresConfirmation()
                ->action(fn () => $this->run(fn ($wf, $user) => $wf->startWork($ticket, $user), __('ui.action_done'))),

            Action::make('hold')
                ->label(__('ui.action_hold'))
                ->icon('heroicon-o-pause')
                ->color('gray')
                ->visible(fn (): bool => $this->allows(TicketActionRules::HOLD))
                ->modalDescription(fn (): string => $this->holdRules())
                ->form([
                    Forms\Components\Select::make('reason')
                        ->label(__('ui.hold_reason'))
                        ->options(fn (): array => HoldReason::query()->active()->ordered()->pluck('name', 'code')->all())
                        ->live()
                        ->required(),
                    $this->reasonField('note')
                        ->helperText(fn (Forms\Get $get): string => $this->holdNoteHint($get('reason'))),
                ])
                ->action(fn (array $data) => $this->run(
                    fn ($wf, $user) => $wf->hold($ticket, $user, (string) $data['reason'], $data['note'] ?? null),
                    __('ui.action_done'),
                )),

            Action::make('resume')
                ->label(__('ui.action_resume'))
                ->icon('heroicon-o-play-pause')
                ->color('primary')
                ->visible(fn (): bool => $this->allows(TicketActionRules::RESUME))
                ->requiresConfirmation()
                ->action(fn () => $this->run(fn ($wf, $user) => $wf->resume($ticket, $user), __('ui.action_done'))),

            Action::make('resolve')
                ->label(__('ui.action_resolve'))
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->visible(fn (): bool => $this->allows(TicketActionRules::RESOLVE))
                ->fillForm(fn (): array => [
                    'topic_id' => $ticket->topic_id,
                    'area_id' => $ticket->area_id,
                    'sub_area_id' => $ticket->sub_area_id,
                ])
                ->form(fn (): array => $this->resolveForm($ticket))
                ->action(fn (array $data) => $this->run(fn ($wf, $user) => $wf->resolve(
                    $ticket,
                    $user,
                    $data['note'],
                    filled($data['topic_id'] ?? null) ? (int) $data['topic_id'] : null,
                    array_intersect_key($data, array_flip(['area_id', 'sub_area_id'])),
                ), __('ui.action_done'))),

            Action::make('confirm')
                ->label(__('ui.action_confirm'))
                ->icon('heroicon-o-hand-thumb-up')
                ->color('success')
                ->visible(fn (): bool => $this->allows(TicketActionRules::CONFIRM))
                ->modalDescription(__('ui.action_confirm_description'))
                ->form([
                    Forms\Components\ToggleButtons::make('satisfaction')
                        ->label(__('ui.satisfaction_question'))
                        ->options([1 => '1', 2 => '2', 3 => '3', 4 => '4', 5 => '5'])
                        ->inline()
                        ->live()
                        ->helperText(__('ui.satisfaction_help')),
                    Forms\Components\Textarea::make('comment')
                        ->label(__('ui.satisfaction_comment'))
                        ->rows(2)
                        ->required(fn (Forms\Get $get): bool => filled($get('satisfaction')) && (int) $get('satisfaction') <= 2),
                ])
                ->action(fn (array $data) => $this->run(
                    fn ($wf, $user) => $wf->confirm(
                        $ticket,
                        $user,
                        filled($data['satisfaction'] ?? null) ? (int) $data['satisfaction'] : null,
                        $data['comment'] ?? null,
                    ),
                    __('ui.action_done'),
                )),

            Action::make('rejectResolution')
                ->label(__('ui.action_reject_resolution'))
                ->icon('heroicon-o-hand-thumb-down')
                ->color('danger')
                ->visible(fn (): bool => $this->allows(TicketActionRules::REJECT_RESOLUTION))
                ->form([$this->reasonField()])
                ->action(fn (array $data) => $this->run(fn ($wf, $user) => $wf->rejectResolution($ticket, $user, $data['reason']), __('ui.action_done'))),

            Action::make('reopen')
                ->label(__('ui.action_reopen'))
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('warning')
                ->visible(fn (): bool => $this->allows(TicketActionRules::REOPEN))
                ->form([$this->reasonField()])
                ->action(fn (array $data) => $this->run(fn ($wf, $user) => $wf->reopen($ticket, $user, $data['reason']), __('ui.action_done'))),

            Action::make('approve')
                ->label(__('ui.action_approve'))
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->visible(fn (): bool => $this->allows(TicketActionRules::APPROVE))
                ->modalHeading(__('ui.action_approve'))
                ->modalDescription(__('ui.approve_help'))
                ->form([
                    $this->reasonField('note', required: false)->label(__('ui.note')),
                    Forms\Components\Toggle::make('escalate')
                        ->label(__('ui.approve_escalate'))
                        ->helperText(__('ui.approve_escalate_help'))
                        ->visible(fn (): bool => $ticket->approval_levels < 2),
                ])
                ->action(fn (array $data) => $this->run(
                    fn ($wf, $user) => app(ApprovalService::class)->approve($ticket, $user, $data['note'] ?? null, (bool) ($data['escalate'] ?? false)),
                    __('ui.approved_done'),
                )),

            Action::make('declineApproval')
                ->label(__('ui.action_decline_approval'))
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->visible(fn (): bool => $this->allows(TicketActionRules::DECLINE_APPROVAL))
                ->modalHeading(__('ui.action_decline_approval'))
                ->modalDescription(__('ui.decline_approval_help'))
                ->form([$this->reasonField()])
                ->action(fn (array $data) => $this->run(
                    fn ($wf, $user) => app(ApprovalService::class)->decline($ticket, $user, $data['reason']),
                    __('ui.action_done'),
                )),

            Action::make('overrideApproval')
                ->label(__('ui.action_override_approval'))
                ->icon('heroicon-o-shield-exclamation')
                ->color('warning')
                ->visible(fn (): bool => $this->allows(TicketActionRules::OVERRIDE_APPROVAL))
                ->modalHeading(__('ui.action_override_approval'))
                ->modalDescription(__('ui.override_approval_help'))
                ->form([
                    Forms\Components\Radio::make('decision')
                        ->label(__('ui.override_decision'))
                        ->options(['approve' => __('ui.action_approve'), 'decline' => __('ui.action_decline_approval')])
                        ->required()
                        ->live(),
                    $this->reasonField()
                        ->label(__('ui.override_reason'))
                        ->helperText(fn (): string => __('ui.override_reason_help', ['names' => $this->pendingApproverNames($ticket)])),
                    Forms\Components\Toggle::make('escalate')
                        ->label(__('ui.approve_escalate'))
                        ->helperText(__('ui.approve_escalate_help'))
                        ->visible(fn (Forms\Get $get): bool => $get('decision') === 'approve' && $ticket->approval_levels < 2),
                ])
                ->action(fn (array $data) => $this->run(
                    fn ($wf, $user) => $data['decision'] === 'approve'
                        ? app(ApprovalService::class)->approve($ticket, $user, $data['reason'], (bool) ($data['escalate'] ?? false), override: true)
                        : app(ApprovalService::class)->decline($ticket, $user, $data['reason'], override: true),
                    __('ui.action_done'),
                )),

            Action::make('addComment')
                ->label(__('ui.add_note'))
                ->icon('heroicon-o-chat-bubble-left')
                ->color('gray')
                ->visible(fn (): bool => $this->allows(TicketActionRules::COMMENT))
                ->form([$this->reasonField('note')
                    // The requester asked for information: a note is not the answer.
                    ->helperText(fn (): ?string => auth()->user() !== null && app(TicketCommentService::class)->mayAnswerHold($this->ticket(), auth()->user())
                        ? __('ui.note_while_held_help') : null)])
                ->action(function (array $data) use ($ticket): void {
                    app(TicketCommentService::class)->addComment($ticket, auth()->user(), $data['note']);
                    Notification::make()->title(__('ui.action_done'))->success()->send();
                }),

            Action::make('addWatchers')
                ->label(__('ui.add_watchers'))
                ->icon('heroicon-o-user-plus')
                ->color('gray')
                ->visible(fn (): bool => $this->allows(TicketActionRules::ADD_WATCHERS))
                ->modalHeading(__('ui.add_watchers_heading'))
                ->modalDescription(__('ui.add_watchers_help'))
                ->form([
                    Forms\Components\Select::make('watchers')
                        ->label(__('ui.watchers'))
                        ->multiple()
                        ->searchable()
                        ->getSearchResultsUsing(fn (string $search): array => TeamTicketResource::watcherCandidates()
                            ->whereKeyNot($ticket->watchers()->pluck('employees.id')->all())
                            ->where(fn ($query) => $query->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"))
                            ->limit(30)
                            ->get()
                            ->mapWithKeys(fn (Employee $employee): array => [$employee->id => TeamResource::employeeLabel($employee)])
                            ->all())
                        ->getOptionLabelsUsing(fn (array $values): array => Employee::with('company')->whereKey($values)->get()
                            ->mapWithKeys(fn (Employee $employee): array => [$employee->id => TeamResource::employeeLabel($employee)])
                            ->all())
                        ->required(fn (Forms\Get $get): bool => ! $get('add_my_manager')),
                    Forms\Components\Checkbox::make('add_my_manager')
                        ->label(__('ui.add_my_manager'))
                        ->live()
                        ->helperText(fn (): string => TeamTicketResource::notifyManagerHint($this->managersToAdd()))
                        ->visible(fn (): bool => $this->managersToAdd()['reachable']->isNotEmpty()),
                ])
                ->action(fn (array $data) => $this->run(
                    fn ($wf, $user) => tap($ticket, fn () => $wf->addWatchers($ticket, $user, [
                        ...($data['watchers'] ?? []),
                        ...(! empty($data['add_my_manager']) ? $this->managersToAdd()['reachable']->pluck('id')->all() : []),
                    ])),
                    __('ui.watchers_added'),
                )),

            ActionGroup::make([
                Action::make('release')
                    ->label(__('ui.action_release'))
                    ->icon('heroicon-o-arrow-uturn-down')
                    ->visible(fn (): bool => $this->allows(TicketActionRules::RELEASE))
                    ->modalHeading(__('ui.action_release'))
                    ->modalDescription(fn (): string => $this->workflow()->isAssignee($ticket, auth()->user())
                        ? __('ui.release_help_own')
                        : __('ui.release_help_other', ['name' => $ticket->employee?->name ?? '—']))
                    ->form([$this->reasonField()])
                    ->action(fn (array $data) => $this->run(fn ($wf, $user) => $wf->release($ticket, $user, $data['reason']), __('ui.action_done'))),

                Action::make('removeWatcher')
                    ->label(__('ui.remove_watcher'))
                    ->icon('heroicon-o-user-minus')
                    ->visible(fn (): bool => $this->allows(TicketActionRules::REMOVE_WATCHER))
                    ->modalHeading(__('ui.remove_watcher_heading'))
                    ->modalDescription(__('ui.remove_watcher_help'))
                    ->form([
                        Forms\Components\Select::make('employee_id')
                            ->label(__('ui.watchers'))
                            // Only those this person may take off (whoever holds it: their own).
                            ->options(fn (): array => $this->workflow()->removableWatchers($this->ticket(), auth()->user())
                                ->mapWithKeys(fn (Employee $employee): array => [$employee->id => TeamResource::employeeLabel($employee)])
                                ->all())
                            ->required(),
                    ])
                    ->action(fn (array $data) => $this->run(
                        fn ($wf, $user) => tap($ticket, fn () => $wf->removeWatcher($ticket, $user, (int) $data['employee_id'])),
                        __('ui.watcher_removed'),
                    )),

                Action::make('transfer')
                    ->label(__('ui.action_transfer'))
                    ->icon('heroicon-o-arrows-right-left')
                    ->visible(fn (): bool => $this->allows(TicketActionRules::TRANSFER))
                    ->form([
                        Forms\Components\Select::make('team_id')
                            ->label(__('ui.team'))
                            ->options(fn (): array => app(TicketActionRules::class)->transferTeams($ticket)
                                ->mapWithKeys(fn (Team $team): array => [$team->id => "{$team->name} ({$team->ticketType->name})"])
                                ->all())
                            ->required()
                            ->searchable(),
                        $this->reasonField(),
                    ])
                    ->action(function (array $data) use ($ticket): void {
                        $this->run(
                            fn ($wf, $user) => $wf->transfer($ticket, Team::findOrFail($data['team_id']), $user, $data['reason']),
                            __('ui.action_done'),
                        );

                        // The old supervisor usually loses sight of the request
                        // with the transfer, so go back to the list.
                        if ((int) $this->record->team_id === (int) $data['team_id']) {
                            $this->redirect(TeamTicketResource::getUrl('index'));
                        }
                    }),

                Action::make('reject')
                    ->label(__('ui.action_reject'))
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    ->visible(fn (): bool => $this->allows(TicketActionRules::REJECT))
                    ->form([
                        Forms\Components\Select::make('reason')
                            ->label(__('ui.rejection_reason'))
                            ->options(RejectionReasonEnum::class)
                            ->required(),
                        $this->reasonField('note', required: false),
                    ])
                    ->action(fn (array $data) => $this->run(
                        fn ($wf, $user) => $wf->reject($ticket, $user, RejectionReasonEnum::from($data['reason']), $data['note'] ?? null),
                        __('ui.action_done'),
                    )),

                Action::make('requestExemption')
                    ->label(__('ui.exemption_request'))
                    ->icon('heroicon-o-scale')
                    ->visible(fn (): bool => $this->allows(TicketActionRules::REQUEST_EXEMPTION))
                    ->form([
                        Forms\Components\Select::make('reason')
                            ->label(__('ui.exemption_reason'))
                            ->options(ExemptionReasonEnum::class)
                            ->required(),
                        $this->reasonField('note')->helperText(__('ui.exemption_note_help')),
                    ])
                    ->action(function (array $data): void {
                        try {
                            app(SlaExemptionService::class)->request($this->cycle(), auth()->user(), ExemptionReasonEnum::from($data['reason']), $data['note']);
                            Notification::make()->title(__('ui.exemption_requested'))->success()->send();
                        } catch (TicketWorkflowException $exception) {
                            Notification::make()->title($exception->getMessage())->danger()->send();
                        }
                    }),

                Action::make('cancel')
                    ->label(__('ui.action_cancel'))
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (): bool => $this->allows(TicketActionRules::CANCEL))
                    ->form([$this->reasonField()])
                    ->action(fn (array $data) => $this->run(fn ($wf, $user) => $wf->cancel($ticket, $user, $data['reason']), __('ui.action_done'))),
            ])
                ->label(__('ui.more_actions'))
                ->icon('heroicon-o-ellipsis-vertical')
                ->button()
                ->color('gray'),
        ];
    }

    /**
     * Supervisor + members of the ticket's team, active, labelled with company.
     *
     * @return array<int, string>
     */
    private function assignableEmployees(): array
    {
        return app(TicketActionRules::class)->assignableEmployees($this->ticket())
            ->mapWithKeys(fn (Employee $employee): array => [$employee->id => TicketActionRules::assigneeLabel($employee)])
            ->all();
    }

    // ── Infolist ────────────────────────────────────────────────────────

    public function infolist(Infolist $infolist): Infolist
    {
        $ticket = $this->ticket()->loadMissing([
            'ticketType', 'team.supervisor.company', 'employee.company', 'createdBy', 'area', 'subArea',
        ]);
        $cycle = $this->cycle();

        $media = $ticket->getMedia('task_attachments');

        return $infolist
            ->record($ticket)
            ->columns(['default' => 1, 'lg' => 3])
            ->schema([
                // What everybody looks for first: what, where it stands, who has it, time left.
                Infolists\Components\ViewEntry::make('summary')
                    ->hiddenLabel()
                    ->columnSpanFull()
                    ->view('filament.partials.team-ticket-summary', ['summary' => $this->summary($ticket, $cycle)]),

                Infolists\Components\Group::make([
                    Infolists\Components\Section::make(__('ui.request'))
                        ->icon('heroicon-o-inbox-stack')
                        ->columns(['default' => 1, 'sm' => 3])
                        ->schema([
                            // Framed and larger: this is what everybody reads first.
                            // Inline styles because Filament's prebuilt CSS does not
                            // scan custom classes (see app/Filament/CLAUDE.md).
                            Infolists\Components\TextEntry::make('description')
                                ->label(__('ui.description'))
                                ->state(new HtmlString(
                                    '<style>.rq-text ul{list-style:disc;padding-left:1.4em}.rq-text ol{list-style:decimal;padding-left:1.4em}.rq-text a{color:#2563eb;text-decoration:underline}.rq-text h2,.rq-text h3{font-weight:700;font-size:1.1em}.rq-text blockquote{border-left:3px solid rgba(148,163,184,.6);padding-left:10px}.rq-text p+p,.rq-text ul,.rq-text ol{margin-top:.5em}</style>'
                                    .'<div class="rq-text" style="overflow-wrap:anywhere;font-size:1rem;line-height:1.7;padding:16px 18px;border-radius:12px;background:rgba(148,163,184,.08);">'
                                    .RichText::render($ticket->description)
                                    .'</div>'
                                ))
                                ->columnSpanFull(),
                            // A view, not a text entry: a text entry shrinks to its
                            // content, so the tiles could not share the row.
                            Infolists\Components\ViewEntry::make('custom_fields_view')
                                ->label(__('ui.form_fields'))
                                ->view('filament.partials.team-ticket-fields', ['html' => $this->customFieldsHtml($ticket)])
                                ->visible(collect($ticket->custom_fields ?? [])->filter(fn ($value): bool => $value !== null && $value !== '')->isNotEmpty())
                                ->columnSpanFull(),
                            Infolists\Components\TextEntry::make('location')
                                ->label(__('ui.location'))
                                ->icon('heroicon-o-map-pin')
                                ->state(collect([$ticket->area?->name, $ticket->subArea?->name])->filter()->implode(' / ') ?: null)
                                ->visible($ticket->area_id !== null || $ticket->sub_area_id !== null),
                            Infolists\Components\TextEntry::make('topic.name')
                                ->label(__('ui.team_topic'))
                                ->badge()
                                ->visible($ticket->topic_id !== null),
                            Infolists\Components\TextEntry::make('hold_reason')
                                ->label(__('ui.hold_reason'))
                                ->formatStateUsing(fn (?string $state): ?string => HoldReason::labelFor($state))
                                ->visible($ticket->status === TaskStatusEnum::ON_HOLD)
                                ->badge()
                                ->color('gray'),
                            Infolists\Components\TextEntry::make('resolution_notes')
                                ->label(__('ui.resolution_notes'))
                                ->state($ticket->currentResolutionNote())
                                ->visible($ticket->currentResolutionNote() !== null)
                                ->columnSpanFull(),
                            // Earlier answers are not lost: they are in "Hareketler".
                            Infolists\Components\TextEntry::make('earlier_resolutions')
                                ->hiddenLabel()
                                ->state(fn (): HtmlString => new HtmlString('<a href="#'.Ticket::SECTION_ACTIVITY.'" style="font-size:.85rem;color:#2563eb;">'
                                    .e(__('ui.earlier_resolutions', ['count' => $this->resolutionCount($ticket)])).' →</a>'))
                                ->visible(fn (): bool => $this->resolutionCount($ticket) > ($ticket->currentResolutionNote() !== null ? 1 : 0))
                                ->columnSpanFull(),
                        ]),

                    Infolists\Components\Section::make(__('ui.approval_section'))
                        ->id(Ticket::SECTION_APPROVAL)
                        ->icon('heroicon-o-shield-check')
                        ->visible($ticket->approval_levels > 0)
                        ->schema([
                            Infolists\Components\ViewEntry::make('approvals')
                                ->hiddenLabel()
                                ->view('filament.partials.team-ticket-approvals', ['rows' => $this->approvalRows($ticket)]),
                        ]),

                    Infolists\Components\Section::make(__('ui.attachments_count', ['count' => $media->count()]))
                        ->icon('heroicon-o-paper-clip')
                        ->collapsible()
                        ->visible($media->isNotEmpty())
                        ->schema([
                            Infolists\Components\ViewEntry::make('attachments')
                                ->hiddenLabel()
                                ->view('filament.partials.team-ticket-attachments', [
                                    'media' => $media,
                                    'urlFor' => fn (Media $media): string => route('attachments.show', ['media' => $media->id]),
                                ]),
                        ]),

                    Infolists\Components\Section::make(__('ui.history_activity'))
                        ->id(Ticket::SECTION_ACTIVITY)
                        ->icon('heroicon-o-chat-bubble-left-right')
                        ->collapsible()
                        ->schema([
                            Infolists\Components\ViewEntry::make('timeline')
                                ->hiddenLabel()
                                ->view('filament.partials.team-ticket-timeline', [
                                    'items' => $this->historyItems($ticket),
                                ]),
                        ]),
                ])->columnSpan(['default' => 1, 'lg' => 2]),

                Infolists\Components\Group::make([
                    Infolists\Components\Section::make(__('ui.people'))
                        ->icon('heroicon-o-users')
                        ->schema([
                            Infolists\Components\ViewEntry::make('people')
                                ->hiddenLabel()
                                ->view('filament.partials.team-ticket-people', ['rows' => $this->peopleRows($ticket)]),
                        ]),

                    Infolists\Components\Section::make(__('ui.ticket_viewers'))
                        ->icon('heroicon-o-eye')
                        ->collapsible()
                        ->collapsed()
                        ->visible(auth()->user() !== null && app(TicketViews::class)->mayList($ticket, auth()->user()))
                        ->schema([
                            Infolists\Components\ViewEntry::make('viewers')
                                ->hiddenLabel()
                                ->view('filament.partials.team-ticket-viewers', ['views' => app(TicketViews::class)->viewers($ticket)]),
                        ]),

                    Infolists\Components\Section::make(__('ui.sla'))
                        ->id(Ticket::SECTION_SLA)
                        ->icon('heroicon-o-clock')
                        ->columns(1)
                        ->collapsible()
                        ->visible($cycle !== null)
                        ->schema($cycle ? $this->slaEntries($cycle) : []),
                ])->columnSpan(1),
            ]);
    }

    /**
     * "3. süre dönemi (2 kez başka ekibe aktarıldı)": the time starts again
     * on a transfer or a reopening, never on "Çözülmedi".
     */
    private function cycleLabel(TicketSlaCycle $cycle): string
    {
        $earlier = TicketSlaCycle::query()
            ->where('ticket_id', $cycle->ticket_id)
            ->where('cycle_no', '<', $cycle->cycle_no)
            ->get();
        // A transfer always changes the team; a reopening keeps it.
        $transfers = $earlier->filter(fn (TicketSlaCycle $old): bool => (int) $old->team_id !== (int) (($earlier->firstWhere('cycle_no', $old->cycle_no + 1) ?? $cycle)->team_id))->count();
        $reopens = $earlier->count() - $transfers;

        return __('ui.sla_cycle_no', [
            'no' => $cycle->cycle_no,
            'why' => collect([
                $transfers > 0 ? __('ui.sla_cycle_transfers', ['count' => $transfers]) : null,
                $reopens > 0 ? __('ui.sla_cycle_reopens', ['count' => $reopens]) : null,
            ])->filter()->implode(', '),
        ]);
    }

    /**
     * How often the request was marked resolved ("Çözüldü" steps).
     */
    private function resolutionCount(Ticket $ticket): int
    {
        return $ticket->statusHistories()->reorder()
            ->whereNull('kind')
            ->where('to_status', TaskStatusEnum::RESOLVED->value)
            ->where('from_status', '!=', TaskStatusEnum::RESOLVED->value)
            ->count();
    }

    /**
     * The request's subject. Old requests and ones from an app not updated
     * yet may have none: the card then shows no title.
     */
    private function headline(Ticket $ticket): ?string
    {
        return filled($ticket->title) ? trim((string) $ticket->title) : null;
    }

    /**
     * @return array{waits: bool, reason: string, note: ?string, since: ?CarbonInterface, can_answer: bool}|null
     */
    private function holdBanner(Ticket $ticket): ?array
    {
        if ($ticket->status !== TaskStatusEnum::ON_HOLD) {
            return null;
        }

        $hold = TicketHold::query()->where('ticket_id', $ticket->id)->open()->latest('id')->first();

        return [
            'waits' => (bool) $ticket->holdReason?->waits_for_requester,
            'reason' => HoldReason::labelFor($ticket->hold_reason) ?? '—',
            'note' => $hold?->note,
            'since' => $ticket->on_hold_since,
            'can_answer' => auth()->user() !== null && app(TicketCommentService::class)->mayAnswerHold($ticket, auth()->user()),
        ];
    }

    /**
     * The card at the top: the request's first line as its title, the
     * badges, who has it and the SLA time left.
     *
     * @return array<string, mixed>
     */
    private function summary(Ticket $ticket, ?TicketSlaCycle $cycle): array
    {
        $sla = null;

        if ($cycle !== null) {
            $workflow = $this->workflow();
            $running = $cycle->outcome === null;
            $ratio = $running ? $workflow->elapsedRatio($cycle) : null;
            $remaining = $running ? $workflow->remainingWorkingMinutes($cycle) : 0;
            $idle = $running && ! $cycle->isPaused() && ! app(WorkingTimeCalculator::class)->runsAt($cycle->clock());

            $sla = [
                'label' => match (true) {
                    ! $running => $cycle->resolved_at
                        ? __('ui.sla_resolved_at', ['time' => $cycle->resolved_at->translatedFormat('d M H:i')])
                        : $cycle->outcome->getLabel(),
                    $cycle->isPaused() => __('ui.sla_paused_left', ['time' => TeamTicketResource::workingDuration(max(0, $remaining))]),
                    $idle => __('ui.sla_idle', ['left' => TeamTicketResource::remainingLabel($remaining)]),
                    default => TeamTicketResource::remainingLabel($remaining),
                },
                'tone' => $idle && $remaining > 0 ? 'gray' : $this->slaTone($cycle, $ratio, $remaining),
                'percent' => $running ? (int) round(min(1, $ratio ?? 0) * 100) : null,
                'paused' => $cycle->isPaused(),
                'due' => $running ? __('ui.summary_due', ['time' => $cycle->resolution_due_at->translatedFormat('d M H:i')]) : null,
            ];
        }

        return [
            'title' => $this->headline($ticket),
            'type' => $ticket->ticketType?->name,
            'type_color' => $ticket->ticketType?->color ?: 'gray',
            'type_icon' => $ticket->ticketType?->icon,
            'status' => $ticket->status?->getLabel(),
            'status_color' => $ticket->status?->getColor() ?? 'gray',
            'status_icon' => $ticket->status?->getIcon(),
            'priority' => $ticket->priority?->getLabel(),
            'priority_color' => $ticket->priority?->getColor() ?? 'gray',
            'priority_icon' => $ticket->priority?->getIcon(),
            // Waiting for approval: it is with the approver, not the team yet.
            'owner' => match (true) {
                $ticket->status === TaskStatusEnum::PENDING_APPROVAL => $this->pendingApproverNames($ticket),
                $ticket->employee !== null => $ticket->employee->name,
                $ticket->isLive() => __('ui.request_in_pool'),
                default => '—',
            },
            'owner_kind' => match (true) {
                $ticket->status === TaskStatusEnum::PENDING_APPROVAL => 'approval',
                $ticket->employee !== null => 'person',
                $ticket->isLive() => 'pool',
                default => 'none',
            },
            'team' => $ticket->team?->name,
            'requester' => $ticket->createdBy?->employee?->name ?? $ticket->createdBy?->name,
            'created' => $ticket->created_at?->translatedFormat('d M Y H:i'),
            'created_ago' => $ticket->created_at?->diffForHumans(),
            // On hold: why, since when, and whether the reader is the one to answer.
            'hold' => $this->holdBanner($ticket),
            // The team does not see a request waiting for approval: nothing to tell yet.
            'seen' => $ticket->status === TaskStatusEnum::PENDING_APPROVAL ? null : ['at' => app(TicketViews::class)->firstSeenByTeam($ticket)],
            'sla' => $sla,
        ];
    }

    /**
     * @return array<int, Infolists\Components\Component>
     */
    private function slaEntries(TicketSlaCycle $cycle): array
    {
        $workflow = $this->workflow();
        $running = $cycle->outcome === null;
        $ratio = $running ? $workflow->elapsedRatio($cycle) : null;
        $remaining = $running ? $workflow->remainingWorkingMinutes($cycle) : 0;
        $clock = $cycle->clock();
        // Running, but nobody of the team is at work now: no time passes.
        $idle = $running && ! $cycle->isPaused() && ! app(WorkingTimeCalculator::class)->runsAt($clock);
        // The assignee off shift or on leave now (HR plan): their time stands.
        $personOff = $running && $this->ticket()->employee !== null
            && in_array(app(WorkCalendarService::class)->statusAt($this->ticket()->employee), [WorkCalendarService::OFF, WorkCalendarService::LEAVE], true);

        return [
            Infolists\Components\TextEntry::make('sla_response')
                ->label(__('ui.sla_response'))
                ->state($cycle->responded_at
                    ? __('ui.sla_responded_at', ['time' => $cycle->responded_at->translatedFormat('d M H:i')])
                    : ($running ? __('ui.sla_due_at', ['time' => $cycle->response_due_at->translatedFormat('d M H:i')]) : '—'))
                ->badge()
                ->color(match (true) {
                    $cycle->exempted => 'gray',
                    $cycle->response_breached => 'danger',
                    $cycle->responded_at !== null => 'success',
                    default => 'gray',
                }),

            // The one number the assignee must notice: working time left.
            Infolists\Components\TextEntry::make('sla_resolution')
                ->label(__('ui.sla_resolution'))
                ->state(match (true) {
                    ! $running => $cycle->resolved_at
                        ? __('ui.sla_resolved_at', ['time' => $cycle->resolved_at->translatedFormat('d M H:i')])
                        : $cycle->outcome->getLabel(),
                    $cycle->isPaused() => __('ui.sla_paused_left', ['time' => TeamTicketResource::workingDuration(max(0, $remaining))]),
                    $idle => __('ui.sla_idle', ['left' => TeamTicketResource::remainingLabel($remaining)]),
                    default => TeamTicketResource::remainingLabel($remaining),
                })
                ->size(Infolists\Components\TextEntry\TextEntrySize::Large)
                ->weight('bold')
                ->icon($running && ! $cycle->isPaused() && ! $idle ? 'heroicon-o-clock' : null)
                ->color($idle && $remaining > 0 ? 'gray' : $this->slaTone($cycle, $ratio, $remaining))
                ->helperText(! $running ? null : __(app(WorkingTimeCalculator::class)->isContinuous($clock) ? 'ui.sla_deadline_hint' : 'ui.sla_deadline_hint_working', [
                    'time' => $cycle->resolution_due_at->translatedFormat('d M Y H:i'),
                ])),

            Infolists\Components\TextEntry::make('sla_personal')
                ->label(__('ui.sla_personal'))
                ->visible($running && ($own = $workflow->personalMinutesLeft($cycle)) !== null)
                ->state(match (true) {
                    ! $running || ($own ?? null) === null => null,
                    $cycle->isPaused() => __('ui.sla_paused_left', ['time' => TeamTicketResource::workingDuration(max(0, $own))]),
                    $personOff => __('ui.sla_personal_off', ['left' => TeamTicketResource::remainingLabel($own)]),
                    default => TeamTicketResource::remainingLabel($own),
                })
                ->badge()
                ->color(match (true) {
                    $cycle->exempted => 'gray',
                    ($own ?? 0) < 0 => 'danger',
                    $personOff || $cycle->isPaused() => 'gray',
                    default => 'success',
                })
                ->helperText(__('ui.sla_personal_hint')),

            Infolists\Components\TextEntry::make('sla_state')
                ->label(__('ui.status'))
                ->state(match (true) {
                    $cycle->exempted => __('ui.sla_exempted'),
                    $cycle->outcome !== null => $cycle->outcome->getLabel(),
                    $cycle->isPaused() => __('ui.sla_paused'),
                    $idle => __('ui.sla_idle_state'),
                    $cycle->resolution_breached => __('ui.sla_breached'),
                    default => __('ui.sla_running_plain'),
                })
                ->helperText($cycle->exempted ? __('ui.sla_exempted_hint') : ($cycle->resolution_breached && $cycle->breach_attribution
                    ? __('ui.sla_breach_owner', [
                        'owner' => $cycle->breach_attribution->getLabel()
                            .($cycle->breachEmployee ? ': '.$cycle->breachEmployee->name : ''),
                    ])
                    : null))
                ->badge()
                ->color($cycle->exempted ? 'gray' : null),

            Infolists\Components\TextEntry::make('sla_meta')
                ->label(__('ui.sla_targets'))
                ->state([
                    __('ui.sla_target_response', ['time' => TeamTicketResource::targetDuration($cycle->response_minutes, $clock)]),
                    __('ui.sla_target_resolution', ['time' => TeamTicketResource::targetDuration($cycle->resolution_minutes, $clock)]),
                ])
                ->badge()
                ->color('gray')
                ->helperText(collect([
                    TeamTicketResource::clockLabel($clock),
                    $cycle->paused_minutes > 0 ? __('ui.sla_paused_total', ['time' => TeamTicketResource::targetDuration($cycle->paused_minutes, $clock)]) : null,
                    $cycle->cycle_no > 1 ? $this->cycleLabel($cycle) : null,
                ])->filter()->implode(' · ')),

            Infolists\Components\TextEntry::make('sla_exemption')
                ->label(__('ui.exemption'))
                ->visible($cycle->exemptions()->exists() && auth()->user() !== null && $this->workflow()->seesTeamInternals($cycle->ticket, auth()->user()))
                ->state(fn (): ?string => $cycle->exemptions()->latest()->first()?->status->getLabel())
                ->badge()
                ->color(fn (): string => $cycle->exemptions()->latest()->first()?->status->getColor() ?? 'gray'),

            Infolists\Components\TextEntry::make('sla_satisfaction')
                ->label(__('ui.report_satisfaction'))
                ->visible($cycle->satisfaction_score !== null)
                ->state($cycle->satisfaction_score !== null ? str_repeat('★', $cycle->satisfaction_score).str_repeat('☆', 5 - $cycle->satisfaction_score) : null)
                ->helperText($cycle->satisfaction_comment),
        ];
    }

    /**
     * success → warning at the warning percent → danger when overdue; gray while paused or finished.
     */
    private function slaTone(TicketSlaCycle $cycle, ?float $ratio, int $remaining): string
    {
        // An approved exemption: the delay no longer counts, so it is not red.
        if ($cycle->exempted) {
            return 'gray';
        }

        if ($cycle->outcome !== null) {
            return $cycle->resolution_breached ? 'danger' : 'success';
        }

        if ($cycle->isPaused()) {
            return 'gray';
        }

        if ($cycle->resolution_breached || $remaining <= 0) {
            return 'danger';
        }

        return ($ratio ?? 0) >= $this->workflow()->warningRatio() ? 'warning' : 'success';
    }

    /**
     * A person (or team) line: bold name with an icon, company underneath.
     */
    /**
     * Most useful first: who has it now, the team and who leads it (with
     * delegates acting for the supervisor), the requester, the CC people.
     *
     * @return array<int, array{label: string, name: ?string, sub: ?string, me: bool, tone?: string, extra?: array<int, string>}>
     */
    private function peopleRows(Ticket $ticket): array
    {
        $mine = auth()->user()?->employeeIds() ?? [];
        $isMe = fn (?Employee $employee): bool => $employee !== null && in_array((int) $employee->id, $mine, true);
        $supervisor = $ticket->team?->supervisor;
        $delegates = $ticket->team ? app(DelegationService::class)->activeDelegates($ticket->team) : collect();
        $requester = $ticket->createdBy?->employee;
        $watchers = $ticket->watchers()->with('company')->orderBy('name')->get();

        $rows = [[
            'label' => __('ui.assigned_employee'),
            'name' => $ticket->employee?->name ?? ($ticket->isLive() ? __('ui.request_in_pool') : null),
            'sub' => $this->companyOf($ticket->employee),
            'me' => $isMe($ticket->employee),
            // Today's shift or leave from HR, when known.
            'extra' => array_values(array_filter([$ticket->employee && $ticket->isLive() ? app(WorkCalendarService::class)->todayLabel($ticket->employee) : null])),
            ...($ticket->employee === null ? ['tone' => $ticket->isLive() ? 'warning' : 'muted'] : []),
        ], [
            'label' => __('ui.team'),
            'name' => $ticket->team?->name,
            'sub' => $ticket->ticketType?->name,
            'me' => false,
            'extra' => array_values(array_filter([
                $supervisor ? __('ui.people_supervisor_line', ['name' => $supervisor->name, 'company' => $this->companyOf($supervisor) ?? '—'])
                    .($isMe($supervisor) ? ' · '.__('ui.people_you') : '') : null,
                ...$delegates->map(fn (array $delegate): string => __('ui.people_delegate_line', [
                    'name' => $delegate['employee']->name.($isMe($delegate['employee']) ? ' · '.__('ui.people_you') : ''),
                    // With every right they stand in for the supervisor: nothing to spell out.
                    'rights' => count($delegate['rights']) === count(DelegationService::REQUEST_RIGHTS) ? __('ui.people_delegate_all')
                        : collect($delegate['rights'])->map(fn (string $right): string => DelegationService::rightLabels()[$right])->implode(', '),
                ]))->all(),
            ])),
        ], [
            'label' => __('ui.requester'),
            'name' => $requester?->name ?? $ticket->createdBy?->name,
            'sub' => $this->companyOf($requester),
            'me' => $isMe($requester) || (int) $ticket->created_by === (int) auth()->id(),
        ]];

        if ($watchers->isNotEmpty()) {
            $rows[] = [
                'label' => __('ui.watchers'),
                'name' => null,
                'sub' => null,
                'me' => false,
                'tone' => 'muted',
                'extra' => $watchers->map(fn (Employee $employee): string => TeamResource::employeeLabel($employee)
                    .($isMe($employee) ? ' · '.__('ui.people_you') : ''))->all(),
            ];
        }

        return $rows;
    }

    /**
     * Status steps, notes and SLA exemption requests and decisions, newest
     * first.
     *
     * @return array<int, array<string, mixed>> rows with their answers under "replies"
     */
    private function historyItems(Ticket $ticket): array
    {
        $user = auth()->user();
        $comments = app(TicketCommentService::class);
        $seesRevisions = $user !== null && $comments->maySeeRevisions($ticket, $user);
        $holdEntry = $ticket->currentHoldEntry();
        $answersHold = $user !== null && $comments->mayAnswerHold($ticket, $user);

        $rows = $ticket->statusHistories()->with(['changedBy', 'onBehalfOf', 'revisions', 'replies'])->get();
        $ids = $rows->pluck('id')->all();

        $item = fn (TicketStatusHistory $history): array => [
            'id' => $history->id,
            'title' => match (true) {
                $history->kind === TicketStatusHistory::KIND_WATCHERS => __('ui.history_watchers'),
                $history->kind === TicketStatusHistory::KIND_APPROVAL => __('ui.history_approval'),
                $history->kind === TicketStatusHistory::KIND_TRANSFER => __('ui.history_transfer'),
                $history->kind === TicketStatusHistory::KIND_POOL => __('ui.history_pool'),
                $history->from_status === null => __('ui.history_created'),
                $history->to_status !== null && $history->from_status !== $history->to_status => $history->from_status->getLabel().' → '.$history->to_status->getLabel(),
                default => __('ui.history_note'),
            },
            'kind' => match (true) {
                $history->kind === TicketStatusHistory::KIND_WATCHERS => 'people',
                $history->kind === TicketStatusHistory::KIND_APPROVAL => 'approval',
                $history->kind === TicketStatusHistory::KIND_TRANSFER, $history->kind === TicketStatusHistory::KIND_POOL => 'status',
                $history->from_status === null => 'created',
                $history->to_status !== null && $history->from_status !== $history->to_status => 'status',
                default => 'note',
            },
            'by' => $history->byLabel(),
            'at' => $history->created_at,
            'note' => $history->note,
            'color' => '#3b82f6',
            'order' => $history->id,
            'edited_at' => $history->edited_at,
            'revisions' => $seesRevisions ? $history->revisions->map(fn ($revision): string => __('ui.note_edited_before', [
                'time' => $revision->replaced_at->translatedFormat('d M H:i'), 'note' => $revision->note,
            ]))->all() : [],
            // The question of the hold the requester is asked to answer now.
            'answers_hold' => $answersHold && $holdEntry !== null && (int) $holdEntry->id === (int) $history->id,
            'can_reply' => $user !== null && $comments->mayReply($history, $user),
            'can_edit' => $user !== null && $comments->mayEdit($history, $user),
            'replies' => [],
        ];

        // Answers sit under the note they answer, oldest first.
        $replies = $rows->filter(fn (TicketStatusHistory $history): bool => $history->parent_id !== null && in_array($history->parent_id, $ids, true))
            ->groupBy('parent_id');
        $steps = $rows->reject(fn (TicketStatusHistory $history): bool => $history->parent_id !== null && in_array($history->parent_id, $ids, true))
            ->map(fn (TicketStatusHistory $history): array => [
                ...$item($history),
                'replies' => ($replies[$history->id] ?? collect())->sortBy('id')->map(fn (TicketStatusHistory $reply): array => [...$item($reply), 'can_reply' => false])->values()->all(),
            ]);

        // SLA matters stay inside the team.
        $exemptions = ! (auth()->user() && $this->workflow()->seesTeamInternals($ticket, auth()->user())) ? collect() : SlaExemption::query()->where('ticket_id', $ticket->id)->with(['requestedBy', 'decidedBy'])->get()
            ->flatMap(fn (SlaExemption $exemption): array => array_values(array_filter([
                [
                    'title' => __('ui.history_exemption_requested', ['reason' => $exemption->reason->getLabel()]),
                    'kind' => 'exemption',
                    'by' => $exemption->requestedBy?->employee?->name ?? $exemption->requestedBy?->name,
                    'at' => $exemption->created_at,
                    'note' => $exemption->note,
                    'color' => '#7c3aed',
                    'order' => 0,
                    'replies' => [],
                ],
                $exemption->decided_at === null ? null : [
                    'title' => __('ui.history_exemption_decided', ['status' => $exemption->status->getLabel()]),
                    'kind' => 'exemption',
                    'by' => $exemption->decidedBy?->employee?->name ?? $exemption->decidedBy?->name,
                    'at' => $exemption->decided_at,
                    'note' => $exemption->decision_note,
                    'color' => $exemption->status === ExemptionStatusEnum::Approved ? '#16a34a' : '#dc2626',
                    'order' => 0,
                    'replies' => [],
                ],
            ])));

        return $steps->merge($exemptions)
            ->sortByDesc(fn (array $item): string => ($item['at']?->format('Y-m-d H:i:s.u') ?? '').sprintf('%012d', $item['order']))
            ->values()
            ->all();
    }

    private function companyOf(?Employee $employee): ?string
    {
        return $employee?->company?->name ?? $employee?->company_name;
    }

    /**
     * The type's own fields as small label/value tiles: one fills the row,
     * two or four go two a row, otherwise three (fewer on a narrow screen).
     */
    private function customFieldsHtml(Ticket $ticket): HtmlString
    {
        $tiles = collect($ticket->customFieldRows())
            ->reject(fn (array $row): bool => $row['value'] === null || $row['value'] === '')
            ->map(function (array $row): string {
                $value = $row['value'];
                $display = is_bool($value) ? ($value ? __('ui.yes') : __('ui.no')) : (string) $value;

                return '<div style="padding:10px 12px;border-radius:10px;background:rgba(148,163,184,.08);min-width:0;">'
                    .'<div style="font-size:.72rem;opacity:.6;margin-bottom:2px;">'.e($row['label']).'</div>'
                    .'<div style="font-weight:600;overflow-wrap:anywhere;white-space:pre-line;">'.e($display).'</div></div>';
            });

        $perRow = match (true) {
            $tiles->count() <= 1 => 1,
            in_array($tiles->count(), [2, 4], true) => 2,
            default => 3,
        };

        return new HtmlString('<div style="display:grid;width:100%;gap:10px;grid-template-columns:repeat(auto-fit,minmax(max(180px,calc((100% - '.(($perRow - 1) * 10).'px) / '.$perRow.')),1fr));">'
            .$tiles->implode('').'</div>');
    }
}
