<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name', 120);
            $table->boolean('day_shift');
            $table->boolean('night_shift');
            $this->lifecycle($table);
        });
        DB::statement('CREATE UNIQUE INDEX departments_name_unique ON departments (lower(name))');
        DB::statement("ALTER TABLE departments ADD CONSTRAINT departments_shift_rules CHECK (
            (code = 'PHARMACY' AND NOT day_shift AND NOT night_shift)
            OR (code IN ('RADIOLOGY', 'DENTAL') AND day_shift AND NOT night_shift)
            OR (code NOT IN ('PHARMACY', 'RADIOLOGY', 'DENTAL') AND (day_shift OR night_shift)))");
        Schema::create('services', function (Blueprint $table) {
            $table->id();
            $table->foreignId('department_id')->constrained()->restrictOnDelete();
            $table->string('code', 32)->unique();
            $table->string('name', 160);
            $this->lifecycle($table);
        });
        DB::statement('CREATE UNIQUE INDEX services_department_name_unique ON services (department_id, lower(name))');
        Schema::create('service_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 18, 2);
            $table->unsignedInteger('service_version');
            $table->timestampTz('effective_at', 6);
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('reason');
            $table->unique(['service_id', 'service_version']);
            $table->index(['service_id', 'effective_at']);
        });
        DB::statement('ALTER TABLE service_prices ADD CONSTRAINT service_prices_nonnegative CHECK (amount >= 0)');
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION pfms_reject_price_mutation() RETURNS trigger
            LANGUAGE plpgsql AS $$ BEGIN
                RAISE EXCEPTION 'Service price history is append-only';
            END $$;
            CREATE TRIGGER service_prices_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON service_prices
                FOR EACH STATEMENT EXECUTE FUNCTION pfms_reject_price_mutation();
            SQL);
        Schema::create('staff_members', function (Blueprint $table) {
            $table->id();
            $table->string('staff_number', 32)->unique();
            $table->foreignId('department_id')->constrained()->restrictOnDelete();
            $table->string('name', 160);
            $table->string('role', 120);
            $this->lifecycle($table);
        });
        foreach (['departments', 'services', 'staff_members'] as $table) {
            DB::statement('ALTER TABLE "'.$table.'" ADD CONSTRAINT "'.$table.'_version_positive" CHECK (version >= 1)');
            DB::statement('ALTER TABLE "'.$table.'" ADD CONSTRAINT "'.$table.'_lifecycle_consistent" CHECK (
                (is_active AND deactivated_at IS NULL AND deactivation_reason IS NULL)
                OR (NOT is_active AND deactivated_at IS NOT NULL AND deactivation_reason IS NOT NULL))');
        }
        foreach (['departments', 'services', 'service_prices', 'staff_members'] as $table) {
            DB::statement('ALTER TABLE "'.$table.'" ENABLE ROW LEVEL SECURITY');
            foreach (['anon', 'authenticated'] as $role) {
                if (DB::selectOne('SELECT 1 FROM pg_roles WHERE rolname = ?', [$role])) {
                    DB::statement('REVOKE ALL ON TABLE "'.$table.'" FROM "'.$role.'"');
                }
            }
        }
    }

    private function lifecycle(Blueprint $table): void
    {
        $table->boolean('is_active')->default(true)->index();
        $table->unsignedInteger('version')->default(1);
        $table->timestampTz('deactivated_at')->nullable();
        $table->text('deactivation_reason')->nullable();
        $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
        $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
        $table->timestampsTz();
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_members');
        Schema::dropIfExists('service_prices');
        DB::statement('DROP FUNCTION IF EXISTS pfms_reject_price_mutation()');
        Schema::dropIfExists('services');
        Schema::dropIfExists('departments');
    }
};
