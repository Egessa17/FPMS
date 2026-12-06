<?php

namespace Database\Factories;

use App\Models\SupplierInvoice;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class SupplierInvoiceFactory extends Factory
{
    protected $model = SupplierInvoice::class;

    public function definition(): array
    {
        return ['supplier_name' => 'Synthetic Supplier', 'invoice_number' => fake()->unique()->bothify('SYN-######'),
            'invoice_date' => '2026-01-01', 'total' => '1000.00', 'created_by' => User::factory(), 'reason' => 'Synthetic invoice'];
    }
}
