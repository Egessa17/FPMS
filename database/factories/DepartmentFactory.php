<?php

namespace Database\Factories;

use App\Models\Department;
use Illuminate\Database\Eloquent\Factories\Factory;

class DepartmentFactory extends Factory
{
    protected $model = Department::class;

    public function definition(): array
    {
        return ['code' => 'TEST_'.strtoupper(fake()->unique()->lexify('????????')),
            'name' => 'Synthetic '.fake()->unique()->word(), 'day_shift' => true, 'night_shift' => true];
    }
}
