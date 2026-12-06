<?php

namespace Database\Seeders;

use App\Models\StaffPayProfile;
use Illuminate\Database\Seeder;
use LogicException;

class PayrollDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('testing') || config('database.connections.pgsql.database') !== 'pfms_test') {
            throw new LogicException('Synthetic payroll fixtures are restricted to pfms_test.');
        }
        $this->call([RolePermissionSeeder::class, PayrollRateSeeder::class]);
        StaffPayProfile::factory()->create();
    }
}
