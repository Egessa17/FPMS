<?php

namespace Database\Factories;

use App\Models\Department;
use App\Models\StaffMember;
use Illuminate\Database\Eloquent\Factories\Factory;

class StaffMemberFactory extends Factory
{
    protected $model = StaffMember::class;

    public function definition(): array
    {
        return ['department_id' => Department::factory(), 'staff_number' => 'TEST_'.strtoupper(fake()->unique()->lexify('????????')),
            'name' => 'Synthetic '.fake()->name(), 'role' => 'Synthetic Clinician'];
    }
}
