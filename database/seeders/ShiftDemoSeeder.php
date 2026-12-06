<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Services\SetupService;
use Illuminate\Database\Seeder;
use LogicException;

class ShiftDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('testing') || config('database.connections.pgsql.database') !== 'pfms_test') {
            throw new LogicException('Synthetic shift fixtures are restricted to pfms_test.');
        }
        $this->call([DepartmentSeeder::class, SetupDemoSeeder::class]);
        $department = Department::where('code', 'PHARMACY')->firstOrFail();
        $setup = app(SetupService::class);
        if (! $department->services()->where('code', 'SYNTHETIC_DRUG')->exists()) {
            $setup->createService(null, ['department_id' => $department->id, 'code' => 'SYNTHETIC_DRUG',
                'name' => 'Synthetic Pharmacy Product', 'unit' => 'Tablet', 'category' => 'Synthetic', 'price' => '500.00']);
        }
        if (! $department->staffMembers()->where('name', 'Synthetic Pharmacist')->exists()) {
            $setup->createStaff(null, ['department_id' => $department->id, 'name' => 'Synthetic Pharmacist', 'role' => 'Pharmacist']);
        }
    }
}
