<?php

namespace App\Http\Requests\Api;

use App\Enums\ExemptionReasonEnum;
use App\Enums\HoldReasonEnum;
use App\Enums\RejectionReasonEnum;
use App\Services\TicketActionRules as Actions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Inputs of each step, as on the panel's forms. Whether the person may take
 * the step is decided by TicketActionRules in the controller.
 */
class TicketActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('view_team::ticket');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $text = ['string', 'max:5000'];

        return match ($this->route('action')) {
            Actions::ASSIGN => ['employee_id' => ['required', 'integer'], 'note' => ['nullable', ...$text]],
            Actions::HOLD => [
                'reason' => ['required', Rule::enum(HoldReasonEnum::class)],
                'note' => [Rule::requiredIf($this->input('reason') === HoldReasonEnum::AwaitingApproval->value), 'nullable', ...$text],
            ],
            Actions::RESOLVE => [
                'note' => ['required', ...$text],
                'topic_id' => ['nullable', 'integer'],
                'area_id' => ['nullable', 'integer'],
                'sub_area_id' => ['nullable', 'integer'],
            ],
            Actions::CONFIRM => [
                'satisfaction' => ['nullable', 'integer', 'between:1,5'],
                'comment' => [Rule::requiredIf(in_array((int) $this->input('satisfaction'), [1, 2], true)), 'nullable', ...$text],
            ],
            Actions::REJECT_RESOLUTION, Actions::REOPEN, Actions::CANCEL => ['reason' => ['required', ...$text]],
            Actions::COMMENT => ['note' => ['required', ...$text]],
            Actions::TRANSFER => ['team_id' => ['required', 'integer'], 'reason' => ['required', ...$text]],
            Actions::REJECT => ['reason' => ['required', Rule::enum(RejectionReasonEnum::class)], 'note' => ['nullable', ...$text]],
            Actions::REQUEST_EXEMPTION => ['reason' => ['required', Rule::enum(ExemptionReasonEnum::class)], 'note' => ['required', ...$text]],
            Actions::ADD_WATCHERS => [
                'watchers' => [Rule::requiredIf(! $this->boolean('notify_manager')), 'nullable', 'array', 'max:20'],
                'watchers.*' => ['integer', 'distinct'],
                'notify_manager' => ['nullable', 'boolean'],
            ],
            Actions::REMOVE_WATCHER => ['employee_id' => ['required', 'integer']],
            default => [],
        };
    }
}
