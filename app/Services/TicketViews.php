<?php

namespace App\Services;

use App\Console\Commands\PruneOldDataCommand;
use App\Models\Ticket;
use App\Models\TicketStatusHistory;
use App\Models\TicketView;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * "Görüntüleyenler": who opened a request. The list is for the team's
 * supervisor and delegates, administrators and holders of the
 * "Görüntüleyenleri görme" right (on the requests they can see); the
 * requester only learns whether the team has seen it.
 */
class TicketViews
{
    public const PERMISSION = 'ticket.viewers.view';

    public function record(Ticket $ticket, User $user): void
    {
        $now = CarbonImmutable::now();

        TicketView::query()->upsert(
            [['ticket_id' => $ticket->id, 'user_id' => $user->id, 'first_viewed_at' => $now, 'last_viewed_at' => $now, 'view_count' => 1]],
            ['ticket_id', 'user_id'],
            ['last_viewed_at' => $now, 'view_count' => DB::raw('view_count + 1')],
        );
    }

    /**
     * What came in while the page was open has been read: not a new visit,
     * but no longer "yeni" in the list either.
     */
    public function markRead(Ticket $ticket, User $user): void
    {
        TicketView::query()->where('ticket_id', $ticket->id)->where('user_id', $user->id)->update(['last_viewed_at' => CarbonImmutable::now()]);
    }

    /**
     * `notes_count` and, of those, `new_notes_count` for a list.
     */
    public function withNoteCounts(Builder $query, User $user): Builder
    {
        return $query->withCount([
            'comments as notes_count',
            'comments as new_notes_count' => fn (Builder $notes): Builder => $this->newFor($notes, $user),
        ]);
    }

    /**
     * By the last note written; requests without notes always come last,
     * newest first.
     */
    public function sortByLatestNote(Builder $query, bool $newestFirst = true): Builder
    {
        $lastNote = fn () => TicketStatusHistory::query()->comments()
            ->selectRaw('max(ticket_status_histories.id)')
            ->whereColumn('ticket_status_histories.ticket_id', 'tickets.id');

        return $query
            ->orderByDesc(TicketStatusHistory::query()->comments()
                ->selectRaw('count(*) > 0')
                ->whereColumn('ticket_status_histories.ticket_id', 'tickets.id'))
            ->orderBy($lastNote(), $newestFirst ? 'desc' : 'asc')
            ->orderByDesc('tickets.created_at');
    }

    /**
     * Requests with a note this person has not seen.
     */
    public function withNewNotes(Builder $query, User $user): Builder
    {
        return $query->whereHas('comments', fn (Builder $notes): Builder => $this->newFor($notes, $user));
    }

    /**
     * Somebody else's notes, written since this person last opened the
     * request or wrote on it. Muted requests have none. Visits are kept
     * for a while only, so older notes are never called new.
     */
    private function newFor(Builder $notes, User $user): Builder
    {
        $of = fn (string $table) => DB::table($table)->whereColumn("{$table}.ticket_id", 'ticket_status_histories.ticket_id');

        return $notes
            ->where(fn (Builder $q) => $q->whereNull('changed_by')->orWhere('changed_by', '!=', $user->id))
            ->where('ticket_status_histories.created_at', '>=', now()->subDays(PruneOldDataCommand::KEEP_DAYS['ticket_views']))
            ->whereNotExists($of('ticket_views')->where('user_id', $user->id)
                ->whereColumn('last_viewed_at', '>=', 'ticket_status_histories.created_at'))
            ->whereNotExists(DB::table('ticket_status_histories', 'own')
                ->whereColumn('own.ticket_id', 'ticket_status_histories.ticket_id')
                ->where('own.changed_by', $user->id)
                ->whereColumn('own.id', '>', 'ticket_status_histories.id'))
            ->whereNotExists($of('ticket_mutes')->where('user_id', $user->id));
    }

    public function mayList(Ticket $ticket, User $user): bool
    {
        return $user->hasRole('super_admin')
            || $user->can(self::PERMISSION)
            || ($ticket->team !== null && app(DelegationService::class)->managesTeam($user, $ticket->team));
    }

    /**
     * @return Collection<int, TicketView>
     */
    public function viewers(Ticket $ticket): Collection
    {
        return TicketView::query()
            ->where('ticket_id', $ticket->id)
            ->with('user')
            ->latest('last_viewed_at')
            ->get();
    }

    /**
     * When somebody of the team (supervisor, member or the assignee) first
     * opened the request; null while nobody has.
     */
    public function firstSeenByTeam(Ticket $ticket): ?CarbonImmutable
    {
        $team = $ticket->team()->with('members', 'supervisor')->first();

        if ($team === null) {
            return null;
        }

        $teamPeople = $team->members->pluck('id')
            ->push($team->supervisor?->id, $ticket->employee_id)
            ->filter()->map(fn ($id): int => (int) $id)->all();

        return $this->viewers($ticket)
            ->filter(fn (TicketView $view): bool => (int) $view->user_id !== (int) $ticket->created_by
                && $view->user !== null
                && array_intersect($view->user->employeeIds(), $teamPeople) !== [])
            ->min('first_viewed_at');
    }
}
