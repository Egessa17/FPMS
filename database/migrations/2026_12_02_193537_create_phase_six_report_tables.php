<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
        CREATE TABLE financial_reports (
            id bigserial PRIMARY KEY, family_id uuid NOT NULL, revision integer NOT NULL CHECK(revision>0),
            parent_id bigint REFERENCES financial_reports(id) ON DELETE RESTRICT, criteria jsonb NOT NULL,
            period_start date NOT NULL, period_end date NOT NULL, scope varchar(8) NOT NULL CHECK(scope IN ('day','night','daily')),
            source_fingerprint varchar(64) NOT NULL, payload text NOT NULL, generated_by bigint NOT NULL REFERENCES users(id),
            created_at timestamptz NOT NULL DEFAULT now(), UNIQUE(family_id,revision), CHECK(period_end>=period_start));
        CREATE INDEX reports_period ON financial_reports(period_start,period_end);
        CREATE TABLE report_exports (
            id bigserial PRIMARY KEY, financial_report_id bigint NOT NULL REFERENCES financial_reports(id) ON DELETE RESTRICT,
            format varchar(5) NOT NULL CHECK(format IN ('pdf','xlsx')), outdated boolean NOT NULL, path text NOT NULL UNIQUE,
            byte_size bigint NOT NULL CHECK(byte_size>0), sha256 varchar(64) NOT NULL, created_by bigint NOT NULL REFERENCES users(id),
            created_at timestamptz NOT NULL DEFAULT now(), UNIQUE(financial_report_id,format,outdated));
        DO $$
        DECLARE t text; r text;
        BEGIN
            FOREACH t IN ARRAY ARRAY['financial_reports','report_exports'] LOOP
                EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY',t);
                EXECUTE format('CREATE TRIGGER %I BEFORE UPDATE OR DELETE OR TRUNCATE ON %I FOR EACH STATEMENT EXECUTE FUNCTION pfms_reject_financial_mutation()',t||'_immutable',t);
                FOREACH r IN ARRAY ARRAY['anon','authenticated'] LOOP
                    IF EXISTS(SELECT 1 FROM pg_roles WHERE rolname=r) THEN EXECUTE format('REVOKE ALL ON TABLE %I FROM %I',t,r); END IF;
                END LOOP;
            END LOOP;
        END $$;
        SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Restore a verified backup instead of deleting archived financial reports.');
    }
};
