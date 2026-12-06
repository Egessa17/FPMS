<?php

namespace App\Services;

use App\Exceptions\ShiftException;
use App\Models\Department;
use App\Models\FinancialOpening;
use App\Models\Service;
use App\Models\Shift;
use App\Models\StaffMember;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

final class ShiftService
{
    public function __construct(private AuditLogger $audit, private ShiftTotals $totals) {}

    private function lock(): void
    {
        DB::select('SELECT pg_advisory_xact_lock(7420193)');
    }

    public function submitOpening(int $actor, array $data): FinancialOpening
    {
        return DB::transaction(function () use ($actor, $data) {
            $this->lock();
            if (FinancialOpening::whereIn('status', ['pending', 'approved'])->exists()) {
                throw new ShiftException('OPENING_EXISTS', 'An opening balance is already pending or approved.');
            }
            $opening = FinancialOpening::create($data + ['submitted_by' => $actor])->refresh();
            $this->audit->record($actor, 'opening.submitted', 'financial_opening', (string) $opening->id, null, $opening->toArray(), $data['reason']);

            return $opening;
        }, 3);
    }

    public function decideOpening(int $actor, int $id, array $data): FinancialOpening
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            $this->lock();
            $opening = FinancialOpening::whereKey($id)->lockForUpdate()->firstOrFail();
            $this->version($opening->version, $data['version']);
            if ($opening->status !== 'pending') {
                throw new ShiftException('ALREADY_DECIDED', 'This opening balance has already been decided.');
            }
            if ($opening->submitted_by === $actor) {
                throw new ShiftException('SELF_APPROVAL', 'Another Director must decide this opening balance.', 403);
            }
            $before = $opening->toArray();
            $opening->fill(['status' => $data['decision'], 'version' => $opening->version + 1, 'decided_by' => $actor, 'decided_at' => now(), 'decision_reason' => $data['reason']])->save();
            $this->audit->record($actor, 'opening.'.$data['decision'], 'financial_opening', (string) $id, $before, $opening->toArray(), $data['reason']);

            return $opening;
        }, 3);
    }

    public function open(int $actor, array $data): Shift
    {
        return DB::transaction(function () use ($actor, $data) {
            $this->lock();
            $opening = FinancialOpening::where('status', 'approved')->first();
            CorrectionService::guard();
            if (! $opening) {
                throw new ShiftException('OPENING_REQUIRED', 'A Director must approve the opening cash and debt first.');
            }
            $key = $data['business_date'].'_'.($data['period'] === 'day' ? '0' : '1');
            $existing = Shift::where('order_key', $key)->first();
            if ($existing) {
                if ($existing->status === 'closed') {
                    throw new ShiftException('SHIFT_CLOSED', 'This shift is closed and locked.');
                }

                return $existing;
            }
            if (Shift::where('status', 'draft')->exists()) {
                throw new ShiftException('DRAFT_EXISTS', 'Complete the current draft before opening the next shift.');
            }
            $previous = Shift::orderByDesc('order_key')->first();
            if ($data['business_date'] < $opening->business_date || ($previous && $key <= $previous->order_key)) {
                throw new ShiftException('SHIFT_ORDER', 'Open shifts in chronological order, on or after the opening-balance date.');
            }
            $posting = $previous ? DB::table('shift_postings')->where('shift_id', $previous->id)->orderByDesc('revision')->first() : null;
            $shift = Shift::create(['financial_opening_id' => $opening->id, 'business_date' => $data['business_date'],
                'period' => $data['period'], 'order_key' => $key, 'created_by' => $actor,
                'opening_cash' => $posting?->cash_after ?? $opening->cash, 'opening_debt' => $posting?->debt_after ?? $opening->debt])->refresh();
            $this->audit->record($actor, 'shift.opened', 'shift', (string) $shift->id, null, $shift->toArray(), 'Shift opened');

            return $shift;
        }, 3);
    }

    private function draft(int $id, int $version): Shift
    {
        $this->lock();
        CorrectionService::guard($id);
        $shift = Shift::whereKey($id)->lockForUpdate()->firstOrFail();
        if (! in_array($shift->status, ['draft', 'reopened'], true)) {
            throw new ShiftException('SHIFT_CLOSED', 'This shift is closed and locked.');
        }
        $this->version($shift->version, $version);

        return $shift;
    }

    private function version(int $current, int $provided): void
    {
        if ($current !== $provided) {
            throw new ShiftException('STALE_VERSION', 'This record changed. Reload it before retrying.');
        }
    }

    private function available(Department $department, Shift $shift): void
    {
        $allowed = $department->code === 'PHARMACY' ? $shift->period === 'day' : $department->{$shift->period.'_shift'};
        if (! $department->is_active || ! $allowed) {
            throw new ShiftException('DEPARTMENT_UNAVAILABLE', 'This department is inactive or unavailable for this shift.', 422);
        }
    }

    private function saved(int $actor, Shift $shift, string $action, ?array $before, array $after, string $reason): Shift
    {
        $shift->version++;
        $shift->save();
        // Validate aggregate range before accepting the edit, not only during close.
        $this->totals->calculate($shift);
        $this->audit->record($actor, $action, 'shift', (string) $shift->id, $before, $after + ['shift_version' => $shift->version], $reason);

        return $shift;
    }

    public function line(int $actor, int $id, array $data, ?int $lineId = null): Shift
    {
        return DB::transaction(function () use ($actor, $id, $data, $lineId) {
            $shift = $this->draft($id, $data['version']);
            $before = $lineId ? DB::table('shift_lines')->where('shift_id', $id)->where('id', $lineId)->first() : null;
            if ($lineId && ! $before) {
                abort(404);
            }
            $candidate = Service::findOrFail($data['service_id']);
            $department = Department::whereKey($candidate->department_id)->lockForUpdate()->firstOrFail();
            $service = Service::whereKey($candidate->id)->lockForUpdate()->firstOrFail();
            $historical = $shift->status === 'reopened' && $before && $before->service_id === $service->id;
            if (! $historical) {
                $this->available($department, $shift);
            }
            if (! $service->is_active && ! $historical) {
                throw new ShiftException('SERVICE_INACTIVE', 'Choose an active service or pharmacy product.', 422);
            }
            $price = $service->prices()->latest('id')->firstOrFail();
            $sameService = $before && $before->service_id === $service->id;
            $unitPrice = Money::from($data['unit_price'] ?? ($sameService ? $before->unit_price : $price->amount))->amount;
            $split = [];
            $amounts = [];
            $quantity = '0.000';
            $gross = '0.00';
            foreach (ShiftTotals::CHANNELS as $channel) {
                $split[$channel] = bcadd($data['splits'][$channel], '0', 3);
                $quantity = bcadd($quantity, $split[$channel], 3);
                $product = bcmul($split[$channel], $unitPrice, 5);
                $amounts[$channel] = Money::from(bcadd($product, '0.005', 2))->amount;
                $gross = ShiftTotals::add($gross, $amounts[$channel]);
            }
            if (bccomp($quantity, $data['quantity'], 3) !== 0) {
                throw new ShiftException('SPLIT_MISMATCH', 'Channel quantities must equal the total quantity.', 422);
            }
            $values = ['shift_id' => $id, 'service_id' => $service->id, 'service_price_id' => $price->id,
                'department_id' => $department->id, 'department_name' => $department->name,
                'service_name' => $service->name, 'service_code' => $service->code, 'unit' => $service->unit,
                'catalogue_price' => $price->amount, 'unit_price' => $unitPrice, 'quantity' => bcadd($data['quantity'], '0', 3),
                'splits' => json_encode($split), 'amounts' => json_encode($amounts), 'gross' => $gross, 'reason' => $data['reason'], 'updated_at' => now()];
            if ($sameService) {
                foreach (['service_price_id', 'department_name', 'service_name', 'service_code', 'unit', 'catalogue_price'] as $field) {
                    $values[$field] = $before->{$field};
                }
            }
            if ($lineId) {
                DB::table('shift_lines')->where('id', $lineId)->update($values);
            } else {
                $lineId = DB::table('shift_lines')->insertGetId($values + ['created_at' => now()]);
            }

            return $this->saved($actor, $shift, $before ? 'shift.line_updated' : 'shift.line_added',
                $before ? (array) $before : null, ['line_id' => $lineId] + $values, $data['reason']);
        }, 3);
    }

    public function roster(int $actor, int $id, array $data): Shift
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            $shift = $this->draft($id, $data['version']);
            $before = DB::table('shift_staff')->where('shift_id', $id)->get()->map(fn ($row) => (array) $row)->all();
            $rows = [];
            $staffIds = $data['staff_ids'];
            sort($staffIds);
            foreach ($staffIds as $staffId) {
                $staff = StaffMember::whereKey($staffId)->lockForUpdate()->firstOrFail();
                $department = Department::findOrFail($staff->department_id);
                $this->available($department, $shift);
                if (! $staff->is_active) {
                    throw new ShiftException('STAFF_INACTIVE', 'Only active staff can be assigned.', 422);
                }
                $rows[] = ['shift_id' => $id, 'staff_member_id' => $staff->id, 'department_id' => $department->id,
                    'name' => $staff->name, 'role' => $staff->role, 'department_name' => $department->name];
            }
            DB::table('shift_staff')->where('shift_id', $id)->delete();
            if ($rows) {
                DB::table('shift_staff')->insert($rows);
            }

            return $this->saved($actor, $shift, 'shift.roster_updated', ['staff' => $before], ['staff' => $rows], $data['reason']);
        }, 3);
    }

    public function movement(int $actor, int $id, array $data): Shift
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            $shift = $this->draft($id, $data['version']);
            $values = array_intersect_key($data, array_flip(['kind', 'channel', 'amount', 'description', 'reason']));
            $movement = DB::table('shift_movements')->insertGetId($values + ['shift_id' => $id, 'created_at' => now(), 'updated_at' => now()]);

            return $this->saved($actor, $shift, 'shift.movement_added', null, ['movement_id' => $movement] + $values, $data['reason']);
        }, 3);
    }

    public function remove(int $actor, int $id, int $child, string $table, array $data): Shift
    {
        return DB::transaction(function () use ($actor, $id, $child, $table, $data) {
            $shift = $this->draft($id, $data['version']);
            $row = DB::table($table)->where('shift_id', $id)->where('id', $child)->first();
            if (! $row) {
                abort(404);
            }
            if ($table === 'shift_movements' && $row->payment_id !== null) {
                throw new ShiftException('PAYMENT_VOID_REQUIRED', 'Void the linked payment through the requisition workflow.');
            }
            DB::table($table)->where('id', $child)->delete();

            return $this->saved($actor, $shift, 'shift.detail_removed', (array) $row, ['table' => $table, 'removed_id' => $child], $data['reason']);
        }, 3);
    }

    public function reconcile(int $actor, int $id, array $data): Shift
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            $shift = $this->draft($id, $data['version']);
            if (bccomp($data['banked'], $data['cash_counted'], 2) > 0) {
                throw new ShiftException('EXCESS_BANKING', 'Banking cannot exceed counted cash.', 422);
            }
            if (bccomp($data['banked'], '0', 2) > 0 && empty($data['bank_reference'])) {
                throw new ShiftException('BANK_REFERENCE_REQUIRED', 'Provide a reference for the recorded bank deposit.', 422);
            }
            $before = $shift->toArray();
            $shift->fill(['cash_counted' => $data['cash_counted'], 'banked' => $data['banked'],
                'bank_reference' => $data['bank_reference'] ?? null, 'variance_reason' => $data['variance_reason'] ?? null]);

            return $this->saved($actor, $shift, 'shift.reconciled', $before, $shift->toArray(), $data['reason']);
        }, 3);
    }

    public function close(int $actor, int $id, array $data): Shift
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            $shift = $this->draft($id, $data['version']);
            if ($shift->cash_counted === null || $shift->banked === null) {
                throw new ShiftException('RECONCILIATION_REQUIRED', 'Record counted cash and banking before closing.');
            }
            $departments = DB::table('shift_lines')->where('shift_id', $id)->distinct()->pluck('department_id')->all();
            $staffed = DB::table('shift_staff')->where('shift_id', $id)->distinct()->pluck('department_id')->all();
            if (array_diff($departments, $staffed)) {
                throw new ShiftException('ROSTER_REQUIRED', 'Assign at least one staff member to each department with sales.');
            }
            $totals = $this->totals->calculate($shift);
            if (bccomp($totals['cash_variance'], '0', 2) !== 0 && empty($shift->variance_reason)) {
                throw new ShiftException('VARIANCE_REASON_REQUIRED', 'Explain the cash variance before closing.');
            }
            if (bccomp($totals['debt_after'], '0', 2) < 0) {
                throw new ShiftException('EXCESS_DEBT_RECOVERY', 'Debt recovered exceeds the opening debt plus credit given.');
            }
            if (bccomp($totals['cash_retained'], '0', 2) < 0) {
                throw new ShiftException('EXCESS_BANKING', 'Banking exceeds counted cash.');
            }
            $totals['provisional'] = false;
            $before = $shift->toArray();
            $shift->revision++;
            CorrectionService::post($shift, $totals);
            $shift->fill(['status' => 'closed', 'review_required' => false, 'version' => $shift->version + 1, 'closed_by' => $actor, 'closed_at' => now(), 'closed_totals' => $totals])->save();
            app(CorrectionService::class)->afterClose($shift, $actor, $data['reason']);
            foreach (User::where('status', 'active')->whereHas('role', fn ($q) => $q->where('name', 'director'))->pluck('id') as $director) {
                DB::table('shift_notices')->insertOrIgnore(['shift_id' => $id, 'user_id' => $director, 'created_at' => now()]);
            }
            $this->audit->record($actor, 'shift.closed', 'shift', (string) $id, $before, $shift->toArray(), $data['reason']);

            return $shift;
        }, 3);
    }
}
