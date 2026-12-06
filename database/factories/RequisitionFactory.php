<?php

namespace Database\Factories;

use App\Models\Department;
use App\Models\Requisition;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class RequisitionFactory extends Factory
{
    protected $model = Requisition::class;

    public function definition(): array
    {
        return ['department_id' => Department::factory(), 'department_name' => 'Synthetic Department',
            'item' => 'Synthetic supplies', 'requester_name' => 'Synthetic Requester', 'amount' => '1000.00',
            'submitted_by' => User::factory(), 'reason' => 'Synthetic purchasing fixture'];
    }

    public function approved(): static
    {
        return $this->state(fn () => ['status' => 'approved', 'decided_by' => User::factory(), 'decided_at' => now(), 'decision_reason' => 'Synthetic approval']);
    }
}
