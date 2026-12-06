<?php

namespace Database\Factories;

use App\Models\StaffMember;
use App\Models\StaffPayProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class StaffPayProfileFactory extends Factory
{
    protected $model = StaffPayProfile::class;

    public function definition(): array
    {
        return ['staff_member_id' => StaffMember::factory(), 'monthly_salary' => '500000.00', 'tax_residency' => 'resident', 'tax_mode' => 'primary',
            'nssf_eligible' => true, 'updated_by' => User::factory()];
    }
}
