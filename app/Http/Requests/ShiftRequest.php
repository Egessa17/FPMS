<?php

namespace App\Http\Requests;

use App\Services\ShiftTotals;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ShiftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $money = ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,15})(?:\\.[0-9]{1,2})?$/D'];
        $quantity = ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,8})(?:\\.[0-9]{1,3})?$/D'];
        $change = ['version' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:1000']];
        $date = ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Africa/Kampala')->toDateString()];
        $paging = ['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'between:1,100']];
        $line = ['service_id' => ['required', 'integer', 'exists:services,id'], 'quantity' => [...$quantity, 'not_in:0,0.0,0.00,0.000'],
            'unit_price' => ['sometimes', ...$money], 'splits' => ['required', 'array:'.implode(',', ShiftTotals::CHANNELS)]];
        foreach (ShiftTotals::CHANNELS as $channel) {
            $line['splits.'.$channel] = $quantity;
        }

        return match ($this->route()->getName()) {
            'openings.store' => ['business_date' => $date, 'cash' => $money, 'debt' => $money, 'reason' => ['required', 'string', 'max:1000']],
            'openings.decide' => $change + ['decision' => ['required', Rule::in(['approved', 'rejected'])]],
            'shifts.store' => ['business_date' => $date, 'period' => ['required', Rule::in(['day', 'night'])]],
            'shifts.index' => $paging + ['status' => ['sometimes', Rule::in(['draft', 'reopened', 'closed'])], 'business_date' => ['sometimes', 'date_format:Y-m-d']],
            'openings.index','shifts.notices' => $paging,
            'shifts.lines.store','shifts.lines.update' => $change + $line,
            'shifts.roster' => $change + ['staff_ids' => ['present', 'array', 'max:500'], 'staff_ids.*' => ['required', 'integer', 'distinct', 'exists:staff_members,id']],
            'shifts.movements.store' => $change + ['kind' => ['required', Rule::in(['expense', 'debt_recovery'])],
                'channel' => ['required', Rule::in(array_slice(ShiftTotals::CHANNELS, 0, 4))],
                'amount' => [...$money, 'not_in:0,0.0,0.00'], 'description' => ['required', 'string', 'max:250']],
            'shifts.reconcile' => $change + ['cash_counted' => $money, 'banked' => $money,
                'bank_reference' => ['nullable', 'string', 'max:160'], 'variance_reason' => ['nullable', 'string', 'max:1000']],
            'shifts.lines.destroy','shifts.movements.destroy','shifts.close' => $change,
            default => [],
        };
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $allowed = array_unique(array_map(fn ($key) => explode('.', $key)[0], array_keys($this->rules())));
            foreach (array_diff(array_keys($this->all()), $allowed) as $field) {
                $validator->errors()->add($field, 'This field is not accepted for this operation.');
            }
        });
    }
}
