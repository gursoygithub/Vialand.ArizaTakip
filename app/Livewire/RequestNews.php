<?php

namespace App\Livewire;

use App\Models\SlaExemption;
use App\Models\Ticket;
use App\Models\TicketStatusHistory;
use App\Models\TicketView;
use App\Services\TicketViews;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Keeps an open request page up to date: looks every 5 seconds whether
 * anything on it changed and, if so, asks the page to draw itself again
 * ("request-changed"; the script in filament.partials.request-news waits
 * while a window with a form is open). Tells "yeni not var" for what others
 * added and the reader has not had on the screen yet.
 */
class RequestNews extends Component
{
    #[Locked]
    public int $ticketId;

    #[Locked]
    public int $seenId = 0;

    #[Locked]
    public string $drawn = '';

    public function mount(int $ticketId): void
    {
        $this->ticketId = $ticketId;
        $this->seenId = $this->lastId();
        $this->drawn = $this->fingerprint();
    }

    /**
     * The reader has had everything up to this row on the screen.
     */
    public function seen(int $id): void
    {
        $user = auth()->user();
        $ticket = $user === null ? null : Ticket::query()->visibleInTeamWorkflow($user)->find($this->ticketId);

        if ($ticket === null) {
            return;
        }

        $last = $this->lastId();
        $this->seenId = max($this->seenId, min($id, $last));

        if ($this->seenId === $last) {
            app(TicketViews::class)->markRead($ticket, $user);
        }
    }

    private function lastId(): int
    {
        return (int) TicketStatusHistory::query()->where('ticket_id', $this->ticketId)->max('id');
    }

    private function mayRead(): bool
    {
        return auth()->user() !== null
            && Ticket::query()->visibleInTeamWorkflow(auth()->user())->whereKey($this->ticketId)->exists();
    }

    /**
     * Changes whenever the page would look different. The minute is part of
     * it: remaining time and "3 dakika önce" move on as well.
     */
    private function fingerprint(): string
    {
        $rows = fn () => TicketStatusHistory::query()->where('ticket_id', $this->ticketId);
        $exemptions = fn () => SlaExemption::query()->where('ticket_id', $this->ticketId);

        return md5(implode('|', [
            Ticket::query()->whereKey($this->ticketId)->value('updated_at'),
            $rows()->max('id'),
            $rows()->max('edited_at'),
            $exemptions()->max('id'),
            $exemptions()->max('updated_at'),
            TicketView::query()->where('ticket_id', $this->ticketId)->count(),
            now()->format('YmdHi'),
        ]));
    }

    /**
     * Others' rows the reader has not had on the screen yet. The reader's
     * own step draws the page again, so everything before it has been shown.
     *
     * @return Collection<int, TicketStatusHistory>
     */
    private function news(): Collection
    {
        $rows = TicketStatusHistory::query()->where('ticket_id', $this->ticketId);
        $this->seenId = max($this->seenId, (int) (clone $rows)->where('changed_by', auth()->id())->max('id'));

        return $rows->where('id', '>', $this->seenId)->with('changedBy', 'onBehalfOf')->oldest('id')->get();
    }

    public function render(): View
    {
        $mayRead = $this->mayRead();
        $now = $mayRead ? $this->fingerprint() : 'closed';

        if ($now !== $this->drawn) {
            $this->drawn = $now;
            $this->dispatch('request-changed');
        }

        $news = $mayRead ? $this->news() : new Collection;
        $notes = $news->filter(fn (TicketStatusHistory $history): bool => $history->isComment());

        return view('livewire.request-news', [
            'text' => match (true) {
                $notes->isNotEmpty() => __('ui.news_notes', ['count' => $notes->count(), 'by' => $notes->last()->byLabel() ?? '—']),
                $news->isNotEmpty() => __('ui.news_steps'),
                default => null,
            },
            'newIds' => $news->pluck('id')->implode(','),
        ]);
    }
}
