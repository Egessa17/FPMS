<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $reason = ['required', 'string', 'max:1000'];

        return match ($this->route()->getName()) {
            'reports.store' => ['period' => ['required', Rule::in(['shift', 'daily', 'weekly', 'fortnightly', 'monthly', 'quarterly', 'half_year', 'annual'])],
                'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before:2200-01-01'],
                'scope' => ['required', Rule::in(['day', 'night', 'daily'])],
                'comparison' => ['sometimes', Rule::in(['none', 'previous_period', 'same_period_last_year', 'day_vs_night', 'departments'])],
                'department_ids' => ['required_if:comparison,departments', 'prohibited_unless:comparison,departments', 'array', 'size:2'],
                'department_ids.*' => ['integer', 'distinct', 'exists:departments,id'], 'reason' => $reason],
            'reports.refresh' => ['reason' => $reason],
            'reports.export' => ['format' => ['required', Rule::in(['pdf', 'xlsx'])], 'reason' => $reason],
            'reports.index' => ['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'between:1,100']],
            default => [],
        };
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            foreach (array_diff(array_keys($this->all()), array_keys($this->rules())) as $field) {
                $validator->errors()->add($field, 'This field is not accepted for this operation.');
            }
            if ($this->input('comparison') === 'day_vs_night' && ($this->input('scope') !== 'daily' || $this->input('period') === 'shift')) {
                $validator->errors()->add('scope', 'Day versus Night requires Daily scope and a period of at least one day.');
            }
        });
    }
}
