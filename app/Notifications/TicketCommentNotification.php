<?php

namespace App\Notifications;

use App\Models\Ticket;
use App\Models\User;
use Filament\Notifications\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class TicketCommentNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Ticket $ticket,
        public readonly User $author,
        public readonly string $body,
        // The reader wrote the note this one answers.
        public readonly bool $answersReader = false,
        // The note itself, so the notice opens the page at it.
        public readonly ?int $historyId = null,
    ) {}

    /**
     * Notices queued before this field existed open at "Hareketler".
     */
    private function url(): string
    {
        $historyId = $this->historyId ?? null;

        return $this->ticket->panelUrl($historyId !== null ? Ticket::noteAnchor($historyId) : Ticket::SECTION_ACTIVITY);
    }

    public function getNotificationType(): string
    {
        return 'ticket_participant';
    }

    public function via(object $notifiable): array
    {
        // Comments are database-only by policy. The preference helper still
        // honors the user's opt-out; mail is never offered for this type.
        if (! method_exists($notifiable, 'wantsNotification')
            || $notifiable->wantsNotification($this->getNotificationType(), 'database')) {
            return ['database'];
        }

        return [];
    }

    public function toDatabase(object $notifiable): array
    {
        return FilamentNotification::make()
            ->title($this->ticket->ticket_no.' — '.($this->answersReader
                ? __('ui.note_reply_title', ['name' => $this->author->employee?->name ?? $this->author->name])
                : ($this->author->employee?->name ?? $this->author->name)))
            ->body(Str::limit($this->body, 140))
            ->icon('heroicon-o-chat-bubble-left')
            ->iconColor('primary')
            ->actions([
                Action::make('view')
                    ->label(__('ui.ticket_detail'))
                    ->url($this->url())
                    ->markAsRead(),
            ])
            ->getDatabaseMessage();
    }
}
