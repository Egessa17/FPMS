<?php

namespace Tests\Feature;

use App\Models\FinancialReport;
use App\Services\BackupCipher;
use App\Services\BackupService;
use App\Services\ReportExporter;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\AccessFixtures;
use Tests\TestCase;

class BackupTest extends TestCase
{
    use AccessFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.connections.pgsql.host') !== 'test-db' || config('database.connections.pgsql.database') !== 'pfms_test'
            || config('operations.restore.host') !== 'restore-test-db') {
            throw new \LogicException('Recovery tests require isolated source and recovery databases.');
        }
        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
        RefreshDatabaseState::$migrated = false;
        Storage::fake('backups');
        Storage::fake('reports');
        Storage::fake('invoices');
        config(['operations.backup_key_path' => Storage::disk('backups')->path('test.key'), 'operations.alert_email' => false]);
        app(BackupCipher::class)->initialize();
    }

    protected function tearDown(): void
    {
        DB::disconnect('backup_restore');
        $this->artisan('migrate:fresh', ['--force' => true]);
        RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    public function test_backup_restores_database_and_encrypted_artifacts_without_changing_source(): void
    {
        $actor = $this->account();
        $report = FinancialReport::factory()->create(['generated_by' => $actor->id]);
        app(ReportExporter::class)->create($actor->id, $report->id, 'pdf', 'Synthetic recovery fixture');
        $id = app(BackupService::class)->create();
        $row = DB::table('backup_runs')->find($id);
        $bytes = Storage::disk('backups')->get($row->path);
        $this->assertStringStartsWith('PFMSBK01', $bytes);
        $this->assertStringNotContainsString($actor->email, $bytes);
        $this->assertStringNotContainsString(config('app.key'), $bytes);
        $before = DB::table('financial_reports')->where('id', $report->id)->value('payload');
        app(BackupService::class)->verify($id);
        $this->assertDatabaseHas('backup_runs', ['id' => $id, 'verification_status' => 'passed']);
        $this->assertSame($before, DB::table('financial_reports')->where('id', $report->id)->value('payload'));
        $this->assertSame($before, DB::connection('backup_restore')->table('financial_reports')->where('id', $report->id)->value('payload'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.restore_verified', 'subject_id' => $id]);
        $this->assertSame([], glob(Storage::disk('backups')->path('.work-*')));
    }

    public function test_recovery_rejects_a_non_isolated_target_before_any_restore(): void
    {
        $id = app(BackupService::class)->create();
        config(['operations.restore.host' => 'test-db']);
        try {
            app(BackupService::class)->verify($id);
            $this->fail('Unsafe recovery target accepted');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('restricted to the isolated', $exception->getPrevious()->getMessage());
        }
        $this->assertDatabaseHas('backup_runs', ['id' => $id, 'verification_status' => 'failed']);
        $this->assertDatabaseHas('security_incidents', ['code' => 'restore_failed']);
    }

    public function test_corrupted_backup_is_reported_before_restore(): void
    {
        $id = app(BackupService::class)->create();
        Storage::disk('backups')->put($id.'.pfms', 'corrupted');
        try {
            app(BackupService::class)->verify($id);
            $this->fail('Corrupted backup accepted');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('integrity check failed', $exception->getPrevious()->getMessage());
        }
        $this->assertDatabaseHas('backup_runs', ['id' => $id, 'verification_status' => 'failed']);
        $this->assertDatabaseHas('security_incidents', ['code' => 'restore_failed']);
    }

    public function test_authenticated_encryption_rejects_truncation_and_wrong_keys(): void
    {
        $disk = Storage::disk('backups');
        $plain = str_repeat('Sensitive synthetic data ', 60000);
        $disk->put('plain', $plain);
        $cipher = app(BackupCipher::class);
        $cipher->encrypt($disk->path('plain'), $disk->path('sealed'));
        $cipher->decrypt($disk->path('sealed'), $disk->path('opened'));
        $this->assertSame(hash('sha256', $plain), hash_file('sha256', $disk->path('opened')));
        $disk->put('truncated', substr($disk->get('sealed'), 0, -1));
        try {
            $cipher->decrypt($disk->path('truncated'), $disk->path('bad'));
            $this->fail('Truncated stream accepted');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('truncated', $exception->getMessage());
        }
        $disk->put('test.key', base64_encode(sodium_crypto_secretstream_xchacha20poly1305_keygen()));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('authentication failed');
        $cipher->decrypt($disk->path('sealed'), $disk->path('wrong-key'));
    }

    public function test_backup_retention_preserves_the_newest_successful_copy(): void
    {
        $this->freezeTime();
        $first = app(BackupService::class)->create();
        $this->travel(1)->days();
        $second = app(BackupService::class)->create();
        $this->travel(31)->days();
        $this->assertSame(1, app(BackupService::class)->prune());
        Storage::disk('backups')->assertMissing($first.'.pfms');
        Storage::disk('backups')->assertExists($second.'.pfms');
        $this->assertNotNull(DB::table('backup_runs')->find($first)->expired_at);
        $this->assertNull(DB::table('backup_runs')->find($second)->expired_at);
    }
}
