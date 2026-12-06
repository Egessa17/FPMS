<?php

namespace App\Services;

use App\Exceptions\ShiftException;
use App\Models\PayrollRun;
use App\Models\StaffMember;
use App\Models\StaffPayProfile;
use Illuminate\Support\Facades\DB;

final class PayrollService
{
    public function __construct(private AuditLogger $audit, private PayrollCalculator $calculator) {}

    public function profile(int $actor, int $staffId, array $data): StaffPayProfile
    {
        return DB::transaction(function () use ($actor, $staffId, $data) {
            CorrectionService::lock();
            $staff = StaffMember::whereKey($staffId)->lockForUpdate()->firstOrFail();
            if (! $staff->is_active) {
                throw new ShiftException('STAFF_INACTIVE', 'Pay profiles require active staff.', 422);
            }
            $profile = StaffPayProfile::where('staff_member_id', $staffId)->lockForUpdate()->first();
            CorrectionService::version($profile?->version ?? 0, $data['version']);
            $before = $profile?->toArray();
            $profile ??= new StaffPayProfile(['staff_member_id' => $staffId]);
            $profile->fill(array_intersect_key($data, array_flip(['monthly_salary', 'tax_residency', 'tax_mode', 'nssf_eligible', 'nssf_reason', 'bank_name', 'bank_account'])));
            $profile->version = ($before['version'] ?? 0) + 1;
            $profile->updated_by = $actor;
            $profile->save();
            $this->audit->record($actor, 'staff.pay_profile_saved', 'staff_pay_profile', (string) $profile->id, $before, $profile->toArray(), $data['reason']);

            return $profile;
        }, 3);
    }

    public function create(int $actor, array $data): PayrollRun
    {
        return DB::transaction(function () use ($actor, $data) {
            CorrectionService::lock();
            $month = $data['month'].'-01';
            if (PayrollRun::where('month', $month)->exists()) {
                throw new ShiftException('PAYROLL_EXISTS', 'A payroll already exists for this month. Reuse its draft or rejected run.');
            }
            $rate = DB::table('payroll_rate_sets')->where('effective_from', '<=', $month)->orderByDesc('effective_from')->orderByDesc('id')->first();
            if (! $rate) {
                throw new ShiftException('PAYROLL_RATES_REQUIRED', 'No verified rate configuration is available for this month.');
            }
            if (StaffMember::where('is_active', true)->whereNotIn('id', StaffPayProfile::select('staff_member_id'))->exists()) {
                throw new ShiftException('PAY_PROFILES_REQUIRED', 'Set pay profiles for all active staff before preparing payroll.', 422);
            }
            $run = PayrollRun::create(['month' => $month, 'rate_set_id' => $rate->id, 'created_by' => $actor])->refresh();
            $profiles = StaffPayProfile::whereHas('staffMember', fn ($q) => $q->where('is_active', true))->get();
            foreach ($profiles as $profile) {
                $this->saveLine($run, $profile, ['allowance' => '0.00', 'advance_recovery' => '0.00', 'medical_deduction' => '0.00', 'local_service_tax' => '0.00'], json_decode($rate->rules, true));
            }
            $run->totals = $this->totals($run->id);
            $run->save();
            $this->audit->record($actor, 'payroll.created', 'payroll_run', (string) $run->id, null, $run->toArray(), $data['reason']);

            return $run;
        }, 3);
    }

    private function editable(int $id, int $version): PayrollRun
    {
        $run = PayrollRun::whereKey($id)->lockForUpdate()->firstOrFail();
        CorrectionService::version($run->version, $version);
        if (! in_array($run->status, ['draft', 'rejected'], true)) {
            throw new ShiftException('PAYROLL_LOCKED', 'Only draft or rejected payroll can be edited.');
        }

        return $run;
    }

    private function saveLine(PayrollRun $run, StaffPayProfile $profile, array $inputs, array $rules): void
    {
        $staff = StaffMember::with('department')->findOrFail($profile->staff_member_id);
        if (! $staff->is_active) {
            throw new ShiftException('STAFF_INACTIVE', 'Only active staff can be included in a new payroll calculation.', 422);
        }
        $calculation = $this->calculator->calculate($profile->toArray(), $inputs, $rules);
        $snapshot = ['staff' => ['id' => $staff->id, 'staff_number' => $staff->staff_number, 'name' => $staff->name, 'role' => $staff->role,
            'department_id' => $staff->department_id, 'department_name' => $staff->department->name], 'profile' => array_diff_key($profile->toArray(), ['bank_name' => true, 'bank_account' => true]), 'calculation' => $calculation];
        DB::table('payroll_lines')->updateOrInsert(['payroll_run_id' => $run->id, 'staff_member_id' => $staff->id],
            ['snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'updated_at' => now(), 'created_at' => now()]);
    }

    public function line(int $actor, int $id, int $staffId, array $data, bool $remove = false): PayrollRun
    {
        return DB::transaction(function () use ($actor, $id, $staffId, $data, $remove) {
            CorrectionService::lock();
            $run = $this->editable($id, $data['version']);
            $before = DB::table('payroll_lines')->where('payroll_run_id', $id)->where('staff_member_id', $staffId)->value('snapshot');
            if ($remove) {
                if (! $before) {
                    abort(404);
                }
                DB::table('payroll_lines')->where('payroll_run_id', $id)->where('staff_member_id', $staffId)->delete();
            } else {
                $profile = StaffPayProfile::where('staff_member_id', $staffId)->lockForUpdate()->firstOrFail();
                $rate = DB::table('payroll_rate_sets')->where('id', $run->rate_set_id)->firstOrFail();
                $inputs = array_intersect_key($data, array_flip(['allowance', 'advance_recovery', 'medical_deduction', 'local_service_tax']));
                $this->saveLine($run, $profile, $inputs, json_decode($rate->rules, true));
            }
            $run->fill(['status' => 'draft', 'version' => $run->version + 1, 'totals' => $this->totals($id)])->save();
            $after = DB::table('payroll_lines')->where('payroll_run_id', $id)->where('staff_member_id', $staffId)->value('snapshot');
            $this->audit->record($actor, $remove ? 'payroll.line_removed' : 'payroll.line_saved', 'payroll_run', (string) $id,
                $before ? json_decode($before, true) : null, $after ? json_decode($after, true) : null, $data['reason']);

            return $run;
        }, 3);
    }

    public function totals(int $id): array
    {
        $keys = ['gross', 'taxable', 'paye', 'employee_nssf', 'employer_nssf', 'nssf_total', 'net_pay', 'expense', 'allowance', 'advance_recovery', 'medical_deduction', 'local_service_tax'];
        $totals = array_fill_keys($keys, '0.00');
        $lines = DB::table('payroll_lines')->where('payroll_run_id', $id)->pluck('snapshot');
        foreach ($lines as $line) {
            $calculation = json_decode($line, true)['calculation'];
            foreach ($keys as $key) {
                $totals[$key] = ShiftTotals::add($totals[$key], $calculation[$key]);
            }
        }

        return $totals + ['staff_count' => count($lines)];
    }

    private function checkAdvances(PayrollRun $run): void
    {
        foreach (DB::table('payroll_lines')->where('payroll_run_id', $run->id)->get() as $line) {
            $amount = json_decode($line->snapshot, true)['calculation']['advance_recovery'];
            if (bccomp($amount, TreasuryService::advanceBalance($line->staff_member_id, $run->id)['available'], 2) > 0) {
                throw new ShiftException('EXCESS_ADVANCE_RECOVERY', 'An advance recovery exceeds the unallocated staff advance balance.', 422);
            }
        }
    }

    public function submit(int $actor, int $id, array $data): PayrollRun
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            CorrectionService::lock();
            $run = $this->editable($id, $data['version']);
            $totals = $this->totals($id);
            if ($totals['staff_count'] === 0) {
                throw new ShiftException('EMPTY_PAYROLL', 'Add at least one staff member before submitting.', 422);
            }
            $inactive = DB::table('payroll_lines as l')->join('staff_members as s', 's.id', '=', 'l.staff_member_id')->where('l.payroll_run_id', $id)->where('s.is_active', false)->exists();
            if ($inactive) {
                throw new ShiftException('STAFF_INACTIVE', 'Remove inactive staff before submitting this payroll.', 422);
            }
            $this->checkAdvances($run);
            $run->fill(['status' => 'submitted', 'version' => $run->version + 1, 'totals' => $totals,
                'submitted_by' => $actor, 'submitted_at' => now(), 'decided_by' => null, 'decided_at' => null, 'decision_reason' => null])->save();
            $snapshot = ['run' => $run->toArray(), 'lines' => DB::table('payroll_lines')->where('payroll_run_id', $id)->orderBy('id')->get()->map(fn ($line) => json_decode($line->snapshot, true))->all(),
                'rate_set' => (array) DB::table('payroll_rate_sets')->where('id', $run->rate_set_id)->first()];
            DB::table('payroll_versions')->insert(['payroll_run_id' => $id, 'revision' => $run->revision, 'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                'created_by' => $actor, 'created_at' => now()]);
            $this->audit->record($actor, 'payroll.submitted', 'payroll_run', (string) $id, null, $snapshot, $data['reason']);
            CorrectionService::notify('director', 'payroll.submitted', $id);

            return $run;
        }, 3);
    }

    public function decide(int $actor, int $id, array $data): PayrollRun
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            CorrectionService::lock();
            $run = PayrollRun::whereKey($id)->lockForUpdate()->firstOrFail();
            CorrectionService::version($run->version, $data['version']);
            if ($run->status !== 'submitted') {
                throw new ShiftException('PAYROLL_NOT_SUBMITTED', 'Only a submitted payroll can be decided.');
            }
            if ($run->submitted_by === $actor || $run->created_by === $actor) {
                throw new ShiftException('SELF_APPROVAL', 'Another Director must decide this payroll.', 403);
            }
            $before = $run->toArray();
            if ($data['decision'] === 'approved') {
                $this->checkAdvances($run);
                DB::table('payroll_expenses')->insert(['payroll_run_id' => $id, 'month' => $run->month,
                    'amount' => $run->totals['expense'], 'gross' => $run->totals['gross'], 'employer_nssf' => $run->totals['employer_nssf'],
                    'approved_by' => $actor, 'created_at' => now()]);
                foreach (DB::table('payroll_lines')->where('payroll_run_id', $id)->get() as $line) {
                    $amount = json_decode($line->snapshot, true)['calculation']['advance_recovery'];
                    if (bccomp($amount, '0', 2) > 0) {
                        DB::table('advance_recoveries')->insert(['payroll_run_id' => $id, 'staff_member_id' => $line->staff_member_id, 'amount' => $amount, 'created_at' => now()]);
                    }
                }
            }
            $run->fill(['status' => $data['decision'], 'version' => $run->version + 1,
                'revision' => $run->revision + ($data['decision'] === 'rejected' ? 1 : 0),
                'decided_by' => $actor, 'decided_at' => now(), 'decision_reason' => $data['reason']])->save();
            $this->audit->record($actor, 'payroll.'.$data['decision'], 'payroll_run', (string) $id, $before, $run->toArray(), $data['reason']);
            CorrectionService::notify('administrator', 'payroll.'.$data['decision'], $id);

            return $run;
        }, 3);
    }
}
