<?php

namespace Database\Factories;

use App\Models\FinancialReport;
use App\Models\User;
use App\Services\ReportAnalytics;
use App\Services\ReportService;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<FinancialReport> */
class FinancialReportFactory extends Factory
{
    public function definition(): array
    {
        $criteria = ['period' => 'daily', 'date' => '2026-01-01', 'scope' => 'daily', 'comparison' => 'none'];

        return ['family_id' => (string) Str::uuid(), 'revision' => 1, 'criteria' => $criteria, 'period_start' => '2026-01-01', 'period_end' => '2026-01-01',
            'scope' => 'daily', 'source_fingerprint' => app(ReportService::class)->fingerprint($criteria),
            'payload' => app(ReportAnalytics::class)->aggregate($criteria) + ['comparison' => null, 'currency' => 'UGX', 'generated_at' => now()->toIso8601String()],
            'generated_by' => User::factory()];
    }
}
