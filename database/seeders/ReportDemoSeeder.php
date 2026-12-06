<?php

namespace Database\Seeders;

use App\Models\FinancialReport;
use Illuminate\Database\Seeder;
use LogicException;

class ReportDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('testing') || config('database.connections.pgsql.database') !== 'pfms_test') {
            throw new LogicException('Synthetic report fixtures are restricted to pfms_test.');
        }
        FinancialReport::factory()->create();
    }
}
