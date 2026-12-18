<?php

namespace App\Filament\Resources\TeamTicketResource\Pages;

use App\Enums\TaskPriorityEnum;
use App\Exceptions\TicketWorkflowException;
use App\Filament\Resources\TeamTicketResource;
use App\Models\Employee;
use App\Models\Team;
use App\Models\TicketType;
use App\Services\ApprovalService;
use App\Services\TicketWorkflowService;
use App\Support\RequesterManagers;
use App\Support\RichText;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;

class CreateTeamTicket extends CreateRecord
{
    protected static string $resource = TeamTicketResource::class;

    protected static bool $canCreateAnother = false;

    public function getTitle(): string
    {
        return __('ui.new_request');
    }

    public function mount(): void
    {
        parent::mount();

        $type = request()->integer('type');

        if ($type && TicketType::active()->whereKey($type)->exists()) {
            // Only the type: fill() would drop the defaults (priority Orta).
            $this->data['ticket_type_id'] = $type;
            $this->data['custom_fields'] = TeamTicketResource::blankCustomFields($type);
        }
    }

    /**
     * The requester's HR managers for "Yöneticimi bilgilendir", worked out
     * once per request.
     *
     * @return array{reachable: Collection<int, Employee>, unreachable: Collection<int, Employee>}
     */
    #[Computed]
    public function requesterManagers(): array
    {
        return RequesterManagers::for(auth()->user());
    }

    /**
     * The button (and Enter) first checks the form, then asks for a last
     * look: the SLA clock starts the moment the request is opened, so a
     * wrong team or priority should be caught here.
     */
    public function create(bool $another = false): void
    {
        $this->form->validate();

        $this->mountAction('confirmCreate');
    }

    public function confirmCreateAction(): Action
    {
        return Action::make('confirmCreate')
            ->requiresConfirmation()
            ->modalIcon('heroicon-o-paper-airplane')
            ->modalIconColor('primary')
            ->modalHeading(__('ui.request_confirm_heading'))
            ->modalDescription(fn (): HtmlString => $this->confirmationSummary())
            ->modalSubmitActionLabel(__('ui.request_confirm_submit'))
            ->modalCancelActionLabel(__('ui.request_confirm_back'))
            ->action(fn () => $this->openConfirmed());
    }

    /**
     * A rule the server finds only now (e.g. a CC without a company e-mail)
     * closes the modal, so the message shows under its field.
     */
    private function openConfirmed(): void
    {
        try {
            parent::create();
        } catch (ValidationException $exception) {
            $this->unmountAction();

            throw $exception;
        }
    }

    private function confirmationSummary(): HtmlString
    {
        $data = $this->data ?? [];
        $team = Team::query()->with('ticketType')->find($data['team_id'] ?? null);
        $priority = ($data['priority'] ?? null) instanceof TaskPriorityEnum
            ? $data['priority']
            : TaskPriorityEnum::tryFrom((int) ($data['priority'] ?? 0));

        $informed = Employee::query()->whereKey((array) ($data['watchers'] ?? []))->orderBy('name')->pluck('name');

        if (! empty($data['notify_manager'])) {
            $informed = $informed->merge($this->requesterManagers['reachable']->pluck('name'));
        }

        $levels = $team ? app(ApprovalService::class)->levelsFor($team, (array) ($data['custom_fields'] ?? []), (bool) ($data['request_approval'] ?? false)) : 0;
        $approvers = collect($levels > 0 ? app(ApprovalService::class)->preview(auth()->user(), $levels) : [])
            ->map(fn (array $level): string => $level['names'] === [] ? __('ui.approval_admins') : implode(', ', $level['names']))
            ->implode(' → ');

        $rows = [
            __('ui.request_title') => filled($data['title'] ?? null) ? trim($data['title']) : null,
            __('ui.ticket_type') => $team?->ticketType?->name,
            __('ui.team') => $team?->name,
            __('ui.priority') => $priority?->getLabel(),
            __('ui.request_confirm_informed') => $informed->unique()->implode(', ') ?: __('ui.request_confirm_nobody'),
            ...($levels > 0 ? [__('ui.request_confirm_approval') => $approvers] : []),
        ];

        $lines = collect($rows)->map(fn (?string $value, string $label): string => '<strong>'.e($label).':</strong> '.e($value ?? '—'))->implode('<br>');

        return new HtmlString($lines.'<br><br>'.e(__($levels > 0 ? 'ui.request_confirm_note_approval' : 'ui.request_confirm_note')));
    }

    /**
     * Opening goes through the workflow service so the SLA cycle starts and
     * every rule (active team, required fields) is enforced server-side.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $team = Team::query()->active()->find($data['team_id'] ?? null);

        if (! $team || (int) $team->ticket_type_id !== (int) ($data['ticket_type_id'] ?? 0)) {
            throw ValidationException::withMessages(['data.team_id' => __('ui.request_team_required')]);
        }

        $allowedKeys = collect($team->ticketType->form_fields ?? [])->pluck('key')->all();
        $customFields = array_intersect_key($data['custom_fields'] ?? [], array_flip($allowedKeys));
        $priority = $data['priority'] instanceof TaskPriorityEnum
            ? $data['priority']
            : TaskPriorityEnum::from((int) $data['priority']);

        try {
            return app(TicketWorkflowService::class)->open(
                auth()->user(),
                $team,
                $priority,
                RichText::clean($data['description']),
                $customFields,
                array_filter([
                    'title' => filled($data['title'] ?? null) ? trim($data['title']) : null,
                    'area_id' => $data['area_id'] ?? null,
                    'sub_area_id' => $data['sub_area_id'] ?? null,
                ]),
                $data['watchers'] ?? [],
                (bool) ($data['notify_manager'] ?? false),
                (bool) ($data['request_approval'] ?? false),
            );
        } catch (TicketWorkflowException $exception) {
            throw ValidationException::withMessages(['data.'.($exception->field ?? 'team_id') => $exception->getMessage()]);
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return __('ui.request_created', ['no' => $this->getRecord()->ticket_no]);
    }
}
