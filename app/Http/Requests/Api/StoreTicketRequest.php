<?php

namespace App\Http\Requests\Api;

use App\Enums\FormFieldTypeEnum;
use App\Enums\TaskPriorityEnum;
use App\Models\Team;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Opening a request from the app: the same inputs as the panel's form.
 * Team, type and required custom fields are re-checked by the workflow
 * service; the type's own fields are validated here by their kind.
 */
class StoreTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('create_team::ticket');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge([
            'team_id' => ['required', 'integer', Rule::exists('teams', 'id')->where('is_active', true)->whereNull('deleted_at')],
            'priority' => ['required', Rule::enum(TaskPriorityEnum::class)],
            'title' => ['nullable', 'string', 'max:150'],
            'description' => ['required', 'string', 'min:10', 'max:10000'],
            'area_id' => ['nullable', 'integer', Rule::exists('areas', 'id')],
            'sub_area_id' => ['nullable', 'integer', Rule::exists('sub_areas', 'id')],
            'watchers' => ['nullable', 'array', 'max:20'],
            'watchers.*' => ['integer', 'distinct'],
            'notify_manager' => ['nullable', 'boolean'],
            'request_approval' => ['nullable', 'boolean'],
            'custom_fields' => ['nullable', 'array'],
            'attachments' => ['nullable', 'array', 'max:5'],
            'attachments.*' => ['file', 'max:10240', 'mimetypes:image/jpeg,image/png,image/webp,application/pdf'],
        ], $this->customFieldRules());
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function customFieldRules(): array
    {
        $fields = Team::query()->with('ticketType')->find($this->integer('team_id'))?->ticketType?->form_fields ?? [];

        return collect($fields)
            ->filter(fn (array $field): bool => filled($field['key'] ?? null))
            ->mapWithKeys(fn (array $field): array => ['custom_fields.'.$field['key'] => match (FormFieldTypeEnum::tryFrom($field['type'] ?? '')) {
                FormFieldTypeEnum::Number => ['nullable', 'numeric'],
                FormFieldTypeEnum::Date => ['nullable', 'date'],
                FormFieldTypeEnum::Checkbox => ['nullable', 'boolean'],
                FormFieldTypeEnum::Select => ['nullable', 'string', Rule::in($field['options'] ?? [])],
                FormFieldTypeEnum::Textarea => ['nullable', 'string', 'max:5000'],
                default => ['nullable', 'string', 'max:255'],
            }])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'team_id.required' => __('ui.request_team_required'),
            'team_id.exists' => __('ui.request_team_required'),
            'description.min' => __('ui.request_description_short'),
            'description.max' => __('ui.request_description_long'),
            'attachments.max' => __('ui.attachments_help'),
            'attachments.*.max' => __('ui.attachments_help'),
            'attachments.*.mimetypes' => __('ui.attachments_help'),
        ];
    }
}
