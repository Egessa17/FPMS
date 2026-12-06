<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class FoundationCheck extends Command
{
    protected $signature = 'pfms:foundation-check';

    protected $description = 'Read-only checks for Phase 0 database, permissions and table protection';

    public function handle(): int
    {
        $roles = DB::table('roles')->orderBy('name')->pluck('name')->all();
        $this->line('Roles: '.implode(', ', $roles));
        $unprotected = DB::select("SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND NOT rowsecurity");
        $policies = DB::select("SELECT policyname FROM pg_policies WHERE schemaname = 'public'");
        $trigger = DB::selectOne("SELECT 1 FROM pg_trigger WHERE tgname = 'audit_logs_immutable' AND tgenabled = 'O'");
        $this->line('Tables without RLS: '.count($unprotected));
        $this->line('Public-schema policies: '.count($policies));
        $this->line('Audit mutation protection: '.($trigger ? 'enabled' : 'missing'));
        $expected = ['administrator', 'director', 'system_administrator'];
        $ok = $roles === $expected && count($unprotected) === 0 && count($policies) === 0 && $trigger;
        $this->line($ok ? 'Phase 0 database checks passed.' : 'Phase 0 database checks failed.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
