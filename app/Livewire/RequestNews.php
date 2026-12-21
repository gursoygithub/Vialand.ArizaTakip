<?php

namespace App\Livewire;

use App\Models\Ticket;
use App\Models\TicketStatusHistory;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * "Yeni not var" on an open request page: looks every 20 seconds for notes
 * and steps of others since the page was opened. On its own so that the
 * page, and whatever is being typed on it, is left alone until the reader
 * asks for the new content.
 */
class RequestNews extends Component
{
    #[Locked]
    public int $ticketId;

    #[Locked]
    public int $seenId = 0;

    public function mount(int $ticketId): void
    {
        $this->ticketId = $ticketId;
        $this->seenId = (int) TicketStatusHistory::query()->where('ticket_id', $ticketId)->max('id');
    }

    /**
     * Others' rows the page does not show yet. The reader's own step draws
     * the page again, so everything before it has been shown.
     *
     * @return Collection<int, TicketStatusHistory>
     */
    private function news(): Collection
    {
        $user = auth()->user();

        if ($user === null || ! Ticket::query()->visibleInTeamWorkflow($user)->whereKey($this->ticketId)->exists()) {
            return new Collection;
        }

        $rows = TicketStatusHistory::query()->where('ticket_id', $this->ticketId);
        $this->seenId = max($this->seenId, (int) (clone $rows)->where('changed_by', $user->id)->max('id'));

        return $rows->where('id', '>', $this->seenId)->with('changedBy.employee', 'onBehalfOf')->oldest('id')->get();
    }

    public function render(): View
    {
        $news = $this->news();
        $notes = $news->filter(fn (TicketStatusHistory $history): bool => $history->isComment());

        return view('livewire.request-news', [
            'text' => match (true) {
                $notes->isNotEmpty() => __('ui.news_notes', ['count' => $notes->count(), 'by' => $notes->last()->byLabel() ?? '—']),
                $news->isNotEmpty() => __('ui.news_steps'),
                default => null,
            },
            'section' => Ticket::SECTION_ACTIVITY,
        ]);
    }
}
