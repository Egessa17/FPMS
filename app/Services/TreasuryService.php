<?php

namespace App\Services;

use App\Exceptions\ShiftException;
use App\Models\DirectorLoan;
use App\Models\PayrollRun;
use App\Models\Shift;
use App\Models\StaffMember;
use App\Models\User;
use App\Support\Money;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class TreasuryService
{
    public const CHANNELS = ['cash', 'mtn_momo', 'airtel_money', 'airtel_merchant', 'bank_transfer'];

    public function __construct(private AuditLogger $audit, private ShiftTotals $totals) {}

    public static function entries(): Builder
    {
        return DB::table('treasury_entries as t')->whereNotExists(fn ($q) => $q->selectRaw('1')->from('treasury_voids as v')->whereColumn('v.entry_id', 't.id'));
    }

    public static function advanceBalance(int $staff, ?int $excludeRun = null): array
    {
        $issued = Money::from((string) self::entries()->where('staff_member_id', $staff)->where('kind', 'advance_disbursed')->sum('amount'))->amount;
        $recovered = Money::from((string) DB::table('advance_recoveries')->where('staff_member_id', $staff)->sum('amount'))->amount;
        $reserved = '0.00';
        $lines = DB::table('payroll_lines as l')->join('payroll_runs as r', 'r.id', '=', 'l.payroll_run_id')
            ->where('l.staff_member_id', $staff)->where('r.status', 'submitted')->when($excludeRun, fn ($q) => $q->where('r.id', '<>', $excludeRun))->pluck('l.snapshot');
        foreach ($lines as $line) {
            $reserved = ShiftTotals::add($reserved, json_decode($line, true)['calculation']['advance_recovery']);
        }
        $outstanding = ShiftTotals::subtract($issued, $recovered);

        return ['issued' => $issued, 'recovered' => $recovered, 'outstanding' => $outstanding, 'reserved' => $reserved,
            'available' => ShiftTotals::subtract($outstanding, $reserved)];
    }

    public static function loanBalance(DirectorLoan $loan): string
    {
        $balance = $loan->status === 'active' ? $loan->opening_principal : '0.00';
        $entries = self::entries()->join('shifts as s', 's.id', '=', 't.shift_id')->where('t.loan_id', $loan->id)
            ->orderBy('s.order_key')->orderBy('t.id')->get(['t.kind', 't.amount']);
        foreach ($entries as $entry) {
            $balance = $entry->kind === 'loan_received' ? ShiftTotals::add($balance, $entry->amount) : ShiftTotals::subtract($balance, $entry->amount);
            if (bccomp($balance, '0', 2) < 0) {
                throw new ShiftException('EXCESS_LOAN_REPAYMENT', 'The loan balance cannot become negative at any recorded shift.', 422);
            }
        }

        return $balance;
    }

    public function loan(int $actor, array $data): DirectorLoan
    {
        return DB::transaction(function () use ($actor, $data) {
            CorrectionService::lock();
            User::whereKey($data['director_id'])->whereHas('role', fn ($q) => $q->where('name', 'director'))->firstOrFail();
            $record = DirectorLoan::create($data + ['created_by' => $actor,
                'status' => bccomp($data['opening_principal'], '0', 2) > 0 ? 'pending' : 'active'])->refresh();
            $this->audit->record($actor, 'loan.created', 'director_loan', (string) $record->id, null, $record->toArray(), $data['reason']);
            if ($record->status === 'pending') {
                CorrectionService::notify('director', 'loan.opening_requested', $record->id);
            }

            return $record;
        }, 3);
    }

    public function decideLoan(int $actor, int $id, array $data): DirectorLoan
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            CorrectionService::lock();
            $loan = DirectorLoan::whereKey($id)->lockForUpdate()->firstOrFail();
            CorrectionService::version($loan->version, $data['version']);
            if ($loan->status !== 'pending') {
                throw new ShiftException('ALREADY_DECIDED', 'This loan opening has already been decided.');
            }
            if ($actor === $loan->director_id || $actor === $loan->created_by) {
                throw new ShiftException('SELF_APPROVAL', 'Another Director must decide this loan opening.', 403);
            }
            $before = $loan->toArray();
            $loan->fill(['status' => $data['decision'] === 'approved' ? 'active' : 'rejected', 'version' => $loan->version + 1,
                'decided_by' => $actor, 'decided_at' => now(), 'decision_reason' => $data['reason']])->save();
            $this->audit->record($actor, 'loan.opening_'.$data['decision'], 'director_loan', (string) $id, $before, $loan->toArray(), $data['reason']);
            CorrectionService::notify('administrator', 'loan.opening_decided', $id);

            return $loan;
        }, 3);
    }

    private function editable(int $id, int $version): Shift
    {
        CorrectionService::guard($id);
        $shift = Shift::whereKey($id)->lockForUpdate()->firstOrFail();
        CorrectionService::version($shift->version, $version);
        if (! in_array($shift->status, ['draft', 'reopened'], true)) {
            throw new ShiftException('SHIFT_CLOSED', 'Unlock the original shift before changing financial movements.');
        }

        return $shift;
    }

    public function entry(int $actor, string $kind, array $data): array
    {
        return DB::transaction(function () use ($actor, $kind, $data) {
            CorrectionService::lock();
            $intent = ['kind' => $kind, 'shift_id' => (int) $data['shift_id'], 'loan_id' => isset($data['loan_id']) ? (int) $data['loan_id'] : null,
                'payroll_run_id' => isset($data['payroll_run_id']) ? (int) $data['payroll_run_id'] : null,
                'staff_member_id' => isset($data['staff_member_id']) ? (int) $data['staff_member_id'] : null,
                'amount' => Money::from($data['amount'])->amount, 'channel' => $data['channel'], 'reference' => $data['reference'], 'reason' => $data['reason']];
            $hash = hash('sha256', json_encode($intent, JSON_THROW_ON_ERROR));
            $existing = DB::table('treasury_entries')->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing) {
                if (! hash_equals($existing->request_hash, $hash)) {
                    throw new ShiftException('IDEMPOTENCY_CONFLICT', 'This key was used for another financial movement.');
                }

                return self::receipt($existing->id);
            }
            $shift = $this->editable($intent['shift_id'], $data['shift_version']);
            $loan = null;
            if ($intent['loan_id']) {
                $loan = DirectorLoan::whereKey($intent['loan_id'])->lockForUpdate()->firstOrFail();
                CorrectionService::version($loan->version, $data['version']);
                if ($loan->status !== 'active' || $shift->business_date < $loan->opening_date) {
                    throw new ShiftException('LOAN_UNAVAILABLE', 'The loan must be active and the shift on or after its opening date.');
                }
            }
            if ($kind === 'advance_disbursed') {
                $staff = StaffMember::whereKey($intent['staff_member_id'])->lockForUpdate()->firstOrFail();
                if (! $staff->is_active) {
                    throw new ShiftException('STAFF_INACTIVE', 'Advances require an active staff member.', 422);
                }
            }
            if ($intent['payroll_run_id']) {
                $run = PayrollRun::whereKey($intent['payroll_run_id'])->lockForUpdate()->firstOrFail();
                if ($run->status !== 'approved') {
                    throw new ShiftException('PAYROLL_APPROVAL_REQUIRED', 'Approve payroll before recording payments.');
                }
                CorrectionService::version($run->version, $data['version']);
                $key = match ($kind) {
                    'payroll_net' => 'net_pay', 'payroll_paye' => 'paye', 'payroll_nssf' => 'nssf_total', 'payroll_lst' => 'local_service_tax'
                };
                if ($kind === 'payroll_net') {
                    $line = DB::table('payroll_lines')->where('payroll_run_id', $run->id)->where('staff_member_id', $intent['staff_member_id'])->firstOrFail();
                    $limit = json_decode($line->snapshot, true)['calculation'][$key];
                } else {
                    $limit = $run->totals[$key];
                }
                $paid = self::entries()->where('payroll_run_id', $run->id)->where('kind', $kind)
                    ->when($kind === 'payroll_net', fn ($q) => $q->where('staff_member_id', $intent['staff_member_id']))->sum('amount');
                if (bccomp(ShiftTotals::add((string) $paid, $intent['amount']), $limit, 2) > 0) {
                    throw new ShiftException('EXCESS_PAYROLL_PAYMENT', 'Payments exceed the approved balance for this payee or statutory liability.', 422);
                }
            }
            $id = DB::table('treasury_entries')->insertGetId($intent + ['idempotency_key' => $data['idempotency_key'], 'request_hash' => $hash,
                'created_by' => $actor, 'created_at' => now()]);
            if ($loan) {
                self::loanBalance($loan);
                $loan->increment('version');
            }
            $shift->increment('version');
            $this->totals->calculate($shift);
            $this->audit->record($actor, 'treasury.'.$kind, 'treasury_entry', (string) $id, null, $intent, $data['reason']);

            return self::receipt($id);
        }, 3);
    }

    public static function receipt(int $id): array
    {
        $row = (array) DB::table('treasury_entries')->where('id', $id)->firstOrFail();
        unset($row['request_hash']);
        $row['void'] = DB::table('treasury_voids')->where('entry_id', $id)->first();

        return $row;
    }

    public function void(int $actor, int $id, array $data): array
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            CorrectionService::lock();
            $entry = DB::table('treasury_entries')->where('id', $id)->firstOrFail();
            $shift = $this->editable($entry->shift_id, $data['shift_version']);
            if (DB::table('treasury_voids')->where('entry_id', $id)->exists()) {
                throw new ShiftException('ENTRY_ALREADY_VOID', 'This entry has already been voided.');
            }
            DB::table('treasury_voids')->insert(['entry_id' => $id, 'created_by' => $actor, 'reason' => $data['reason'], 'created_at' => now()]);
            if ($entry->loan_id) {
                $loan = DirectorLoan::whereKey($entry->loan_id)->lockForUpdate()->firstOrFail();
                self::loanBalance($loan);
                $loan->increment('version');
            }
            if ($entry->kind === 'advance_disbursed' && bccomp(self::advanceBalance($entry->staff_member_id)['available'], '0', 2) < 0) {
                throw new ShiftException('ADVANCE_ALREADY_ALLOCATED', 'An approved or submitted payroll already uses this advance.');
            }
            $shift->increment('version');
            $this->totals->calculate($shift);
            $this->audit->record($actor, 'treasury.voided', 'treasury_entry', (string) $id, (array) $entry, ['voided' => true], $data['reason']);

            return self::receipt($id);
        }, 3);
    }
}
