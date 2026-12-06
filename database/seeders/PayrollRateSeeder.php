<?php

namespace Database\Seeders;

use App\Services\AuditLogger;
use App\Services\CorrectionService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PayrollRateSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            CorrectionService::lock();
            foreach (config('payroll.rate_sets') as $rate) {
                $fingerprint = hash('sha256', json_encode($rate, JSON_THROW_ON_ERROR));
                if (DB::table('payroll_rate_sets')->where('fingerprint', $fingerprint)->exists()) {
                    continue;
                }
                $id = DB::table('payroll_rate_sets')->insertGetId(['effective_from' => $rate['effective_from'],
                    'fingerprint' => $fingerprint, 'rules' => json_encode($rate['rules'], JSON_THROW_ON_ERROR), 'source' => $rate['source'], 'created_at' => now()]);
                app(AuditLogger::class)->record(null, 'payroll.rates_seeded', 'payroll_rate_set', (string) $id, null, $rate, 'Versioned statutory rate configuration');
            }
        });
    }
}
