<?php

namespace App\Services;

use App\Models\Ticket;
use App\Models\TicketView;
use App\Models\User;
use Carbon\CarbonImmutable;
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
