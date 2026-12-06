<?php

namespace App\Http\Requests;

use App\Services\OperationsService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class OperationsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $paging = ['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'between:1,100']];
        $range = ['from' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.now('Africa/Kampala')->subDays(config('operations.retention_days'))->toDateString()],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:'.now('Africa/Kampala')->toDateString()]];
        $reason = ['required', 'string', 'max:1000'];

        return match ($this->route()->getName()) {
            'operations.logs' => $range + $paging + ['type' => ['required', Rule::in(['security', 'user', 'error', 'activity'])]],
            'operations.pdf' => $range + ['type' => ['required', Rule::in(['security', 'user', 'error', 'activity', 'vulnerability'])]],
            'operations.incidents' => $paging + ['status' => ['sometimes', Rule::in(['open', 'closed'])]],
            'operations.close' => ['version' => ['required', 'integer', 'min:1'], 'resolution_code' => ['required', Rule::in(OperationsService::RESOLUTIONS)], 'reason' => $reason],
            'operations.block' => ['ip' => ['required', 'ip'], 'hours' => ['required', 'integer', 'between:1,168'], 'reason' => $reason],
            'operations.unblock' => ['reason' => $reason],
            'operations.blocks','operations.scans','operations.backups' => $paging,
            'operations.client' => ['code' => ['required', Rule::in(['render_failed', 'network_failed', 'unhandled_error'])],
                'component' => ['required', Rule::in(['app', 'auth', 'setup', 'shifts', 'payroll', 'reports'])]],
            default => [],
        };
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            foreach (array_diff(array_keys($this->all()), array_keys($this->rules())) as $field) {
                $validator->errors()->add($field, 'This field is not accepted for this operation.');
            }
        });
    }
}
