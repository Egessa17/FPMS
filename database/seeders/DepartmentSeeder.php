<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Services\SetupService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DepartmentSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            DB::select('SELECT pg_advisory_xact_lock(7420192)');
            foreach (['RADIOLOGY' => 'Radiology', 'DENTAL' => 'Dental', 'PHARMACY' => 'Pharmacy'] as $code => $name) {
                if (! Department::where('code', $code)->exists()) {
                    app(SetupService::class)->createDepartment(null, [
                        'code' => $code, 'name' => $name, 'day_shift' => $code !== 'PHARMACY', 'night_shift' => false,
                    ]);
                }
            }
        });
    }
}
