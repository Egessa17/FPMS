<?php

namespace App\Http\Requests;

use App\Services\CorrectionService;
use App\Services\ShiftTotals;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class WorkflowRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $reason = ['required', 'string', 'max:1000'];
        $version = ['required', 'integer', 'min:1'];
        $change = ['version' => $version, 'reason' => $reason];
        $money = ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,15})(?:\.[0-9]{1,2})?$/D', 'not_in:0,0.0,0.00'];
        $paging = ['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'between:1,100']];
        $invoice = ['supplier_name' => ['required', 'string', 'max:160'], 'invoice_number' => ['required', 'string', 'max:100'],
            'invoice_date' => ['required', 'date_format:Y-m-d'], 'total' => $money, 'requisition_id' => ['nullable', 'integer', 'exists:requisitions,id'], 'reason' => $reason];

        return match ($this->route()->getName()) {
            'unlocks.store' => ['version' => $version, 'category' => ['required', Rule::in(CorrectionService::CATEGORIES)], 'private_note' => ['nullable', 'string', 'max:1000']],
            'unlocks.decide' => ['version' => $version, 'decision' => ['required', Rule::in(['approved', 'rejected'])],
                'decision_code' => ['required', Rule::in(CorrectionService::DECISIONS)]],
            'requisitions.store' => ['department_id' => ['required', 'integer', 'exists:departments,id'], 'item' => ['required', 'string', 'max:250'],
                'requester_name' => ['required', 'string', 'max:160'], 'amount' => $money, 'reason' => $reason],
            'requisitions.decide' => $change + ['decision' => ['required', Rule::in(['approved', 'rejected'])]],
            'requisitions.pay' => $change + ['shift_id' => ['required', 'integer', 'exists:shifts,id'], 'shift_version' => $version,
                'invoice_id' => ['nullable', 'integer', 'exists:supplier_invoices,id'], 'amount' => $money,
                'channel' => ['required', Rule::in(array_slice(ShiftTotals::CHANNELS, 0, 4))], 'idempotency_key' => ['required', 'uuid']],
            'payments.void' => $change + ['shift_version' => $version],
            'invoices.store' => $invoice,
            'invoices.update' => $invoice + ['version' => $version],
            'invoices.attach' => $change + ['file' => ['required', 'file', 'mimetypes:application/pdf,image/jpeg,image/png', 'max:2048']],
            'shifts.review' => $change,
            'requisitions.summary' => ['date' => ['required', 'date_format:Y-m-d']],
            'unlocks.index','requisitions.index' => $paging + ['status' => ['sometimes', Rule::in($this->routeIs('unlocks.index') ? ['pending', 'approved', 'rejected', 'completed'] : ['pending', 'approved', 'rejected'])]],
            'invoices.index','workflows.notices','shifts.revisions' => $paging,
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
