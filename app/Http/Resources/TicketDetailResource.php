<?php

namespace App\Http\Resources;

use App\Filament\Resources\TeamTicketResource;
use App\Models\Employee;
use App\Models\SlaExemption;
use App\Models\Ticket;
use App\Models\TicketApproval;
use App\Models\TicketAssignment;
use App\Models\TicketStatusHistory;
use App\Models\User;
use App\Services\TicketActionRules;
use App\Services\TicketWorkflowService;
use App\Support\MobileClient;
use App\Support\RichText;
use App\Support\SlaSummary;
use Illuminate\Http\Request;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use App\Services\TicketViews;
use App\Enums\TaskStatusEnum;
use App\Services\TicketCommentService;

/**
 * Everything the request page shows, plus the steps the signed-in person
 * may take now ("actions", the same list the panel's buttons follow).
 *
 * @mixin Ticket
 */
class TicketDetailResource extends TicketListResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $sla = SlaSummary::for($this->resource);
        $cycle = $this->currentCycle;
        $fields = collect($this->ticketType?->form_fields ?? [])->keyBy('key');

        $removable = $request->user() !== null
            ? app(TicketWorkflowService::class)->removableWatchers($this->resource, $request->user())->pluck('id')->all()
            : [];

        return array_merge(parent::toArray($request), [
            'description_html' => RichText::clean($this->description),
            // When somebody of the team first opened it; null while nobody has (or it waits for approval).
            'seen_by_team_at' => $this->status === TaskStatusEnum::PENDING_APPROVAL ? null : app(TicketViews::class)->firstSeenByTeam($this->resource)?->toIso8601String(),
            'description_text' => RichText::plain($this->description),
            'custom_fields' => collect($this->custom_fields ?? [])
                ->map(fn (mixed $value, string $key): array => ['key' => $key, 'label' => $fields[$key]['label'] ?? $key, 'value' => $value])
                ->values(),
            'area' => $this->area ? ['id' => $this->area->id, 'name' => $this->area->name] : null,
            'sub_area' => $this->subArea ? ['id' => $this->subArea->id, 'name' => $this->subArea->name] : null,
            'topic' => $this->topic ? ['id' => $this->topic->id, 'name' => $this->topic->name] : null,
            // Only while it stands (Çözüldü / Kapatıldı); an earlier one is in history.
            'resolution_notes' => $this->currentResolutionNote(),
            'hold' => $this->on_hold_since ? [
                'reason' => $this->hold_reason ? ['value' => $this->hold_reason, 'label' => $this->holdReason?->name ?? $this->hold_reason] : null,
                'since' => $this->on_hold_since->toIso8601String(),
                'note' => \App\Models\TicketHold::query()->where('ticket_id', $this->id)->open()->latest('id')->value('note'),
                'waits_for_requester' => (bool) $this->holdReason?->waits_for_requester,
                // Answer the hold: comment with parent_id = history_id.
                'history_id' => $this->currentHoldEntry()?->id,
                'can_answer' => $request->user() !== null && app(TicketCommentService::class)->mayAnswerHold($this->resource, $request->user()),
            ] : null,
            // Manager approval: levels and who decided or may decide them.
            'approval' => $this->approval_levels > 0 ? [
                'levels' => (int) $this->approval_levels,
                'steps' => $this->approvals()->with(['candidates.employee', 'candidates.user', 'decidedBy.employee', 'onBehalfOf'])->get()
                    ->map(fn (TicketApproval $approval): array => [
                        'level' => $approval->level,
                        'status' => $approval->status,
                        'approvers' => $approval->candidates->map(fn ($candidate): ?string => $candidate->employee?->name ?? $candidate->user?->name)->filter()->values(),
                        'decided_by' => $approval->decidedBy?->employee?->name ?? $approval->decidedBy?->name,
                        'on_behalf_of' => $approval->onBehalfOf?->name,
                        'overridden' => (bool) $approval->overridden,
                        'decided_at' => $approval->decided_at?->toIso8601String(),
                        'note' => $approval->note,
                    ])->values(),
            ] : null,
            'reopen_until' => $this->reopen_until?->toIso8601String(),
            'closed_at' => $this->closed_at?->toIso8601String(),
            'sla_response' => $sla->response(),
            'assignee_sla' => $this->assigneeSla($request->user(), $sla),
            'satisfaction_score' => $cycle?->satisfaction_score,
            // Only while time is counted: apps draw countdowns from it.
            'sla_cycle' => $cycle && $sla->isCounting() ? [
                'started_at' => $cycle->started_at?->toIso8601String(),
                'response_due_at' => $cycle->response_due_at?->toIso8601String(),
                'responded_at' => $cycle->responded_at?->toIso8601String(),
                'resolution_due_at' => $sla->dueAt()?->toIso8601String(),
                'paused' => $cycle->paused_since !== null,
                'response_breached' => (bool) $cycle->response_breached,
                'resolution_breached' => (bool) $cycle->resolution_breached,
                'satisfaction_score' => $cycle->satisfaction_score,
            ] : null,
            // can_remove: "Kişi Çıkar" offers only these (whoever holds the request: their own).
            'watchers' => $this->watchers->map(fn (Employee $employee): array => [
                'id' => $employee->id,
                'name' => $employee->name,
                'can_remove' => in_array($employee->id, $removable, true),
            ])->values(),
            'assignments' => $this->assignments->map(fn (TicketAssignment $assignment): array => [
                'employee' => $assignment->employee?->name,
                'self_assigned' => (bool) $assignment->self_assigned,
                'started_at' => $assignment->started_at?->toIso8601String(),
                'ended_at' => $assignment->ended_at?->toIso8601String(),
                'end_reason' => $assignment->end_reason,
            ])->values(),
            'history' => $this->statusHistories->map(fn (TicketStatusHistory $history): array => [
                'id' => $history->id,
                // The note this one answers; answers go under it.
                'parent_id' => $history->parent_id,
                'edited_at' => $history->edited_at?->toIso8601String(),
                'can_reply' => $request->user() !== null && $history->parent_id === null && app(TicketCommentService::class)->mayReply($history, $request->user()),
                'can_edit' => $request->user() !== null && app(TicketCommentService::class)->mayEdit($history, $request->user()),
                'from_status' => ApiEnum::of($history->from_status),
                'to_status' => ApiEnum::of($history->to_status),
                'by' => $history->byLabel(),
                'note' => $history->note,
                'is_comment' => $history->isComment(),
                'kind' => $history->kind,
                'at' => $history->created_at?->toIso8601String(),
            ])->values(),
            // SLA exemptions stay inside the team (seesTeamInternals).
            'exemptions' => $request->user() && app(TicketWorkflowService::class)->seesTeamInternals($this->resource, $request->user())
                ? SlaExemption::query()->where('ticket_id', $this->id)->with(['requestedBy.employee', 'decidedBy.employee'])->oldest()->get()
                    ->map(fn (SlaExemption $exemption): array => [
                        'status' => ApiEnum::of($exemption->status),
                        'reason' => ApiEnum::of($exemption->reason),
                        'note' => $exemption->note,
                        'requested_by' => $exemption->requestedBy?->employee?->name ?? $exemption->requestedBy?->name,
                        'requested_at' => $exemption->created_at?->toIso8601String(),
                        'decided_by' => $exemption->decidedBy?->employee?->name ?? $exemption->decidedBy?->name,
                        'decided_at' => $exemption->decided_at?->toIso8601String(),
                        'decision_note' => $exemption->decision_note,
                    ])->values()
                : [],
            'attachments' => $this->getMedia('task_attachments')->map(fn (Media $media): array => [
                'id' => $media->id,
                'name' => $media->file_name,
                'mime_type' => $media->mime_type,
                'size' => $media->size,
                'url' => rescue(fn () => $media->getTemporaryUrl(now()->addMinutes(15)), fn () => rescue(fn () => $media->getUrl(), null, false), false),
            ])->values(),
            // An app that does not say it knows the newer steps gets the old ones only.
            'actions' => MobileClient::knowsStepsV2($request)
                ? app(TicketActionRules::class)->available($this->resource, $request->user())
                : array_values(array_intersect(app(TicketActionRules::class)->available($this->resource, $request->user()), TicketActionRules::LEGACY)),
        ]);
    }

    /**
     * The holder's own time, the only one their performance depends on.
     * For the holder and the team's supervisor only.
     *
     * @return array{label: string, tone: string, remaining_minutes: int, late: bool}|null
     */
    private function assigneeSla(?User $user, SlaSummary $sla): ?array
    {
        $workflow = app(TicketWorkflowService::class);

        if ($user === null || ! $sla->isCounting()
            || ! ($workflow->isAssignee($this->resource, $user) || $workflow->managesTeam($this->resource, $user))) {
            return null;
        }

        $left = $workflow->personalMinutesLeft($this->currentCycle);

        return $left === null ? null : [
            'label' => TeamTicketResource::remainingLabel($left),
            'tone' => $left < 0 ? 'danger' : 'success',
            'remaining_minutes' => $left,
            'late' => $left < 0,
        ];
    }
}
