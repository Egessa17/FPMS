<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogger;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class FoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_reports_connectivity_and_hides_connection_failure(): void
    {
        $this->getJson('/api/v1/health')->assertOk()->assertExactJson(['data' => ['status' => 'ok', 'database' => 'connected']]);
        DB::shouldReceive('select')->once()->andThrow(new \RuntimeException('secret password and amount 50000'));
        $this->getJson('/api/v1/health')->assertStatus(503)->assertJsonPath('error.code', 'DATABASE_UNAVAILABLE')->assertDontSee('secret');
    }

    public function test_errors_are_json_even_without_accept_header(): void
    {
        $this->get('/api/v1/missing')->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
        $this->postJson('/api/v1/health')->assertStatus(405)->assertJsonPath('error.code', 'METHOD_NOT_ALLOWED');
        Route::get('/api/v1/test-failure', fn () => throw new \RuntimeException('private amount 50000'));
        $this->getJson('/api/v1/test-failure')->assertStatus(500)->assertDontSee('50000')->assertJsonPath('error.code', 'INTERNAL_ERROR');
    }

    public function test_roles_are_idempotent_and_enforce_separation(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        $this->assertDatabaseCount('roles', 3);
        $this->assertDatabaseCount('audit_logs', 3);
        foreach (['administrator', 'director', 'system_administrator'] as $name) {
            $user = User::factory()->create(['role_id' => Role::where('name', $name)->value('id')]);
            $this->assertSame($name === 'administrator', Gate::forUser($user)->allows('shifts.manage'));
            $this->assertSame($name === 'director', Gate::forUser($user)->allows('payroll.decide'));
            $this->assertSame($name === 'system_administrator', Gate::forUser($user)->allows('users.manage'));
            $this->assertSame($name !== 'system_administrator', Gate::forUser($user)->allows('reports.view'));
            $this->assertSame($name === 'administrator', Gate::forUser($user)->allows('openings.manage'));
            $this->assertSame($name === 'director', Gate::forUser($user)->allows('openings.decide'));
            $this->assertSame($name !== 'system_administrator', Gate::forUser($user)->allows('openings.view'));
            $this->assertSame($name === 'director', Gate::forUser($user)->allows('shifts.notices'));
        }
    }

    public function test_audit_payload_is_encrypted_and_rolls_back_with_business_change(): void
    {
        DB::transaction(fn () => app(AuditLogger::class)->record(null, 'test', 'synthetic', '1', null, ['amount' => '125.00'], 'Synthetic test'));
        $row = DB::table('audit_logs')->first();
        $this->assertStringNotContainsString('125.00', $row->after);
        $this->assertSame(['amount' => '125.00'], json_decode(Crypt::decryptString($row->after), true));
        try {
            DB::transaction(function () {
                Role::create(['name' => 'rolled_back']);
                app(AuditLogger::class)->record(null, 'test', 'synthetic');
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }
        $this->assertDatabaseMissing('roles', ['name' => 'rolled_back']);
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_database_rejects_audit_updates_deletes_and_truncation(): void
    {
        app(AuditLogger::class)->record(null, 'test', 'synthetic');
        foreach (['UPDATE audit_logs SET action = \'changed\'', 'DELETE FROM audit_logs', 'TRUNCATE audit_logs'] as $sql) {
            try {
                DB::transaction(fn () => DB::statement($sql));
                $this->fail('Audit mutation was allowed.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('append-only', $exception->getMessage());
            }
        }
    }

    public function test_every_application_table_has_rls_and_no_public_policies(): void
    {
        $this->assertSame([], DB::select("SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND NOT rowsecurity"));
        $this->assertSame([], DB::select("SELECT policyname FROM pg_policies WHERE schemaname = 'public'"));
    }
}
