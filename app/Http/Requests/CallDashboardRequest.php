<?php

namespace App\Http\Requests;

use App\Services\CallDashboardService;
use App\Support\Localization\ValidationMessages;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CallDashboardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return userCheckPermission('call_dashboard_view');
    }

    public function rules(): array
    {
        return [
            'filter' => ['sometimes', 'array'],
            'filter.dateRange' => [
                'sometimes',
                'nullable',
                'array',
                'size:2',
                function ($attribute, $value, $fail) {
                    if (! is_array($value) || count($value) !== 2) {
                        return;
                    }
                    $start = strtotime((string) $value[0]);
                    $end = strtotime((string) $value[1]);
                    if ($start === false || $end === false) {
                        return;
                    }
                    if (($end - $start) > 366 * 86400) {
                        $fail(__('The date range may not exceed :days days.', ['days' => 366]));
                    }
                },
            ],
            'filter.dateRange.0' => ['required_with:filter.dateRange', 'date'],
            'filter.dateRange.1' => ['required_with:filter.dateRange', 'date', 'after_or_equal:filter.dateRange.0'],
            'filter.direction' => ['sometimes', 'nullable', 'string', Rule::in(CallDashboardService::DIRECTIONS)],
            'filter.call_center_queue_uuid' => ['sometimes', 'nullable', 'uuid'],
            'filter.ring_group_uuid' => ['sometimes', 'nullable', 'uuid'],
            'filter.extension_uuid' => ['sometimes', 'nullable', 'uuid'],
            'filter.status' => ['sometimes', 'nullable', 'string', Rule::in(CallDashboardService::STATUS_FILTERS)],
        ];
    }

    public function messages(): array
    {
        return ValidationMessages::common() + [
            'size.array' => __('The :attribute must contain :size items.'),
        ];
    }

    public function attributes(): array
    {
        return [
            'filter' => __('Filters'),
            'filter.dateRange' => __('Date range'),
            'filter.dateRange.0' => __('Start date'),
            'filter.dateRange.1' => __('End date'),
            'filter.direction' => __('Direction'),
            'filter.call_center_queue_uuid' => __('Queue'),
            'filter.ring_group_uuid' => __('Ring group'),
            'filter.extension_uuid' => __('Extension'),
            'filter.status' => __('Outcome'),
        ];
    }
}
