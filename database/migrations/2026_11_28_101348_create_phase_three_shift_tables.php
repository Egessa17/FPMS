<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('services', function (Blueprint $t) {
            $t->string('unit', 40)->default('Unit');
            $t->string('source_product_code', 80)->nullable()->unique();
            $t->string('category', 120)->nullable();
        });
        Schema::create('financial_openings', function (Blueprint $t) {
            $t->id();
            $t->date('business_date');
            $t->decimal('cash', 18, 2);
            $t->decimal('debt', 18, 2);
            $t->string('status', 16)->default('pending');
            $t->unsignedInteger('version')->default(1);
            $t->text('reason');
            $t->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->text('decision_reason')->nullable();
            $t->timestampTz('decided_at')->nullable();
            $t->timestampsTz();
        });
        DB::statement("CREATE UNIQUE INDEX financial_openings_single_live ON financial_openings ((1)) WHERE status IN ('pending','approved')");
        DB::statement("ALTER TABLE financial_openings ADD CONSTRAINT opening_values CHECK (cash >= 0 AND debt >= 0 AND version > 0 AND status IN ('pending','approved','rejected'))");
        Schema::create('shifts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('financial_opening_id')->constrained()->restrictOnDelete();
            $t->date('business_date');
            $t->string('period', 5);
            $t->string('order_key', 12)->unique();
            $t->string('status', 8)->default('draft');
            $t->unsignedInteger('version')->default(1);
            $t->decimal('opening_cash', 18, 2);
            $t->decimal('opening_debt', 18, 2);
            $t->decimal('cash_counted', 18, 2)->nullable();
            $t->decimal('banked', 18, 2)->nullable();
            $t->string('bank_reference', 160)->nullable();
            $t->text('variance_reason')->nullable();
            $t->jsonb('closed_totals')->nullable();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestampTz('closed_at')->nullable();
            $t->timestampsTz();
            $t->unique(['business_date', 'period']);
        });
        DB::statement("CREATE UNIQUE INDEX shifts_single_draft ON shifts ((1)) WHERE status = 'draft'");
        DB::statement("ALTER TABLE shifts ADD CONSTRAINT shift_values CHECK (period IN ('day','night') AND status IN ('draft','closed') AND version > 0 AND opening_cash >= 0 AND opening_debt >= 0 AND (cash_counted IS NULL OR cash_counted >= 0) AND (banked IS NULL OR banked >= 0) AND ((status = 'draft' AND closed_totals IS NULL AND closed_at IS NULL AND closed_by IS NULL) OR (status = 'closed' AND closed_totals IS NOT NULL AND closed_at IS NOT NULL AND closed_by IS NOT NULL)))");
        Schema::create('shift_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('shift_id')->constrained()->restrictOnDelete();
            $t->foreignId('service_id')->constrained()->restrictOnDelete();
            $t->foreignId('service_price_id')->constrained()->restrictOnDelete();
            $t->foreignId('department_id')->constrained()->restrictOnDelete();
            $t->string('department_name', 120);
            $t->string('service_name', 160);
            $t->string('service_code', 32);
            $t->string('unit', 40);
            $t->decimal('catalogue_price', 18, 2);
            $t->decimal('unit_price', 18, 2);
            $t->decimal('quantity', 12, 3);
            $t->jsonb('splits');
            $t->jsonb('amounts');
            $t->decimal('gross', 18, 2);
            $t->text('reason');
            $t->timestampsTz();
        });
        DB::statement('ALTER TABLE shift_lines ADD CONSTRAINT line_values CHECK (quantity > 0 AND unit_price >= 0 AND catalogue_price >= 0 AND gross >= 0)');
        Schema::create('shift_staff', function (Blueprint $t) {
            $t->id();
            $t->foreignId('shift_id')->constrained()->restrictOnDelete();
            $t->foreignId('staff_member_id')->constrained()->restrictOnDelete();
            $t->foreignId('department_id')->constrained()->restrictOnDelete();
            $t->string('name', 160);
            $t->string('role', 120);
            $t->string('department_name', 120);
            $t->unique(['shift_id', 'staff_member_id']);
        });
        Schema::create('shift_movements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('shift_id')->constrained()->restrictOnDelete();
            $t->string('kind', 16);
            $t->string('channel', 20);
            $t->decimal('amount', 18, 2);
            $t->string('description', 250);
            $t->text('reason');
            $t->timestampsTz();
        });
        DB::statement("ALTER TABLE shift_movements ADD CONSTRAINT movement_values CHECK (amount > 0 AND kind IN ('expense','debt_recovery') AND channel IN ('cash','mtn_momo','airtel_money','airtel_merchant'))");
        Schema::create('shift_postings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('shift_id')->unique()->constrained()->restrictOnDelete();
            $t->decimal('cash_after', 18, 2);
            $t->decimal('debt_after', 18, 2);
            $t->decimal('credit_given', 18, 2);
            $t->decimal('debt_recovered', 18, 2);
            $t->timestampTz('posted_at');
        });
        DB::statement('ALTER TABLE shift_postings ADD CONSTRAINT posting_values CHECK (cash_after >= 0 AND debt_after >= 0 AND credit_given >= 0 AND debt_recovered >= 0)');
        Schema::create('shift_notices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('shift_id')->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->timestampTz('created_at');
            $t->unique(['shift_id', 'user_id']);
        });
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION pfms_protect_closed_shift() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.status = 'closed' THEN RAISE EXCEPTION 'Closed shift is immutable'; END IF;
                IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER shifts_closed_immutable BEFORE UPDATE OR DELETE ON shifts FOR EACH ROW EXECUTE FUNCTION pfms_protect_closed_shift();
            CREATE OR REPLACE FUNCTION pfms_protect_shift_child() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP <> 'INSERT' THEN
                    PERFORM 1 FROM shifts WHERE id = OLD.shift_id AND status = 'closed' FOR UPDATE;
                    IF FOUND THEN RAISE EXCEPTION 'Closed shift details are immutable'; END IF;
                END IF;
                IF TG_OP <> 'DELETE' THEN
                    PERFORM 1 FROM shifts WHERE id = NEW.shift_id AND status = 'closed' FOR UPDATE;
                    IF FOUND THEN RAISE EXCEPTION 'Closed shift details are immutable'; END IF;
                    RETURN NEW;
                END IF;
                RETURN OLD;
            END $$;
            CREATE OR REPLACE FUNCTION pfms_protect_opening() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.status <> 'pending' THEN RAISE EXCEPTION 'Decided opening is immutable'; END IF;
                IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER opening_decided_immutable BEFORE UPDATE OR DELETE ON financial_openings FOR EACH ROW EXECUTE FUNCTION pfms_protect_opening();
            CREATE OR REPLACE FUNCTION pfms_reject_financial_mutation() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN RAISE EXCEPTION 'Posted financial history is immutable'; END $$;
            CREATE TRIGGER shift_postings_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON shift_postings FOR EACH STATEMENT EXECUTE FUNCTION pfms_reject_financial_mutation();
            SQL);
        foreach (['shift_lines', 'shift_staff', 'shift_movements'] as $table) {
            DB::statement("CREATE TRIGGER {$table}_closed_immutable BEFORE INSERT OR UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION pfms_protect_shift_child()");
        }
        foreach (['financial_openings', 'shifts', 'shift_lines', 'shift_staff', 'shift_movements'] as $table) {
            DB::statement("CREATE TRIGGER {$table}_no_truncate BEFORE TRUNCATE ON {$table} FOR EACH STATEMENT EXECUTE FUNCTION pfms_reject_financial_mutation()");
        }
        foreach (['financial_openings', 'shifts', 'shift_lines', 'shift_staff', 'shift_movements', 'shift_postings', 'shift_notices'] as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            foreach (['anon', 'authenticated'] as $role) {
                if (DB::selectOne('SELECT 1 FROM pg_roles WHERE rolname = ?', [$role])) {
                    DB::statement("REVOKE ALL ON TABLE {$table} FROM {$role}");
                }
            }
        }
    }

    public function down(): void
    {
        foreach (['shift_notices', 'shift_postings', 'shift_movements', 'shift_staff', 'shift_lines', 'shifts', 'financial_openings'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['pfms_protect_closed_shift', 'pfms_protect_shift_child', 'pfms_protect_opening', 'pfms_reject_financial_mutation'] as $function) {
            DB::statement("DROP FUNCTION IF EXISTS {$function}()");
        }
        Schema::table('services', fn (Blueprint $t) => $t->dropColumn(['unit', 'source_product_code', 'category']));
    }
};
