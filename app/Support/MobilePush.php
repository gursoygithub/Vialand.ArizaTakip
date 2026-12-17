<?php

namespace App\Support;

use App\Enums\TeamTicketEventEnum;
use App\Filament\Resources\TeamTicketResource;
use App\Models\Ticket;
use App\Services\TicketWorkflowService;

/**
 * What the phone app shows for a request event. It lands on the lock
 * screen, so it never carries the request's text or a person's name.
 */
final readonly class MobilePush
{
    private function __construct(
        public string $title,
        public string $body,
        public string $type,
        public Ticket $ticket,
    ) {}

    public static function forEvent(TeamTicketEventEnum $event, Ticket $ticket, ?string $audience = null): self
    {
        return new self(
            match ($event) {
                TeamTicketEventEnum::SlaWarning, TeamTicketEventEnum::ResponseWarning => __('ui.push_sla_risk', ['no' => $ticket->ticket_no]),
                TeamTicketEventEnum::SlaBreached, TeamTicketEventEnum::ResponseBreached => __('ui.push_sla_breached', ['no' => $ticket->ticket_no]),
                default => $event->title($audience).': '.$ticket->ticket_no,
            },
            self::remaining($event, $ticket) ?? $event->description($audience),
            match ($event) {
                TeamTicketEventEnum::ResponseWarning => 'sla_response_risk',
                TeamTicketEventEnum::ResponseBreached => 'sla_response_breached',
                TeamTicketEventEnum::SlaWarning => 'sla_resolution_risk',
                TeamTicketEventEnum::SlaBreached => 'sla_resolution_breached',
                default => $event->value,
            },
            $ticket,
        );
    }

    public static function comment(Ticket $ticket): self
    {
        return new self(__('ui.push_comment').': '.$ticket->ticket_no, __('ui.push_comment_desc'), 'comment', $ticket);
    }

    /**
     * FCM accepts only strings in data.
     *
     * @return array{source: string, type: string, ticket_id: string, ticket_no: string}
     */
    public function data(): array
    {
        return [
            'source' => 'ticket',
            'type' => $this->type,
            'ticket_id' => (string) $this->ticket->id,
            'ticket_no' => (string) $this->ticket->ticket_no,
        ];
    }

    private static function remaining(TeamTicketEventEnum $event, Ticket $ticket): ?string
    {
        $workflow = app(TicketWorkflowService::class);
        $cycle = $ticket->currentCycle()->with('workCalendar')->first();

        if ($cycle === null) {
            return null;
        }

        [$minutes, $key] = match ($event) {
            TeamTicketEventEnum::SlaWarning => [$workflow->remainingWorkingMinutes($cycle), 'ui.push_resolution_left'],
            TeamTicketEventEnum::ResponseWarning => [$workflow->remainingResponseMinutes($cycle), 'ui.push_response_left'],
            default => [0, ''],
        };

        return $minutes > 0 ? __($key, ['time' => TeamTicketResource::workingDuration($minutes)]) : null;
    }
}
