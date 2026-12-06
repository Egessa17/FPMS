<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\StaffMember;
use App\Services\SetupService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use LogicException;

class SetupDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('testing') || config('database.connections.pgsql.database') !== 'pfms_test') {
            throw new LogicException('Synthetic setup data is restricted to the isolated pfms_test database.');
        }
        DB::transaction(function () {
            $setup = app(SetupService::class);
            $department = Department::where('code', 'SYNTHETIC_OUTPATIENT')->first()
                ?? $setup->createDepartment(null, ['code' => 'SYNTHETIC_OUTPATIENT', 'name' => 'Synthetic Outpatient', 'day_shift' => true, 'night_shift' => true]);
            if (! $department->services()->where('code', 'SYNTHETIC_CONSULT')->exists()) {
                $setup->createService(null, ['department_id' => $department->id, 'code' => 'SYNTHETIC_CONSULT',
                    'name' => 'Synthetic Consultation', 'price' => '10000.00']);
            }
            if (! StaffMember::where('department_id', $department->id)->where('name', 'Synthetic Staff Member')->exists()) {
                $setup->createStaff(null, ['department_id' => $department->id, 'name' => 'Synthetic Staff Member', 'role' => 'Synthetic Clinician']);
            }
        });
    }
}
