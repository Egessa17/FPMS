<?php

namespace App\Services;

use App\Exceptions\ShiftException;
use App\Models\Department;
use App\Models\Requisition;
use App\Models\Shift;
use App\Models\SupplierInvoice;
use App\Support\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class PurchasingService
{
    public function __construct(private AuditLogger $audit, private ShiftTotals $totals) {}

    public function submit(int $actor, array $data): Requisition
    {
        return DB::transaction(function () use ($actor, $data) {
            CorrectionService::lock();
            $department = Department::whereKey($data['department_id'])->lockForUpdate()->firstOrFail();
            if (! $department->is_active) {
                throw new ShiftException('DEPARTMENT_INACTIVE', 'Choose an active department.', 422);
            }
            $record = Requisition::create($data + ['department_name' => $department->name, 'submitted_by' => $actor])->refresh();
            $this->audit->record($actor, 'requisition.submitted', 'requisition', (string) $record->id, null, $record->toArray(), $data['reason']);
            CorrectionService::notify('director', 'requisition.submitted', $record->id);

            return $record;
        }, 3);
    }

    public function decide(int $actor, int $id, array $data): Requisition
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            CorrectionService::lock();
            $record = Requisition::whereKey($id)->lockForUpdate()->firstOrFail();
            CorrectionService::version($record->version, $data['version']);
            if ($record->status !== 'pending') {
                throw new ShiftException('ALREADY_DECIDED', 'This requisition has already been decided.');
            }
            if ($record->submitted_by === $actor) {
                throw new ShiftException('SELF_APPROVAL', 'Another Director must decide this requisition.', 403);
            }
            $before = $record->toArray();
            $record->fill(['status' => $data['decision'], 'version' => $record->version + 1, 'decided_by' => $actor,
                'decision_reason' => $data['reason'], 'decided_at' => now()])->save();
            $this->audit->record($actor, 'requisition.'.$data['decision'], 'requisition', (string) $id, $before, $record->toArray(), $data['reason']);
            CorrectionService::notify('administrator', 'requisition.'.$data['decision'], $id);

            return $record;
        }, 3);
    }

    public static function paid(string $field, int $id): string
    {
        $query = DB::table('requisition_payments as p')->where('p.'.$field, $id)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payment_voids as v')->whereColumn('v.payment_id', 'p.id'));

        return Money::from((string) $query->sum('amount'))->amount;
    }

    private function editable(int $id, int $version): Shift
    {
        CorrectionService::guard($id);
        $shift = Shift::whereKey($id)->lockForUpdate()->firstOrFail();
        CorrectionService::version($shift->version, $version);
        if (! in_array($shift->status, ['draft', 'reopened'], true)) {
            throw new ShiftException('SHIFT_CLOSED', 'Unlock the original shift before correcting a closed payment.');
        }

        return $shift;
    }

    public function pay(int $actor, int $id, array $data): array
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            CorrectionService::lock();
            $intent = ['requisition_id' => $id, 'shift_id' => (int) $data['shift_id'], 'invoice_id' => isset($data['invoice_id']) ? (int) $data['invoice_id'] : null,
                'amount' => Money::from($data['amount'])->amount, 'channel' => $data['channel'], 'reason' => $data['reason']];
            $hash = hash('sha256', json_encode($intent, JSON_THROW_ON_ERROR));
            $existing = DB::table('requisition_payments')->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing) {
                if (! hash_equals($existing->request_hash, $hash)) {
                    throw new ShiftException('IDEMPOTENCY_CONFLICT', 'This payment key was used for different details.');
                }

                return self::receipt($existing->id);
            }
            $record = Requisition::whereKey($id)->lockForUpdate()->firstOrFail();
            CorrectionService::version($record->version, $data['version']);
            if ($record->status !== 'approved') {
                throw new ShiftException('APPROVAL_REQUIRED', 'A Director must approve the requisition before payment.');
            }
            $shift = $this->editable($data['shift_id'], $data['shift_version']);
            $total = ShiftTotals::add(self::paid('requisition_id', $id), $intent['amount']);
            if (bccomp($total, $record->amount, 2) > 0) {
                throw new ShiftException('EXCESS_PAYMENT', 'Payments cannot exceed the approved requisition amount.', 422);
            }
            if ($intent['invoice_id']) {
                $invoice = SupplierInvoice::whereKey($intent['invoice_id'])->lockForUpdate()->firstOrFail();
                if ($invoice->requisition_id !== $id) {
                    throw new ShiftException('INVOICE_MISMATCH', 'Choose an invoice linked to this requisition.', 422);
                }
                if (bccomp(ShiftTotals::add(self::paid('invoice_id', $invoice->id), $intent['amount']), $invoice->total, 2) > 0) {
                    throw new ShiftException('EXCESS_INVOICE_PAYMENT', 'Payments cannot exceed the invoice total.', 422);
                }
            }
            $payment = DB::table('requisition_payments')->insertGetId($intent + ['idempotency_key' => $data['idempotency_key'],
                'request_hash' => $hash, 'paid_by' => $actor, 'created_at' => now()]);
            DB::table('shift_movements')->insert(['shift_id' => $shift->id, 'payment_id' => $payment, 'kind' => 'expense',
                'channel' => $intent['channel'], 'amount' => $intent['amount'], 'description' => 'Requisition #'.$id.' payment',
                'reason' => $data['reason'], 'created_at' => now(), 'updated_at' => now()]);
            $shift->increment('version');
            $record->increment('version');
            $this->totals->calculate($shift);
            $this->audit->record($actor, 'requisition.paid', 'requisition', (string) $id, null, ['payment_id' => $payment] + $intent, $data['reason']);
            CorrectionService::notify('director', 'requisition.paid', $id);

            return self::receipt($payment);
        }, 3);
    }

    public static function receipt(int $id): array
    {
        $payment = DB::table('requisition_payments')->where('id', $id)->firstOrFail();
        $result = (array) $payment;
        unset($result['request_hash']);
        $result['void'] = DB::table('payment_voids')->where('payment_id', $id)->first();

        return $result;
    }

    public function void(int $actor, int $id, int $paymentId, array $data): array
    {
        return DB::transaction(function () use ($actor, $id, $paymentId, $data) {
            CorrectionService::lock();
            $record = Requisition::whereKey($id)->lockForUpdate()->firstOrFail();
            CorrectionService::version($record->version, $data['version']);
            $payment = DB::table('requisition_payments')->where('requisition_id', $id)->where('id', $paymentId)->firstOrFail();
            if (DB::table('payment_voids')->where('payment_id', $paymentId)->exists()) {
                throw new ShiftException('PAYMENT_ALREADY_VOID', 'This payment entry has already been voided.');
            }
            $shift = $this->editable($payment->shift_id, $data['shift_version']);
            DB::table('payment_voids')->insert(['payment_id' => $paymentId, 'voided_by' => $actor, 'reason' => $data['reason'], 'created_at' => now()]);
            DB::table('shift_movements')->where('payment_id', $paymentId)->delete();
            $shift->increment('version');
            $record->increment('version');
            $this->totals->calculate($shift);
            $this->audit->record($actor, 'payment.voided', 'requisition_payment', (string) $paymentId, (array) $payment, ['voided' => true], $data['reason']);
            CorrectionService::notify('director', 'payment.voided', $id);

            return self::receipt($paymentId);
        }, 3);
    }

    public function invoice(int $actor, array $data, ?int $id = null): SupplierInvoice
    {
        return DB::transaction(function () use ($actor, $data, $id) {
            CorrectionService::lock();
            $record = $id ? SupplierInvoice::whereKey($id)->lockForUpdate()->firstOrFail() : new SupplierInvoice;
            $before = $id ? $record->toArray() : null;
            if ($id) {
                CorrectionService::version($record->version, $data['version']);
                if (DB::table('requisition_payments')->where('invoice_id', $id)->exists()) {
                    throw new ShiftException('INVOICE_LOCKED', 'Invoice details are locked once a payment has been recorded.');
                }
            }
            $duplicate = SupplierInvoice::whereRaw('lower(supplier_name) = lower(?) AND lower(invoice_number) = lower(?)',
                [$data['supplier_name'], $data['invoice_number']])->when($id, fn ($q) => $q->where('id', '<>', $id))->exists();
            if ($duplicate) {
                throw new ShiftException('INVOICE_EXISTS', 'This supplier invoice number already exists.');
            }
            $values = array_diff_key($data, ['version' => true]);
            $record->fill($values + ($id ? ['version' => $record->version + 1] : ['created_by' => $actor]))->save();
            $record->refresh();
            $this->audit->record($actor, $id ? 'invoice.updated' : 'invoice.created', 'supplier_invoice', (string) $record->id, $before, $record->toArray(), $data['reason']);

            return $record;
        }, 3);
    }

    public function attach(int $actor, int $id, array $data, UploadedFile $file): SupplierInvoice
    {
        $bytes = $file->get();
        $path = (string) Str::uuid().'.enc';
        Storage::disk('invoices')->put($path, Crypt::encryptString($bytes));
        try {
            return DB::transaction(function () use ($actor, $id, $data, $file, $bytes, $path) {
                CorrectionService::lock();
                $invoice = SupplierInvoice::whereKey($id)->lockForUpdate()->firstOrFail();
                CorrectionService::version($invoice->version, $data['version']);
                if (DB::table('invoice_attachments')->where('invoice_id', $id)->count() >= 10) {
                    throw new ShiftException('ATTACHMENT_LIMIT', 'An invoice can have up to ten attachments.', 422);
                }
                $attachment = DB::table('invoice_attachments')->insertGetId(['invoice_id' => $id, 'path' => $path,
                    'mime' => $file->getMimeType(), 'byte_size' => strlen($bytes), 'sha256' => hash('sha256', $bytes),
                    'uploaded_by' => $actor, 'created_at' => now()]);
                $invoice->increment('version');
                $this->audit->record($actor, 'invoice.attachment_added', 'supplier_invoice', (string) $id, null,
                    ['attachment_id' => $attachment, 'sha256' => hash('sha256', $bytes)], $data['reason']);

                return $invoice;
            }, 3);
        } catch (\Throwable $exception) {
            Storage::disk('invoices')->delete($path);
            throw $exception;
        }
    }
}
