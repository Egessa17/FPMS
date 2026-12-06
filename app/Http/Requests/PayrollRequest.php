<?php

namespace App\Http\Requests;

use App\Services\TreasuryService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class PayrollRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $money = ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,15})(?:\.[0-9]{1,2})?$/D'];
        $positive = [...$money, 'not_in:0,0.0,0.00'];
        $reason = ['required', 'string', 'max:1000'];
        $version = ['required', 'integer', 'min:1'];
        $change = ['version' => $version, 'reason' => $reason];
        $paging = ['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'between:1,100']];
        $payment = ['shift_id' => ['required', 'integer', 'exists:shifts,id'], 'shift_version' => $version, 'amount' => $positive,
            'channel' => ['required', Rule::in(TreasuryService::CHANNELS)], 'reference' => ['required', 'string', 'max:160'],
            'idempotency_key' => ['required', 'uuid'], 'reason' => $reason];

        return match ($this->route()->getName()) {
            'payprofiles.save' => ['version' => ['required', 'integer', 'min:0'], 'monthly_salary' => $money,
                'tax_residency' => ['required', Rule::in(['resident', 'non_resident'])], 'tax_mode' => ['required', Rule::in(['primary', 'secondary'])],
                'nssf_eligible' => ['required', 'boolean'], 'nssf_reason' => ['nullable', 'required_if:nssf_eligible,false,0', 'string', 'max:1000'],
                'bank_name' => ['nullable', 'string', 'max:160'], 'bank_account' => ['nullable', 'string', 'max:80'], 'reason' => $reason],
            'payroll.store' => ['month' => ['required', 'date_format:Y-m'], 'reason' => $reason],
            'payroll.lines.save' => $change + ['allowance' => $money, 'advance_recovery' => $money, 'medical_deduction' => $money, 'local_service_tax' => $money],
            'payroll.lines.remove','payroll.submit' => $change,
            'payroll.decide','loans.decide' => $change + ['decision' => ['required', Rule::in(['approved', 'rejected'])]],
            'loans.store' => ['director_id' => ['required', 'integer', 'exists:users,id'], 'description' => ['required', 'string', 'max:250'],
                'opening_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Africa/Kampala')->toDateString()], 'opening_principal' => $money, 'reason' => $reason],
            'loans.entries' => $payment + ['version' => $version, 'kind' => ['required', Rule::in(['loan_received', 'loan_repaid'])]],
            'advances.store' => $payment,
            'payroll.pay' => $payment + ['version' => $version, 'kind' => ['required', Rule::in(['payroll_net', 'payroll_paye', 'payroll_nssf', 'payroll_lst'])],
                'staff_member_id' => ['required_if:kind,payroll_net', 'prohibited_unless:kind,payroll_net', 'integer', 'exists:staff_members,id']],
            'treasury.void' => ['shift_version' => $version, 'reason' => $reason],
            'payroll.index' => $paging + ['status' => ['sometimes', Rule::in(['draft', 'submitted', 'approved', 'rejected'])]],
            'payroll.expenses' => $paging + ['month' => ['sometimes', 'date_format:Y-m']],
            'loans.index','loans.directors','payroll.rates','payprofiles.index' => $paging,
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
