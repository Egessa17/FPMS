<?php

namespace Database\Factories;

use App\Models\FinancialOpening;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class FinancialOpeningFactory extends Factory
{
    protected $model = FinancialOpening::class;

    public function definition(): array
    {
        return ['business_date' => '2026-01-01', 'cash' => '10000.00', 'debt' => '5000.00',
            'submitted_by' => User::factory(), 'reason' => 'Synthetic opening'];
    }

    public function approved(): static
    {
        return $this->state(fn () => ['status' => 'approved', 'version' => 2, 'decided_by' => User::factory(), 'decided_at' => now(), 'decision_reason' => 'Synthetic approval']);
    }
}
