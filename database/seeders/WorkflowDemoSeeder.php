<?php

namespace Database\Seeders;

use App\Models\Requisition;
use App\Models\SupplierInvoice;
use Illuminate\Database\Seeder;
use LogicException;

class WorkflowDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('testing') || config('database.connections.pgsql.database') !== 'pfms_test') {
            throw new LogicException('Synthetic workflow fixtures are restricted to pfms_test.');
        }
        $this->call(RolePermissionSeeder::class);
        $requisition = Requisition::factory()->approved()->create();
        SupplierInvoice::factory()->create(['requisition_id' => $requisition->id]);
    }
}
