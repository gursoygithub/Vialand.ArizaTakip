<?php

namespace App\Http\Resources;

use App\Enums\TaskStatusEnum;
use App\Models\Ticket;
use App\Support\MobileClient;
use App\Support\RichText;
use App\Support\SlaSummary;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * A request in a list: what a list row needs, nothing more.
 *
 * @mixin Ticket
 */
class TicketListResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ticket_no' => $this->ticket_no,
            'title' => $this->title,
            // An app not updated yet knows statuses 10–17 only: a request waiting
            // for approval reaches it as 10 with its own label.
            'status' => $this->status === TaskStatusEnum::PENDING_APPROVAL && ! MobileClient::knowsStepsV2($request)
                ? ['value' => TaskStatusEnum::OPEN->value, 'label' => $this->status->getLabel()]
                : ApiEnum::of($this->status),
            'priority' => ApiEnum::of($this->priority),
            'ticket_type' => $this->ticketType ? ['id' => $this->ticketType->id, 'name' => $this->ticketType->name, 'color' => $this->ticketType->color] : null,
            'team' => $this->team ? ['id' => $this->team->id, 'name' => $this->team->name] : null,
            'assignee' => $this->employee ? ['id' => $this->employee->id, 'name' => $this->employee->name] : null,
            'requester' => $this->createdBy?->employee?->name ?? $this->createdBy?->name,
            'summary' => Str::limit(RichText::plain($this->description), 140),
            'assignee_label' => $this->employee?->name ?? ($this->isLive() ? __('ui.request_in_pool') : null),
            'sla' => SlaSummary::for($this->resource)->toArray(),
            // List only: all notes, and those the user has not seen.
            'notes_count' => $this->whenHas('notes_count'),
            'new_notes_count' => $this->whenHas('new_notes_count'),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
