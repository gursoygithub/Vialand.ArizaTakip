<?php

namespace App\Services;

use App\Enums\TaskStatusEnum;
use App\Exceptions\TicketWorkflowException;
use App\Models\Employee;
use App\Models\Ticket;
use App\Models\TicketApproval;
use App\Models\TicketMute;
use App\Models\TicketNoteRevision;
use App\Models\TicketStatusHistory;
use App\Models\User;
use App\Notifications\TicketCommentNotification;
use App\Support\MobilePush;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Notes on a request ("Not Ekle"): stored as a history row that keeps the
 * status, and rung on the bell of everyone involved except the author and
 * people who muted the request.
 */
class TicketCommentService
{
    public function __construct(private FcmService $fcm) {}

    /**
     * Minutes after writing during which the author may still correct a
     * note (and only while nobody has answered it).
     */
    public const EDIT_MINUTES = 15;

    /**
     * A note, or an answer to one ($parentId). The requester's answer to the
     * hold the request is in ("sizden bilgi bekleniyor") puts it back to
     * work. $anyNoteAnswersHold: an app not updated yet has no "Cevap Ver",
     * so there any note of the requester still counts as the answer.
     */
    public function addComment(Ticket $ticket, User $by, string $note, ?int $parentId = null, bool $anyNoteAnswersHold = false): TicketStatusHistory
    {
        $parent = $parentId !== null ? $this->replyTarget($ticket, $parentId) : null;
        $holdEntry = $ticket->currentHoldEntry();
        $answersHold = $this->mayAnswerHold($ticket, $by)
            && ($anyNoteAnswersHold || ($parent !== null && $holdEntry !== null && (int) $parent->id === (int) $holdEntry->id));

        // Written in the request's status before it moves on.
        $current = $ticket->status?->value;

        $history = TicketStatusHistory::create([
            'ticket_id' => $ticket->id,
            'from_status' => $current,
            'to_status' => $current,
            'changed_by' => $by->id,
            'note' => $note,
            'parent_id' => $parent?->id ?? ($answersHold ? $holdEntry?->id : null),
        ]);

        // The assignee hears the answer (with the request going on) instead
        // of a plain "yeni not".
        $resumed = $answersHold ? app(TicketWorkflowService::class)->resumeOnRequesterReply($ticket, $by, $note) : null;

        $answered = $history->parent_id !== null ? (int) TicketStatusHistory::query()->whereKey($history->parent_id)->value('changed_by') : null;
        $participants = $this->participants($resumed ?? $ticket, $by)
            ->when($resumed !== null, fn (Collection $users) => $users->reject(fn (User $user): bool => app(TicketWorkflowService::class)->isAssignee($resumed, $user)));
        $participants->each(fn (User $user) => $user->notify(new TicketCommentNotification($ticket, $by, $note, $answered === (int) $user->id, $history->id)));

        $notification = new TicketCommentNotification($ticket, $by, $note);
        $this->fcm->sendToUsers(
            $participants->filter(fn (User $user): bool => $user->wantsNotification($notification->getNotificationType(), 'database')),
            $ticket->ticket_no.' • '.__('ui.history_note'),
            ($by->employee?->name ?? $by->name).': '.mb_substr($note, 0, 80),
            $ticket->panelUrl(Ticket::noteAnchor($history->id)),
            $by->id,
            MobilePush::comment($ticket),
        );

        return $history;
    }

    /**
     * The author corrects their note; the earlier wording is kept.
     */
    public function editNote(TicketStatusHistory $history, User $by, string $note): TicketStatusHistory
    {
        if (! $this->mayEdit($history, $by)) {
            throw TicketWorkflowException::noteNotEditable();
        }

        if (trim($note) === trim((string) $history->note)) {
            return $history;
        }

        DB::transaction(function () use ($history, $note): void {
            $now = CarbonImmutable::now();
            TicketNoteRevision::create(['ticket_status_history_id' => $history->id, 'note' => (string) $history->note, 'replaced_at' => $now]);
            $history->forceFill(['note' => $note, 'edited_at' => $now])->save();
        });

        return $history->fresh();
    }

    /**
     * May answer this row: whoever may write notes on the request, on a row
     * with words in it.
     */
    public function mayReply(TicketStatusHistory $history, User $user): bool
    {
        return filled($history->note)
            && app(TicketActionRules::class)->allows(TicketActionRules::COMMENT, $history->ticket, $user);
    }

    /**
     * Own note (not a step's reason), for a short while, not yet answered,
     * while notes are still taken.
     */
    public function mayEdit(TicketStatusHistory $history, User $user): bool
    {
        return $history->isComment()
            && (int) $history->changed_by === (int) $user->id
            && $history->created_at !== null
            && $history->created_at->gt(now()->subMinutes(self::EDIT_MINUTES))
            && ! $history->replies()->exists()
            && app(TicketActionRules::class)->allows(TicketActionRules::COMMENT, $history->ticket, $user);
    }

    /**
     * Earlier wordings of corrected notes: for those who run the team.
     */
    public function maySeeRevisions(Ticket $ticket, User $user): bool
    {
        return $user->hasRole('super_admin')
            || ($ticket->team !== null && app(DelegationService::class)->managesTeam($user, $ticket->team));
    }

    /**
     * The request waits for this person's information: only the requester
     * answers it (not when they also hold the request).
     */
    public function mayAnswerHold(Ticket $ticket, User $user): bool
    {
        $workflow = app(TicketWorkflowService::class);

        return $ticket->status === TaskStatusEnum::ON_HOLD
            && (bool) $ticket->holdReason?->waits_for_requester
            && $workflow->isRequester($ticket, $user)
            && ! $workflow->isAssignee($ticket, $user);
    }

    /**
     * Answers stay one level deep: answering an answer joins its thread.
     */
    private function replyTarget(Ticket $ticket, int $parentId): TicketStatusHistory
    {
        $parent = TicketStatusHistory::query()->where('ticket_id', $ticket->id)->find($parentId);

        if ($parent === null || blank($parent->note)) {
            throw TicketWorkflowException::notAllowed();
        }

        return $parent->parent_id !== null ? $parent->parent()->firstOrFail() : $parent;
    }

    /**
     * @return array<int, int>
     */
    private function approverIds(Ticket $ticket): array
    {
        $approval = $ticket->approvals()->where('status', TicketApproval::PENDING)->with('candidates.employee', 'candidates.user')->first();

        return $approval === null ? [] : $approval->candidates
            ->map(fn ($candidate): ?int => $candidate->user_id ?? $candidate->employee?->panelUser()?->id)
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Requester, current assignee (or the supervisor while nobody has it),
     * CC people and everyone who has acted on
     * the request, minus the author and anyone who muted it.
     *
     * @return Collection<int, User>
     */
    private function participants(Ticket $ticket, User $author): Collection
    {
        $ids = TicketStatusHistory::query()
            ->where('ticket_id', $ticket->id)
            ->whereNotNull('changed_by')
            ->distinct()
            ->pluck('changed_by')
            ->merge([$ticket->created_by, $ticket->employee?->panelUser()?->id])
            // Nobody on it yet: the team's supervisor (or who manages the team for them) answers for it.
            ->merge($ticket->employee === null && $ticket->status !== TaskStatusEnum::PENDING_APPROVAL
                ? app(DelegationService::class)->supervisorRecipients($ticket->team)->pluck('id') : [])
            // While it waits for approval, the people who may decide it.
            ->merge($ticket->status === TaskStatusEnum::PENDING_APPROVAL ? $this->approverIds($ticket) : [])
            ->merge($ticket->watchers()->get()->map(fn (Employee $watcher): ?int => $watcher->panelUser()?->id))
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->reject(fn (int $id): bool => $id === (int) $author->id);

        if ($ids->isEmpty()) {
            return collect();
        }

        // Not User::query(): it leaves the local administrator out.
        return User::whereIn('id', $ids)
            ->whereNotIn('id', TicketMute::query()->where('ticket_id', $ticket->id)->select('user_id'))
            ->get();
    }
}
