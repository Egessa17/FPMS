<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
        ALTER TABLE shifts ADD COLUMN revision integer NOT NULL DEFAULT 0,
            ADD COLUMN review_required boolean NOT NULL DEFAULT false,
            ADD COLUMN unlock_request_id bigint,
            ADD COLUMN balance_source_request_id bigint;
        DROP TRIGGER shifts_closed_immutable ON shifts;
        UPDATE shifts SET revision=1 WHERE status='closed';
        ALTER TABLE shifts DROP CONSTRAINT shift_values;
        ALTER TABLE shifts ADD CONSTRAINT shift_values CHECK (
            period IN ('day','night') AND status IN ('draft','reopened','closed') AND version>0 AND revision>=0
            AND opening_cash>=0 AND opening_debt>=0
            AND (cash_counted IS NULL OR cash_counted>=0) AND (banked IS NULL OR banked>=0)
            AND ((status='draft' AND closed_totals IS NULL AND closed_at IS NULL AND closed_by IS NULL)
                OR (status IN ('closed','reopened') AND closed_totals IS NOT NULL AND closed_at IS NOT NULL AND closed_by IS NOT NULL AND revision>=1)));
        CREATE UNIQUE INDEX shifts_single_reopened ON shifts ((1)) WHERE status='reopened';
        ALTER TABLE shift_postings ADD COLUMN revision integer NOT NULL DEFAULT 1;
        ALTER TABLE shift_postings DROP CONSTRAINT shift_postings_shift_id_unique;
        ALTER TABLE shift_postings ADD CONSTRAINT shift_postings_shift_revision_unique UNIQUE(shift_id,revision);

        CREATE TABLE unlock_requests (
            id bigserial PRIMARY KEY, shift_id bigint NOT NULL REFERENCES shifts(id) ON DELETE RESTRICT,
            shift_version integer NOT NULL, shift_revision integer NOT NULL, category varchar(40) NOT NULL,
            private_note text, status varchar(16) NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','approved','rejected','completed')),
            version integer NOT NULL DEFAULT 1, requested_by bigint NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
            decided_by bigint REFERENCES users(id) ON DELETE RESTRICT, decision_code varchar(40), decided_at timestamptz,
            created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now());
        CREATE UNIQUE INDEX unlock_one_pending ON unlock_requests(shift_id) WHERE status='pending';
        ALTER TABLE shifts ADD CONSTRAINT shifts_unlock_request_fk FOREIGN KEY(unlock_request_id) REFERENCES unlock_requests(id) ON DELETE RESTRICT;
        ALTER TABLE shifts ADD CONSTRAINT shifts_balance_source_fk FOREIGN KEY(balance_source_request_id) REFERENCES unlock_requests(id) ON DELETE RESTRICT;
        CREATE TABLE shift_revisions (
            id bigserial PRIMARY KEY, shift_id bigint NOT NULL REFERENCES shifts(id) ON DELETE RESTRICT,
            revision integer NOT NULL CHECK(revision>0), snapshot jsonb NOT NULL,
            source_shift_id bigint REFERENCES shifts(id) ON DELETE RESTRICT,
            created_by bigint NOT NULL REFERENCES users(id) ON DELETE RESTRICT, reason text NOT NULL,
            created_at timestamptz NOT NULL DEFAULT now(), UNIQUE(shift_id,revision));
        INSERT INTO shift_revisions(shift_id,revision,snapshot,created_by,reason,created_at)
            SELECT s.id,1,jsonb_build_object('shift',to_jsonb(s),
                'lines',COALESCE((SELECT jsonb_agg(to_jsonb(l) ORDER BY l.id) FROM shift_lines l WHERE l.shift_id=s.id),'[]'::jsonb),
                'staff',COALESCE((SELECT jsonb_agg(to_jsonb(r) ORDER BY r.id) FROM shift_staff r WHERE r.shift_id=s.id),'[]'::jsonb),
                'movements',COALESCE((SELECT jsonb_agg(to_jsonb(m) ORDER BY m.id) FROM shift_movements m WHERE m.shift_id=s.id),'[]'::jsonb)),
                s.closed_by,'Preserved Phase 3 closed shift',s.closed_at FROM shifts s WHERE s.status='closed';
        CREATE TABLE shift_reviews (
            id bigserial PRIMARY KEY, shift_id bigint NOT NULL REFERENCES shifts(id) ON DELETE RESTRICT,
            revision integer NOT NULL, reviewed_by bigint NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
            reason text NOT NULL, created_at timestamptz NOT NULL DEFAULT now(), UNIQUE(shift_id,revision));
        CREATE TABLE requisitions (
            id bigserial PRIMARY KEY, department_id bigint NOT NULL REFERENCES departments(id) ON DELETE RESTRICT,
            department_name varchar(120) NOT NULL, item varchar(250) NOT NULL, requester_name varchar(160) NOT NULL,
            amount numeric(18,2) NOT NULL CHECK(amount>0), status varchar(16) NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','approved','rejected')),
            version integer NOT NULL DEFAULT 1, submitted_by bigint NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
            reason text NOT NULL, decided_by bigint REFERENCES users(id) ON DELETE RESTRICT, decision_reason text, decided_at timestamptz,
            created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now());
        CREATE INDEX requisitions_status_date ON requisitions(status,decided_at);
        CREATE TABLE supplier_invoices (
            id bigserial PRIMARY KEY, requisition_id bigint REFERENCES requisitions(id) ON DELETE RESTRICT,
            supplier_name varchar(160) NOT NULL, invoice_number varchar(100) NOT NULL, invoice_date date NOT NULL,
            total numeric(18,2) NOT NULL CHECK(total>0), version integer NOT NULL DEFAULT 1,
            created_by bigint NOT NULL REFERENCES users(id) ON DELETE RESTRICT, reason text NOT NULL,
            created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now());
        CREATE UNIQUE INDEX invoices_supplier_number_unique ON supplier_invoices(lower(supplier_name),lower(invoice_number));
        CREATE TABLE requisition_payments (
            id bigserial PRIMARY KEY, requisition_id bigint NOT NULL REFERENCES requisitions(id) ON DELETE RESTRICT,
            shift_id bigint NOT NULL REFERENCES shifts(id) ON DELETE RESTRICT,
            invoice_id bigint REFERENCES supplier_invoices(id) ON DELETE RESTRICT,
            idempotency_key uuid NOT NULL UNIQUE, request_hash varchar(64) NOT NULL,
            amount numeric(18,2) NOT NULL CHECK(amount>0),
            channel varchar(20) NOT NULL CHECK(channel IN ('cash','mtn_momo','airtel_money','airtel_merchant')),
            paid_by bigint NOT NULL REFERENCES users(id) ON DELETE RESTRICT, reason text NOT NULL,
            created_at timestamptz NOT NULL DEFAULT now());
        CREATE INDEX payments_requisition ON requisition_payments(requisition_id);
        CREATE TABLE payment_voids (
            id bigserial PRIMARY KEY, payment_id bigint NOT NULL UNIQUE REFERENCES requisition_payments(id) ON DELETE RESTRICT,
            voided_by bigint NOT NULL REFERENCES users(id) ON DELETE RESTRICT, reason text NOT NULL, created_at timestamptz NOT NULL DEFAULT now());
        ALTER TABLE shift_movements ADD COLUMN payment_id bigint UNIQUE REFERENCES requisition_payments(id) ON DELETE RESTRICT;
        CREATE TABLE invoice_attachments (
            id bigserial PRIMARY KEY, invoice_id bigint NOT NULL REFERENCES supplier_invoices(id) ON DELETE RESTRICT,
            path varchar(255) NOT NULL UNIQUE, mime varchar(80) NOT NULL, byte_size integer NOT NULL,
            sha256 varchar(64) NOT NULL, uploaded_by bigint NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
            created_at timestamptz NOT NULL DEFAULT now());
        CREATE TABLE workflow_notices (
            id bigserial PRIMARY KEY, user_id bigint NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
            kind varchar(40) NOT NULL, record_id bigint NOT NULL, created_at timestamptz NOT NULL DEFAULT now());
        CREATE INDEX workflow_notices_user ON workflow_notices(user_id,id);

        CREATE OR REPLACE FUNCTION pfms_protect_closed_shift() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            IF OLD.status='closed' THEN
                IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Closed shift is immutable'; END IF;
                IF NEW.status='reopened' AND
                    (to_jsonb(NEW)-ARRAY['status','version','unlock_request_id','updated_at'])=(to_jsonb(OLD)-ARRAY['status','version','unlock_request_id','updated_at'])
                    AND EXISTS(SELECT 1 FROM unlock_requests r WHERE r.id=NEW.unlock_request_id AND r.shift_id=OLD.id AND r.shift_revision=OLD.revision AND r.status='approved')
                    THEN RETURN NEW;
                END IF;
                IF NEW.status='closed' AND NEW.revision=OLD.revision+1 AND
                    (to_jsonb(NEW)-ARRAY['opening_cash','opening_debt','closed_totals','revision','version','review_required','balance_source_request_id','updated_at'])=
                    (to_jsonb(OLD)-ARRAY['opening_cash','opening_debt','closed_totals','revision','version','review_required','balance_source_request_id','updated_at'])
                    AND EXISTS(SELECT 1 FROM unlock_requests r JOIN shifts origin ON origin.id=r.shift_id
                        WHERE r.id=NEW.balance_source_request_id AND r.status='approved' AND origin.order_key<OLD.order_key)
                    THEN RETURN NEW;
                END IF;
                IF OLD.review_required AND NOT NEW.review_required AND
                    (to_jsonb(NEW)-ARRAY['review_required','version','updated_at'])=(to_jsonb(OLD)-ARRAY['review_required','version','updated_at'])
                    AND EXISTS(SELECT 1 FROM shift_reviews r WHERE r.shift_id=OLD.id AND r.revision=OLD.revision)
                    THEN RETURN NEW;
                END IF;
                RAISE EXCEPTION 'Closed shift is immutable without an approved correction';
            END IF;
            IF TG_OP='DELETE' THEN RETURN OLD; END IF;
            RETURN NEW;
        END $$;
        CREATE TRIGGER shifts_closed_immutable BEFORE UPDATE OR DELETE ON shifts FOR EACH ROW EXECUTE FUNCTION pfms_protect_closed_shift();

        CREATE OR REPLACE FUNCTION pfms_protect_payment_movement() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            IF TG_OP<>'INSERT' AND OLD.payment_id IS NOT NULL THEN
                IF TG_OP='DELETE' AND EXISTS(SELECT 1 FROM payment_voids v WHERE v.payment_id=OLD.payment_id) THEN RETURN OLD; END IF;
                RAISE EXCEPTION 'Linked payment expenses require an audited void';
            END IF;
            IF TG_OP<>'DELETE' AND NEW.payment_id IS NOT NULL THEN
                IF NOT EXISTS(SELECT 1 FROM requisition_payments p WHERE p.id=NEW.payment_id AND p.shift_id=NEW.shift_id
                    AND p.amount=NEW.amount AND p.channel=NEW.channel AND NEW.kind='expense') THEN
                    RAISE EXCEPTION 'Payment expense does not match payment';
                END IF;
            END IF;
            IF TG_OP='DELETE' THEN RETURN OLD; END IF;
            RETURN NEW;
        END $$;
        CREATE TRIGGER payment_movement_protected BEFORE INSERT OR UPDATE OR DELETE ON shift_movements FOR EACH ROW EXECUTE FUNCTION pfms_protect_payment_movement();

        DO $$
        DECLARE t text; r text;
        BEGIN
            FOREACH t IN ARRAY ARRAY['unlock_requests','shift_revisions','shift_reviews','requisitions','supplier_invoices','requisition_payments','payment_voids','invoice_attachments','workflow_notices']
            LOOP
                EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY',t);
                FOREACH r IN ARRAY ARRAY['anon','authenticated'] LOOP
                    IF EXISTS(SELECT 1 FROM pg_roles WHERE rolname=r) THEN EXECUTE format('REVOKE ALL ON TABLE %I FROM %I',t,r); END IF;
                END LOOP;
            END LOOP;
            FOREACH t IN ARRAY ARRAY['shift_revisions','shift_reviews','requisition_payments','payment_voids','invoice_attachments']
            LOOP
                EXECUTE format('CREATE TRIGGER %I BEFORE UPDATE OR DELETE OR TRUNCATE ON %I FOR EACH STATEMENT EXECUTE FUNCTION pfms_reject_financial_mutation()',t||'_immutable',t);
            END LOOP;
        END $$;
        SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Phase 4 preserves financial versions and payments. Restore a verified backup instead of deleting workflow history.');
    }
};
