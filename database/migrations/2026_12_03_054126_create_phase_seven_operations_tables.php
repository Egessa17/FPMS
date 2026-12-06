<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
        CREATE TABLE operational_events (
            id bigserial PRIMARY KEY, category varchar(20) NOT NULL, code varchar(60) NOT NULL,
            actor_id bigint REFERENCES users(id), ip_token varchar(64), ip_masked varchar(80),
            route varchar(160) NOT NULL, method varchar(10) NOT NULL,
            http_status smallint NOT NULL, duration_ms integer NOT NULL, created_at timestamptz NOT NULL DEFAULT now()
        );
        CREATE INDEX operational_events_time ON operational_events(created_at);
        CREATE INDEX operational_events_security ON operational_events(ip_token,code,created_at);
        CREATE TABLE security_incidents (
            id bigserial PRIMARY KEY, fingerprint varchar(64) NOT NULL UNIQUE, code varchar(60) NOT NULL,
            severity varchar(12) NOT NULL, status varchar(10) NOT NULL DEFAULT 'open' CHECK(status IN ('open','closed')),
            occurrences integer NOT NULL DEFAULT 1, version integer NOT NULL DEFAULT 1,
            first_seen_at timestamptz NOT NULL, last_seen_at timestamptz NOT NULL, notified_at timestamptz,
            closed_at timestamptz, closed_by bigint REFERENCES users(id), resolution_code varchar(50)
        );
        CREATE TABLE blocked_addresses (
            id bigserial PRIMARY KEY, ip_token varchar(64) NOT NULL, ip_masked varchar(80) NOT NULL,
            created_by bigint NOT NULL REFERENCES users(id), created_at timestamptz NOT NULL DEFAULT now(),
            expires_at timestamptz NOT NULL, revoked_at timestamptz, revoked_by bigint REFERENCES users(id)
        );
        CREATE INDEX blocked_addresses_lookup ON blocked_addresses(ip_token,expires_at);
        CREATE TABLE health_samples (
            id bigserial PRIMARY KEY, metrics jsonb NOT NULL, created_at timestamptz NOT NULL DEFAULT now()
        );
        CREATE TABLE security_scans (
            id bigserial PRIMARY KEY, status varchar(20) NOT NULL, findings jsonb NOT NULL,
            created_at timestamptz NOT NULL DEFAULT now()
        );
        CREATE TABLE backup_runs (
            id uuid PRIMARY KEY, status varchar(20) NOT NULL, path text, sha256 varchar(64), byte_size bigint,
            created_at timestamptz NOT NULL DEFAULT now(), completed_at timestamptz,
            verified_at timestamptz, verification_status varchar(20), expired_at timestamptz
        );
        DO $$
        DECLARE t text; r text;
        BEGIN
            FOREACH t IN ARRAY ARRAY['operational_events','security_incidents','blocked_addresses','health_samples','security_scans','backup_runs'] LOOP
                EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY',t);
                FOREACH r IN ARRAY ARRAY['anon','authenticated'] LOOP
                    IF EXISTS(SELECT 1 FROM pg_roles WHERE rolname=r) THEN
                        EXECUTE format('REVOKE ALL ON TABLE %I FROM %I',t,r);
                    END IF;
                END LOOP;
            END LOOP;
        END $$;
        SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Restore a verified backup instead of discarding operational history.');
    }
};
