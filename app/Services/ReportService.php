<?php

namespace App\Services;

use App\Exceptions\ShiftException;
use App\Models\FinancialReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ReportService
{
    public function __construct(private ReportAnalytics $analytics, private AuditLogger $audit) {}

    public function fingerprint(array $criteria): string
    {
        $ranges = [ReportPeriod::resolve($criteria)];
        if ($comparison = ReportPeriod::comparison($criteria)) {
            $ranges[] = ReportPeriod::resolve($comparison);
        }
        $today = now('Africa/Kampala')->toDateString();
        $cutoff = min(max(array_column($ranges, 'end')), $today);
        $months = [];
        foreach ($ranges as $range) {
            foreach (ReportPeriod::dates($range['start'], min($range['end'], $today)) as $date) {
                $months[substr($date, 0, 7).'-01'] = true;
            }
        }

        return hash('sha256', json_encode([
            'coverage_date' => $cutoff,
            'shifts' => DB::table('shifts')->where('business_date', '<=', $cutoff)->orderBy('id')->get(['id', 'version', 'revision', 'status', 'review_required']),
            'payroll' => DB::table('payroll_runs')->whereIn('month', array_keys($months))->orderBy('id')->get(['id', 'version', 'status']),
            'opening' => DB::table('financial_openings')->orderBy('id')->get(['id', 'version', 'status']),
            'loans' => DB::table('director_loans')->where('opening_date', '<=', $cutoff)->orderBy('id')->get(['id', 'status', 'opening_principal']),
        ], JSON_THROW_ON_ERROR));
    }

    public function outdated(FinancialReport $report): bool
    {
        return ! hash_equals($report->source_fingerprint, $this->fingerprint($report->criteria));
    }

    public static function growth(?string $current, ?string $previous): ?string
    {
        if ($current === null || $previous === null || bccomp($previous, '0', 2) === 0) {
            return null;
        }
        $denominator = bccomp($previous, '0', 2) < 0 ? bcsub('0', $previous, 2) : $previous;

        return ReportPeriod::round(bcmul(bcdiv(bcsub($current, $previous, 2), $denominator, 8), '100', 6));
    }

    private function payload(array $criteria): array
    {
        $payload = $this->analytics->aggregate($criteria);
        $payload['comparison'] = null;
        if ($other = ReportPeriod::comparison($criteria)) {
            $baseline = $this->analytics->aggregate($other);
            $growth = [];
            foreach (['revenue', 'operating_expenses', 'payroll', 'profit_loss'] as $metric) {
                $growth[$metric] = self::growth($payload['totals'][$metric], $baseline['totals'][$metric]);
            }
            $payload['comparison'] = ['type' => $criteria['comparison'], 'baseline' => $baseline, 'growth_percent' => $growth,
                'growth_policy' => 'Change divided by absolute baseline; null for zero baseline or unavailable measures. Provisional results are not final.'];
            $payload['provisional'] = $payload['provisional'] || $baseline['provisional'];
        } elseif (($criteria['comparison'] ?? 'none') === 'day_vs_night') {
            $day = $this->analytics->aggregate(array_replace($criteria, ['scope' => 'day']));
            $night = $this->analytics->aggregate(array_replace($criteria, ['scope' => 'night']));
            $payload['comparison'] = ['type' => 'day_vs_night', 'day' => $day, 'night' => $night];
            $payload['provisional'] = $payload['provisional'] || $day['provisional'] || $night['provisional'];
        } elseif (($criteria['comparison'] ?? 'none') === 'departments') {
            $rows = collect($payload['departments'])->keyBy('department_id');
            $payload['comparison'] = ['type' => 'departments', 'departments' => array_map(fn ($id) => $rows->get($id) ??
                ['department_id' => $id, 'name' => 'Department #'.$id, 'revenue' => '0.00', 'direct_expenses' => '0.00', 'payroll' => '0.00', 'contribution_before_unallocated_expenses' => '0.00'], $criteria['department_ids']),
                'unallocated_operating_expenses' => $payload['unallocated_operating_expenses']];
        }
        $payload['generated_at'] = now()->toIso8601String();
        $payload['currency'] = 'UGX';

        return $payload;
    }

    public function create(int $actor, array $data): FinancialReport
    {
        return DB::transaction(function () use ($actor, $data) {
            CorrectionService::lock();
            $criteria = array_intersect_key($data, array_flip(['period', 'date', 'scope', 'comparison', 'department_ids']));
            $criteria['comparison'] ??= 'none';

            return $this->save($actor, $criteria, $data['reason']);
        }, 3);
    }

    private function save(int $actor, array $criteria, string $reason, ?FinancialReport $parent = null): FinancialReport
    {
        $period = ReportPeriod::resolve($criteria);
        $report = FinancialReport::create(['family_id' => $parent?->family_id ?? (string) Str::uuid(), 'revision' => ($parent?->revision ?? 0) + 1,
            'parent_id' => $parent?->id, 'criteria' => $criteria, 'period_start' => $period['start'], 'period_end' => $period['end'], 'scope' => $period['scope'],
            'source_fingerprint' => $this->fingerprint($criteria), 'payload' => $this->payload($criteria), 'generated_by' => $actor]);
        $this->audit->record($actor, $parent ? 'report.refreshed' : 'report.generated', 'financial_report', (string) $report->id, null,
            ['family_id' => $report->family_id, 'revision' => $report->revision, 'criteria' => $criteria, 'source_fingerprint' => $report->source_fingerprint], $reason);

        return $report;
    }

    public function refresh(int $actor, int $id, string $reason): FinancialReport
    {
        return DB::transaction(function () use ($actor, $id, $reason) {
            CorrectionService::lock();
            $report = FinancialReport::findOrFail($id);
            if (FinancialReport::where('family_id', $report->family_id)->where('revision', '>', $report->revision)->exists()) {
                throw new ShiftException('REPORT_SUPERSEDED', 'Refresh the latest revision of this report.');
            }

            return $this->outdated($report) ? $this->save($actor, $report->criteria, $reason, $report) : $report;
        }, 3);
    }
}
