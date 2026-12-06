<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
        CREATE TABLE payroll_rate_sets (
            id bigserial PRIMARY KEY, effective_from date NOT NULL, fingerprint varchar(64) NOT NULL UNIQUE,
            rules jsonb NOT NULL, source text NOT NULL, created_at timestamptz NOT NULL DEFAULT now());
        CREATE TABLE staff_pay_profiles (
            id bigserial PRIMARY KEY, staff_member_id bigint NOT NULL UNIQUE REFERENCES staff_members(id) ON DELETE RESTRICT,
            monthly_salary numeric(18,2) NOT NULL CHECK(monthly_salary>=0), tax_residency varchar(16) NOT NULL CHECK(tax_residency IN ('resident','non_resident')),
            tax_mode varchar(16) NOT NULL CHECK(tax_mode IN ('primary','secondary')), nssf_eligible boolean NOT NULL,
            nssf_reason text, bank_name text, bank_account text, version integer NOT NULL DEFAULT 1 CHECK(version>0), updated_by bigint NOT NULL REFERENCES users(id),
            created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now());
        CREATE TABLE director_loans (
            id bigserial PRIMARY KEY, director_id bigint NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
            description varchar(250) NOT NULL, opening_date date NOT NULL, opening_principal numeric(18,2) NOT NULL CHECK(opening_principal>=0),
            status varchar(16) NOT NULL CHECK(status IN ('pending','active','rejected')), version integer NOT NULL DEFAULT 1 CHECK(version>0),
            created_by bigint NOT NULL REFERENCES users(id), reason text NOT NULL, decided_by bigint REFERENCES users(id), decision_reason text,
            decided_at timestamptz, created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now());
        CREATE TABLE payroll_runs (
            id bigserial PRIMARY KEY, month date NOT NULL UNIQUE CHECK(EXTRACT(DAY FROM month)=1),
            status varchar(16) NOT NULL DEFAULT 'draft' CHECK(status IN ('draft','submitted','approved','rejected')),
            version integer NOT NULL DEFAULT 1 CHECK(version>0), revision integer NOT NULL DEFAULT 1 CHECK(revision>0),
            rate_set_id bigint NOT NULL REFERENCES payroll_rate_sets(id), totals jsonb,
            created_by bigint NOT NULL REFERENCES users(id), submitted_by bigint REFERENCES users(id), submitted_at timestamptz,
            decided_by bigint REFERENCES users(id), decided_at timestamptz, decision_reason text,
            created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now());
        CREATE TABLE payroll_lines (
            id bigserial PRIMARY KEY, payroll_run_id bigint NOT NULL REFERENCES payroll_runs(id) ON DELETE RESTRICT,
            staff_member_id bigint NOT NULL REFERENCES staff_members(id) ON DELETE RESTRICT, snapshot jsonb NOT NULL,
            created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(), UNIQUE(payroll_run_id,staff_member_id));
        CREATE TABLE payroll_versions (
            id bigserial PRIMARY KEY, payroll_run_id bigint NOT NULL REFERENCES payroll_runs(id) ON DELETE RESTRICT,
            revision integer NOT NULL, snapshot jsonb NOT NULL, created_by bigint NOT NULL REFERENCES users(id),
            created_at timestamptz NOT NULL DEFAULT now(), UNIQUE(payroll_run_id,revision));
        CREATE TABLE payroll_expenses (
            id bigserial PRIMARY KEY, payroll_run_id bigint NOT NULL UNIQUE REFERENCES payroll_runs(id) ON DELETE RESTRICT,
            month date NOT NULL, amount numeric(18,2) NOT NULL CHECK(amount>=0), gross numeric(18,2) NOT NULL CHECK(gross>=0),
            employer_nssf numeric(18,2) NOT NULL CHECK(employer_nssf>=0), approved_by bigint NOT NULL REFERENCES users(id), created_at timestamptz NOT NULL DEFAULT now());
        CREATE TABLE advance_recoveries (
            id bigserial PRIMARY KEY, payroll_run_id bigint NOT NULL REFERENCES payroll_runs(id), staff_member_id bigint NOT NULL REFERENCES staff_members(id),
            amount numeric(18,2) NOT NULL CHECK(amount>0), created_at timestamptz NOT NULL DEFAULT now(), UNIQUE(payroll_run_id,staff_member_id));
        CREATE TABLE treasury_entries (
            id bigserial PRIMARY KEY, shift_id bigint NOT NULL REFERENCES shifts(id) ON DELETE RESTRICT,
            kind varchar(24) NOT NULL CHECK(kind IN ('loan_received','loan_repaid','advance_disbursed','payroll_net','payroll_paye','payroll_nssf','payroll_lst')),
            loan_id bigint REFERENCES director_loans(id), payroll_run_id bigint REFERENCES payroll_runs(id), staff_member_id bigint REFERENCES staff_members(id),
            amount numeric(18,2) NOT NULL CHECK(amount>0), channel varchar(20) NOT NULL CHECK(channel IN ('cash','mtn_momo','airtel_money','airtel_merchant','bank_transfer')),
            reference varchar(160) NOT NULL, idempotency_key uuid NOT NULL UNIQUE, request_hash varchar(64) NOT NULL,
            created_by bigint NOT NULL REFERENCES users(id), reason text NOT NULL, created_at timestamptz NOT NULL DEFAULT now(),
            CHECK((kind IN ('loan_received','loan_repaid') AND loan_id IS NOT NULL AND payroll_run_id IS NULL AND staff_member_id IS NULL)
                OR (kind='advance_disbursed' AND staff_member_id IS NOT NULL AND loan_id IS NULL AND payroll_run_id IS NULL)
                OR (kind='payroll_net' AND payroll_run_id IS NOT NULL AND staff_member_id IS NOT NULL AND loan_id IS NULL)
                OR (kind IN ('payroll_paye','payroll_nssf','payroll_lst') AND payroll_run_id IS NOT NULL AND staff_member_id IS NULL AND loan_id IS NULL)));
        CREATE INDEX treasury_entries_loan ON treasury_entries(loan_id);
        CREATE INDEX treasury_entries_staff ON treasury_entries(staff_member_id);
        CREATE INDEX treasury_entries_run ON treasury_entries(payroll_run_id);
        CREATE INDEX treasury_entries_shift ON treasury_entries(shift_id);
        CREATE TABLE treasury_voids (
            id bigserial PRIMARY KEY, entry_id bigint NOT NULL UNIQUE REFERENCES treasury_entries(id), created_by bigint NOT NULL REFERENCES users(id),
            reason text NOT NULL, created_at timestamptz NOT NULL DEFAULT now());

        CREATE OR REPLACE FUNCTION pfms_protect_payroll() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            IF OLD.status='approved' THEN RAISE EXCEPTION 'Approved payroll is immutable'; END IF;
            IF TG_OP='DELETE' THEN RETURN OLD; END IF;
            IF OLD.status='submitted' AND NEW.status NOT IN ('approved','rejected') THEN RAISE EXCEPTION 'Submitted payroll requires a decision'; END IF;
            RETURN NEW;
        END $$;
        CREATE TRIGGER payroll_locked BEFORE UPDATE OR DELETE ON payroll_runs FOR EACH ROW EXECUTE FUNCTION pfms_protect_payroll();
        CREATE OR REPLACE FUNCTION pfms_protect_payroll_line() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            IF TG_OP<>'INSERT' THEN
                PERFORM 1 FROM payroll_runs WHERE id=OLD.payroll_run_id AND status IN ('submitted','approved') FOR UPDATE;
                IF FOUND THEN RAISE EXCEPTION 'Submitted payroll lines are immutable'; END IF;
            END IF;
            IF TG_OP<>'DELETE' THEN
                PERFORM 1 FROM payroll_runs WHERE id=NEW.payroll_run_id AND status IN ('submitted','approved') FOR UPDATE;
                IF FOUND THEN RAISE EXCEPTION 'Submitted payroll lines are immutable'; END IF;
                RETURN NEW;
            END IF;
            RETURN OLD;
        END $$;
        CREATE TRIGGER payroll_line_locked BEFORE INSERT OR UPDATE OR DELETE ON payroll_lines FOR EACH ROW EXECUTE FUNCTION pfms_protect_payroll_line();
        CREATE TRIGGER treasury_shift_locked BEFORE INSERT ON treasury_entries FOR EACH ROW EXECUTE FUNCTION pfms_protect_shift_child();
        CREATE OR REPLACE FUNCTION pfms_protect_treasury_void() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            PERFORM 1 FROM treasury_entries e JOIN shifts s ON s.id=e.shift_id WHERE e.id=NEW.entry_id AND s.status='closed' FOR UPDATE OF s;
            IF FOUND THEN RAISE EXCEPTION 'Unlock the original shift before voiding a treasury entry'; END IF;
            RETURN NEW;
        END $$;
        CREATE TRIGGER treasury_void_shift_locked BEFORE INSERT ON treasury_voids FOR EACH ROW EXECUTE FUNCTION pfms_protect_treasury_void();
        DO $$
        DECLARE t text; r text;
        BEGIN
            FOREACH t IN ARRAY ARRAY['payroll_rate_sets','staff_pay_profiles','director_loans','payroll_runs','payroll_lines','payroll_versions','payroll_expenses','advance_recoveries','treasury_entries','treasury_voids']
            LOOP
                EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY',t);
                FOREACH r IN ARRAY ARRAY['anon','authenticated'] LOOP
                    IF EXISTS(SELECT 1 FROM pg_roles WHERE rolname=r) THEN EXECUTE format('REVOKE ALL ON TABLE %I FROM %I',t,r); END IF;
                END LOOP;
                EXECUTE format('CREATE TRIGGER %I BEFORE TRUNCATE ON %I FOR EACH STATEMENT EXECUTE FUNCTION pfms_reject_financial_mutation()',t||'_no_truncate',t);
            END LOOP;
            FOREACH t IN ARRAY ARRAY['payroll_rate_sets','payroll_versions','payroll_expenses','advance_recoveries','treasury_entries','treasury_voids']
            LOOP
                EXECUTE format('CREATE TRIGGER %I BEFORE UPDATE OR DELETE ON %I FOR EACH STATEMENT EXECUTE FUNCTION pfms_reject_financial_mutation()',t||'_immutable',t);
            END LOOP;
        END $$;
        SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Restore a verified backup instead of deleting payroll and financing history.');
    }
};
