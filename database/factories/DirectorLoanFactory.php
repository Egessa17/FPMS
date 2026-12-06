<?php

namespace Database\Factories;

use App\Models\DirectorLoan;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class DirectorLoanFactory extends Factory
{
    protected $model = DirectorLoan::class;

    public function definition(): array
    {
        return ['director_id' => User::factory()->state(fn () => ['role_id' => Role::firstOrCreate(['name' => 'director'])->id]),
            'description' => 'Synthetic working capital loan', 'opening_date' => '2026-01-01', 'opening_principal' => '0.00',
            'status' => 'active', 'created_by' => User::factory(), 'reason' => 'Synthetic financing fixture'];
    }
}
