<?php

namespace Database\Factories;

use App\Models\Department;
use App\Models\Service;
use Illuminate\Database\Eloquent\Factories\Factory;

class ServiceFactory extends Factory
{
    protected $model = Service::class;

    public function definition(): array
    {
        return ['department_id' => Department::factory(), 'code' => 'TEST_'.strtoupper(fake()->unique()->lexify('????????')),
            'name' => 'Synthetic service '.fake()->unique()->word()];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (Service $service) {
            $service->prices()->create(['amount' => '1000.00', 'service_version' => 1,
                'effective_at' => now(), 'reason' => 'Synthetic test fixture']);
        });
    }
}
