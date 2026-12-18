<?php

namespace App\Services;

use App\Enums\TaskStatusEnum;
use App\Models\Employee;
use App\Models\Ticket;
use App\Models\TicketApproval;
use App\Models\TicketMute;
use App\Models\TicketStatusHistory;
use App\Models\User;
use App\Notifications\TicketCommentNotification;
use App\Support\MobilePush;
use Illuminate\Support\Collection;

/**
 * Notes on a request ("Not Ekle"): stored as a history row that keeps the
 * status, and rung on the bell of everyone involved except the author and
 * people who muted the request.
 */
class TicketCommentService
{
    public function __construct(private FcmService $fcm) {}

    public function addComment(Ticket $ticket, User $by, string $note): TicketStatusHistory
    {
        $current = $ticket->status?->value;

        $history = TicketStatusHistory::create([
            'ticket_id' => $ticket->id,
            'from_status' => $current,
            'to_status' => $current,
            'changed_by' => $by->id,
            'note' => $note,
        ]);

        // The requester's answer to "sizden bilgi bekleniyor" puts the
        // request back to work; the assignee hears that (with the answer)
        // instead of a plain "yeni not".
        $resumed = app(TicketWorkflowService::class)->resumeOnRequesterReply($ticket, $by, $note);

        $participants = $this->participants($resumed ?? $ticket, $by)
            ->when($resumed !== null, fn (Collection $users) => $users->reject(fn (User $user): bool => app(TicketWorkflowService::class)->isAssignee($resumed, $user)));
        $notification = new TicketCommentNotification($ticket, $by, $note);
        $participants->each(fn (User $user) => $user->notify(clone $notification));

        $this->fcm->sendToUsers(
            $participants->filter(fn (User $user): bool => $user->wantsNotification($notification->getNotificationType(), 'database')),
            $ticket->ticket_no.' • '.__('ui.history_note'),
            ($by->employee?->name ?? $by->name).': '.mb_substr($note, 0, 80),
            $ticket->panelUrl(Ticket::SECTION_ACTIVITY),
            $by->id,
            MobilePush::comment($ticket),
        );

        return $history;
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
