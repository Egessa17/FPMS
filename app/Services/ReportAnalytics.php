<?php

namespace App\Services;

use App\Models\FinancialOpening;
use App\Models\PayrollRun;
use App\Models\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class ReportAnalytics
{
    private function add(array &$row, string $key, string $amount): void
    {
        $row[$key] = ShiftTotals::add($row[$key] ?? '0.00', $amount);
    }

    private function department(array &$rows, int $id, string $name): void
    {
        $rows[$id] ??= ['department_id' => $id, 'name' => $name, 'revenue' => '0.00', 'direct_expenses' => '0.00', 'payroll' => '0.00'];
    }

    public function aggregate(array $criteria): array
    {
        $period = ReportPeriod::resolve($criteria);
        $today = now('Africa/Kampala')->toDateString();
        $cutoff = min($period['end'], $today);
        $scope = $period['scope'];
        $wanted = $scope === 'daily' ? ['day', 'night'] : [$scope];
        $issues = [];
        $opening = FinancialOpening::where('status', 'approved')->first();
        if (! $opening) {
            $issues[] = ['code' => 'opening_not_approved'];
        } elseif ($period['start'] < $opening->business_date) {
            $issues[] = ['code' => 'before_opening_date', 'opening_date' => $opening->business_date];
        }
        if ($period['end'] > $today) {
            $issues[] = ['code' => 'future_period', 'after' => $today];
        }
        $all = Shift::where('business_date', '<=', $cutoff)->orderBy('order_key')->get();
        $selected = $all->filter(fn ($s) => $s->business_date >= $period['start'] && in_array($s->period, $wanted, true));
        $indexed = $selected->keyBy('order_key');
        $days = [];
        foreach (ReportPeriod::dates($period['start'], $period['end']) as $date) {
            $days[$date] = ['date' => $date, 'revenue' => '0.00', 'operating_expenses' => '0.00', 'payroll' => '0.00', 'credit_given' => '0.00', 'debt_recovered' => '0.00',
                'loan_received' => '0.00', 'loan_repaid' => '0.00', 'complete' => true];
            if ($date > $cutoff || ! $opening || $date < $opening->business_date) {
                $days[$date]['complete'] = false;

                continue;
            }
            foreach ($wanted as $part) {
                $shift = $indexed->get($date.'_'.($part === 'day' ? '0' : '1'));
                if (! $shift || $shift->status !== 'closed') {
                    $issues[] = ['code' => $shift ? 'shift_'.$shift->status : 'shift_missing', 'business_date' => $date, 'period' => $part, 'shift_id' => $shift?->id];
                    $days[$date]['complete'] = false;
                } elseif ($shift->review_required) {
                    $issues[] = ['code' => 'reconciliation_review_required', 'business_date' => $date, 'period' => $part, 'shift_id' => $shift->id];
                    $days[$date]['complete'] = false;
                }
            }
        }
        foreach ($all->where('status', 'reopened')->filter(fn ($s) => $s->business_date < $period['start']) as $prior) {
            $issues[] = ['code' => 'earlier_correction_pending', 'shift_id' => $prior->id, 'business_date' => $prior->business_date];
            foreach ($days as &$day) {
                $day['complete'] = false;
            }
            unset($day);
        }
        $closed = $selected->where('status', 'closed');
        $ids = $closed->pluck('id')->all();
        $channels = array_fill_keys(ShiftTotals::CHANNELS, '0.00');
        $expenseChannels = array_fill_keys(array_slice(ShiftTotals::CHANNELS, 0, 4), '0.00');
        $treasuryIn = $treasuryOut = array_fill_keys(TreasuryService::CHANNELS, '0.00');
        $totals = array_fill_keys(['revenue', 'operating_expenses', 'payroll', 'credit_given', 'debt_recovered', 'banked', 'cash_variance', 'loan_received', 'loan_repaid'], '0.00');
        foreach ($closed as $shift) {
            $t = $shift->closed_totals;
            foreach ($t['revenue'] as $channel => $amount) {
                $this->add($channels, $channel, $amount);
            }
            foreach ($t['expenses'] as $channel => $amount) {
                $this->add($expenseChannels, $channel, $amount);
            }
            foreach (['revenue' => 'gross', 'operating_expenses' => 'total_expenses', 'credit_given' => 'credit_given', 'debt_recovered' => 'total_debt_recovered', 'banked' => 'banked', 'cash_variance' => 'cash_variance'] as $key => $source) {
                $this->add($totals, $key, $t[$source]);
                if (array_key_exists($key, $days[$shift->business_date])) {
                    $this->add($days[$shift->business_date], $key, $t[$source]);
                }
            }
        }
        $departments = [];
        $services = [];
        $staff = [];
        $shiftDepartmentRevenue = [];
        foreach (DB::table('shift_lines')->whereIn('shift_id', $ids)->orderBy('id')->get() as $line) {
            $this->department($departments, $line->department_id, $line->department_name);
            $this->add($departments[$line->department_id], 'revenue', $line->gross);
            $key = $line->service_id.':'.$line->unit;
            $services[$key] ??= ['service_id' => $line->service_id, 'department_id' => $line->department_id, 'name' => $line->service_name, 'unit' => $line->unit, 'quantity' => '0.000', 'revenue' => '0.00'];
            $services[$key]['quantity'] = bcadd($services[$key]['quantity'], $line->quantity, 3);
            $this->add($services[$key], 'revenue', $line->gross);
            $revenueKey = $line->shift_id.':'.$line->department_id;
            $shiftDepartmentRevenue[$revenueKey] = ShiftTotals::add($shiftDepartmentRevenue[$revenueKey] ?? '0.00', $line->gross);
        }
        $categories = ['ordinary' => '0.00', 'requisition' => '0.00', 'payroll' => '0.00'];
        $unallocated = '0.00';
        $movements = DB::table('shift_movements as m')->leftJoin('requisition_payments as p', 'p.id', '=', 'm.payment_id')
            ->leftJoin('requisitions as r', 'r.id', '=', 'p.requisition_id')->whereIn('m.shift_id', $ids)->where('m.kind', 'expense')
            ->get(['m.amount', 'm.payment_id', 'r.department_id', 'r.department_name']);
        foreach ($movements as $movement) {
            $this->add($categories, $movement->payment_id ? 'requisition' : 'ordinary', $movement->amount);
            if ($movement->department_id) {
                $this->department($departments, $movement->department_id, $movement->department_name);
                $this->add($departments[$movement->department_id], 'direct_expenses', $movement->amount);
            } else {
                $unallocated = ShiftTotals::add($unallocated, $movement->amount);
            }
        }
        foreach (DB::table('shift_staff')->whereIn('shift_id', $ids)->orderBy('id')->get() as $roster) {
            $staff[$roster->staff_member_id] ??= ['staff_member_id' => $roster->staff_member_id, 'name' => $roster->name, 'shifts_worked' => 0, 'on_duty_department_revenue' => '0.00'];
            $staff[$roster->staff_member_id]['shifts_worked']++;
            $this->add($staff[$roster->staff_member_id], 'on_duty_department_revenue', $shiftDepartmentRevenue[$roster->shift_id.':'.$roster->department_id] ?? '0.00');
        }
        $months = [];
        foreach (array_keys($days) as $date) {
            if ($date <= $cutoff && (! $opening || $date >= $opening->business_date)) {
                $months[substr($date, 0, 7).'-01'] = true;
            }
        }
        $runs = PayrollRun::whereIn('month', array_keys($months))->get()->keyBy('month');
        foreach (array_keys($months) as $month) {
            $run = $runs->get($month);
            if (! $run || $run->status !== 'approved') {
                $issues[] = ['code' => 'payroll_not_approved', 'month' => substr($month, 0, 7), 'status' => $run?->status ?? 'missing'];
                foreach ($days as $date => &$day) {
                    if (str_starts_with($date, substr($month, 0, 7))) {
                        $day['complete'] = false;
                    }
                }
                unset($day);

                continue;
            }
            $monthDate = CarbonImmutable::parse($month);
            $numberOfDays = $monthDate->daysInMonth;
            $lastDate = $monthDate->endOfMonth()->toDateString();
            foreach (DB::table('payroll_lines')->where('payroll_run_id', $run->id)->get(['snapshot']) as $line) {
                $snapshot = json_decode($line->snapshot, true);
                $monthly = $snapshot['calculation']['expense'];
                $daily = bcdiv($monthly, (string) $numberOfDays, 2);
                $last = ShiftTotals::subtract($monthly, bcmul($daily, (string) ($numberOfDays - 1), 2));
                $department = $snapshot['staff'];
                $this->department($departments, $department['department_id'], $department['department_name']);
                foreach (array_keys($days) as $date) {
                    if (! str_starts_with($date, substr($month, 0, 7)) || $date > $cutoff) {
                        continue;
                    }
                    $amount = $date === $lastDate ? $last : $daily;
                    $this->add($totals, 'payroll', $amount);
                    $this->add($days[$date], 'payroll', $amount);
                    $this->add($departments[$department['department_id']], 'payroll', $amount);
                }
            }
        }
        $categories['payroll'] = $totals['payroll'];
        $treasury = TreasuryService::entries()->join('shifts as s', 's.id', '=', 't.shift_id')->where('s.status', 'closed')->where('s.business_date', '<=', $cutoff)
            ->orderBy('s.order_key')->orderBy('t.id')->get(['t.id', 't.shift_id', 't.loan_id', 't.kind', 't.channel', 't.amount', 's.business_date', 's.period']);
        foreach ($treasury as $entry) {
            if (! in_array($entry->shift_id, $ids, true)) {
                continue;
            }
            if ($entry->kind === 'loan_received') {
                $this->add($treasuryIn, $entry->channel, $entry->amount);
            } else {
                $this->add($treasuryOut, $entry->channel, $entry->amount);
            }
            if (in_array($entry->kind, ['loan_received', 'loan_repaid'], true)) {
                $this->add($totals, $entry->kind, $entry->amount);
                $this->add($days[$entry->business_date], $entry->kind, $entry->amount);
            }
        }
        $loans = [];
        foreach (DB::table('director_loans')->where('opening_date', '<=', $cutoff)->orderBy('id')->get() as $loan) {
            if ($loan->status === 'pending') {
                $issues[] = ['code' => 'loan_opening_not_approved', 'loan_id' => $loan->id];
            }
            if ($loan->status !== 'active') {
                continue;
            }
            $balance = $loan->opening_principal;
            foreach ($treasury->where('loan_id', $loan->id) as $entry) {
                $balance = $entry->kind === 'loan_received' ? ShiftTotals::add($balance, $entry->amount) : ShiftTotals::subtract($balance, $entry->amount);
            }
            if (bccomp($balance, '0', 2) < 0) {
                $issues[] = ['code' => 'loan_balance_incomplete', 'loan_id' => $loan->id];
            }
            $loans[] = ['loan_id' => $loan->id, 'director_id' => $loan->director_id, 'description' => $loan->description, 'outstanding' => $balance];
        }
        $before = $all->where('status', 'closed')->filter(fn ($s) => $s->business_date < $period['start'])->last();
        $ending = $all->where('status', 'closed')->last();
        $initial = $opening && $opening->business_date <= $period['start'] ? $opening->debt : null;
        $balances = ['scope' => 'hospital_all_shifts', 'opening_debt' => $before?->closed_totals['debt_after'] ?? $initial,
            'closing_debt' => $ending?->closed_totals['debt_after'] ?? ($opening && $opening->business_date <= $cutoff ? $opening->debt : null),
            'as_of_shift_id' => $ending?->id, 'as_of_business_date' => $ending?->business_date, 'loans' => $loans];
        $totals['operating_margin'] = ShiftTotals::subtract($totals['revenue'], $totals['operating_expenses']);
        $totals['total_expenses'] = $scope === 'daily' ? ShiftTotals::add($totals['operating_expenses'], $totals['payroll']) : $totals['operating_expenses'];
        $totals['profit_loss'] = $scope === 'daily' ? ShiftTotals::subtract($totals['revenue'], $totals['total_expenses']) : null;
        $totals['shared_payroll'] = $scope === 'daily' ? '0.00' : $totals['payroll'];
        foreach ($departments as &$department) {
            $department['contribution_before_unallocated_expenses'] = ShiftTotals::subtract($department['revenue'], $department['direct_expenses']);
            if ($scope === 'daily') {
                $department['contribution_before_unallocated_expenses'] = ShiftTotals::subtract($department['contribution_before_unallocated_expenses'], $department['payroll']);
            }
        }
        unset($department);
        $series = array_values($days);
        foreach ($series as $index => &$day) {
            $asOf = $all->where('status', 'closed')->filter(fn ($s) => $s->business_date <= $day['date'])->last();
            $day['closing_debt'] = $asOf?->closed_totals['debt_after'] ?? ($opening && $opening->business_date <= $day['date'] ? $opening->debt : null);
            $day['operating_margin'] = ShiftTotals::subtract($day['revenue'], $day['operating_expenses']);
            $day['profit_loss'] = $scope === 'daily' ? ShiftTotals::subtract($day['operating_margin'], $day['payroll']) : null;
            $day['revenue_moving_average_7'] = null;
            if ($index >= 6) {
                $window = array_slice($series, $index - 6, 7);
                if (count(array_filter($window, fn ($d) => $d['complete'])) === 7) {
                    $sum = array_reduce($window, fn ($sum, $d) => ShiftTotals::add($sum, $d['revenue']), '0.00');
                    $day['revenue_moving_average_7'] = ReportPeriod::round(bcdiv($sum, '7', 6));
                }
            }
        }
        unset($day);

        return ['period' => $period, 'as_of_business_date' => $cutoff, 'provisional' => count($issues) > 0, 'issues' => $issues,
            'closed_shift_count' => $closed->count(), 'shift_sources' => $closed->map(fn ($s) => ['id' => $s->id, 'revision' => $s->revision, 'version' => $s->version])->values()->all(),
            'totals' => $totals, 'revenue_channels' => $channels, 'expense_channels' => $expenseChannels, 'expense_categories' => $categories,
            'unallocated_operating_expenses' => $unallocated, 'treasury_inflows' => $treasuryIn, 'treasury_outflows' => $treasuryOut,
            'balances' => $balances, 'departments' => array_values($departments), 'services' => array_values($services), 'staff' => array_values($staff), 'series' => $series,
            'policies' => ['payroll' => 'Approved monthly cost allocated in cents across calendar days; final day receives the remainder.',
                'shift_profit' => 'Day/Night results are operating margins before shared payroll; only Daily subtracts payroll.',
                'staff' => 'Department revenue while on duty is context, not individual sales attribution; do not sum across staff.',
                'balances' => 'Hospital-wide as-of balances, not sums of shift balances.', 'missing' => 'Incomplete chart points are null, not zero.']];
    }
}
