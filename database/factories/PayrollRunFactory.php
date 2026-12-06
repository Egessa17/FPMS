<?php

namespace Database\Factories;

use App\Models\PayrollRun;
use App\Models\User;
use Database\Seeders\PayrollRateSeeder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

class PayrollRunFactory extends Factory
{
    protected $model = PayrollRun::class;

    public function definition(): array
    {
        return ['month' => '2026-09-01', 'created_by' => User::factory(), 'rate_set_id' => function () {
            app(PayrollRateSeeder::class)->run();

            return DB::table('payroll_rate_sets')->where('effective_from', '2026-07-01')->value('id');
        }];
    }
}
