<?php

namespace App\Http\Requests\Api;

use App\Enums\ExemptionReasonEnum;
use App\Enums\RejectionReasonEnum;
use App\Services\TicketActionRules as Actions;
use App\Support\MobileClient;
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
                'reason' => ['required', 'string', Rule::exists('hold_reasons', 'code')->where('is_active', true)],
                // An app not updated yet may send no note: it is written in for it.
                'note' => [MobileClient::knowsStepsV2($this) ? 'required' : 'nullable', ...$text],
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
            Actions::REJECT_RESOLUTION, Actions::REOPEN, Actions::CANCEL, Actions::RELEASE, Actions::DECLINE_APPROVAL => ['reason' => ['required', ...$text]],
            Actions::APPROVE => ['note' => ['nullable', ...$text], 'escalate' => ['nullable', 'boolean']],
            Actions::OVERRIDE_APPROVAL => ['decision' => ['required', Rule::in(['approve', 'decline'])], 'reason' => ['required', ...$text], 'escalate' => ['nullable', 'boolean']],
            // parent_id: the note answered (the hold's history_id answers the hold).
            Actions::COMMENT => ['note' => ['required', ...$text], 'parent_id' => ['nullable', 'integer']],
            Actions::EDIT_NOTE => ['history_id' => ['required', 'integer'], 'note' => ['required', ...$text]],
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
