<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SetupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['code', 'name', 'role', 'reason'] as $field) {
            if (is_string($this->input($field))) {
                $value = trim($this->input($field));
                $this->merge([$field => $field === 'code' ? strtoupper($value) : $value]);
            }
        }
    }

    public function rules(): array
    {
        $reason = ['required', 'string', 'max:1000'];
        $version = ['required', 'integer', 'min:1'];
        $money = ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,15})(?:\.[0-9]{1,2})?$/D'];
        $list = ['q' => ['sometimes', 'string', 'max:160'], 'status' => ['sometimes', Rule::in(['active', 'inactive', 'all'])],
            'page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'between:1,100']];

        return match ($this->route()->getName()) {
            'departments.index' => $list,
            'services.index', 'staff.index' => $list + ['department_id' => ['sometimes', 'integer', 'exists:departments,id']],
            'services.prices.index' => ['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'between:1,100']],
            'departments.store' => ['code' => ['required', 'string', 'max:32', 'regex:/^[A-Z][A-Z0-9_]*$/D'],
                'name' => ['required', 'string', 'max:120'], 'day_shift' => ['required', 'boolean'], 'night_shift' => ['required', 'boolean']],
            'departments.update' => ['name' => ['sometimes', 'required', 'string', 'max:120'],
                'day_shift' => ['sometimes', 'required', 'boolean'], 'night_shift' => ['sometimes', 'required', 'boolean'],
                'version' => $version, 'reason' => $reason],
            'services.store' => ['department_id' => ['required', 'integer', 'exists:departments,id'],
                'code' => ['required', 'string', 'max:32', 'regex:/^[A-Z][A-Z0-9_]*$/D'], 'name' => ['required', 'string', 'max:160'], 'price' => $money,
                'unit' => ['sometimes', 'required', 'string', 'max:40'], 'category' => ['sometimes', 'nullable', 'string', 'max:120']],
            'services.update' => ['name' => ['required', 'string', 'max:160'], 'unit' => ['sometimes', 'required', 'string', 'max:40'],
                'category' => ['sometimes', 'nullable', 'string', 'max:120'], 'version' => $version, 'reason' => $reason],
            'services.prices.store' => ['amount' => $money, 'version' => $version, 'reason' => $reason],
            'staff.store' => ['department_id' => ['required', 'integer', 'exists:departments,id'],
                'name' => ['required', 'string', 'max:160'], 'role' => ['required', 'string', 'max:120']],
            'staff.update' => ['department_id' => ['sometimes', 'required', 'integer', 'exists:departments,id'],
                'name' => ['sometimes', 'required', 'string', 'max:160'], 'role' => ['sometimes', 'required', 'string', 'max:120'],
                'version' => $version, 'reason' => $reason],
            'departments.deactivate', 'departments.reactivate', 'services.deactivate', 'services.reactivate',
            'staff.deactivate', 'staff.reactivate' => ['version' => $version, 'reason' => $reason],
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
