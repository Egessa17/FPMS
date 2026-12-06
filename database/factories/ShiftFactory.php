<?php

namespace Database\Factories;

use App\Models\FinancialOpening;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class ShiftFactory extends Factory
{
    protected $model = Shift::class;

    public function definition(): array
    {
        return ['financial_opening_id' => FinancialOpening::factory()->approved(), 'business_date' => '2026-01-01',
            'period' => 'day', 'order_key' => '2026-01-01_0', 'created_by' => User::factory(), 'opening_cash' => '10000.00', 'opening_debt' => '5000.00'];
    }
}
