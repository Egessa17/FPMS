<?php

namespace Database\Factories;

use App\Models\Shift;
use App\Models\UnlockRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class UnlockRequestFactory extends Factory
{
    protected $model = UnlockRequest::class;

    public function definition(): array
    {
        return ['shift_id' => Shift::factory(), 'shift_version' => 1, 'shift_revision' => 1, 'category' => 'entry_error',
            'private_note' => 'Synthetic private explanation', 'requested_by' => User::factory()];
    }
}
