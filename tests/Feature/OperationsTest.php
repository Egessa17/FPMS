<?php

namespace Tests\Feature;

use App\Jobs\SendAccessMail;
use App\Mail\AccessMessage;
use App\Services\AuditLogger;
use App\Services\OperationsMonitor;
use App\Services\OperationsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\AccessFixtures;
use Tests\TestCase;

class OperationsTest extends TestCase
{
    use AccessFixtures,RefreshDatabase;

    private function range(string $type = 'security'): string
    {
        $date = now('Africa/Kampala')->toDateString();

        return '?type='.$type.'&from='.$date.'&to='.$date;
    }

    public function test_technical_endpoints_require_the_system_administrator_role(): void
    {
        $this->api('GET', '/operations/health')->assertUnauthorized();
        $admin = $this->token($this->account());
        $director = $this->token($this->account('director'));
        $this->api('GET', '/operations/health', [], $admin)->assertForbidden();
        $this->api('GET', '/operations/logs'.$this->range(), [], $director)->assertForbidden();
        $token = $this->token($this->account('system_administrator'));
        foreach (['health', 'incidents', 'ip-blocks', 'scans', 'backups'] as $path) {
            $this->api('GET', '/operations/'.$path, [], $token)->assertOk();
        }
        $this->api('GET', '/operations/logs'.$this->range(), [], $token)->assertOk();
        $this->api('GET', '/operations/incidents?per_page=101', [], $token)->assertUnprocessable();
        $this->api('GET', '/operations/logs?type=security&from=2000-01-01&to=2000-01-02', [], $token)->assertUnprocessable();
    }

    public function test_failed_authentication_is_masked_and_alerted_without_storing_inputs(): void
    {
        Queue::fake();
        $operator = $this->account('system_administrator');
        $ops = app(OperationsService::class);
        for ($i = 0; $i < 5; $i++) {
            $this->api('POST', '/auth/login', ['username' => 'Private patient 987654.32', 'password' => 'Private-password-42'])->assertUnauthorized();
        }
        $this->assertDatabaseHas('security_incidents', ['code' => 'authentication_burst', 'status' => 'open']);
        Queue::assertPushed(SendAccessMail::class, fn ($job) => $job->recipient === $operator->email && $job->title === 'PFMS security / operations alert');
        $stored = json_encode(DB::table('operational_events')->get());
        $this->assertStringNotContainsString('987654.32', $stored);
        $this->assertStringNotContainsString('Private-password', $stored);
        $this->assertStringNotContainsString('127.0.0.1', $stored);
        $this->assertSame('127.0.x.x', $ops->maskIp('127.0.0.1'));
        $this->assertSame($ops->ipToken('2001:db8::1'), $ops->ipToken('2001:0db8:0000:0000:0000:0000:0000:0001'));
        $token = $this->token($operator);
        $response = $this->api('GET', '/operations/logs'.$this->range(), [], $token)->assertOk()->assertDontSee('Private patient')->assertDontSee('Private-password')->assertDontSee('ip_token');
        $this->assertNotEmpty($response->json('data'));
    }

    public function test_incident_alerts_are_deduplicated_and_resolution_uses_optimistic_versioning(): void
    {
        Queue::fake();
        $operator = $this->account('system_administrator');
        $token = $this->token($operator);
        $ops = app(OperationsService::class);
        $ops->incident('server_error', 'critical');
        $ops->incident('server_error', 'critical');
        Queue::assertPushed(SendAccessMail::class, 1);
        $row = DB::table('security_incidents')->first();
        $this->assertSame(2, $row->occurrences);
        $data = ['version' => $row->version, 'resolution_code' => 'service_recovered', 'reason' => 'Checked service health'];
        $this->api('POST', "/operations/incidents/$row->id/close", $data, $token)->assertOk()->assertJsonPath('data.status', 'closed')->assertDontSee('Checked service health');
        $this->api('POST', "/operations/incidents/$row->id/close", $data, $token)->assertConflict();
        $this->assertDatabaseHas('audit_logs', ['action' => 'incident.closed']);
        $ops->incident('server_error', 'critical');
        $this->assertDatabaseHas('security_incidents', ['id' => $row->id, 'status' => 'open']);
    }

    public function test_manual_ip_blocks_expire_and_cannot_lock_out_the_current_address(): void
    {
        Queue::fake();
        $token = $this->token($this->account('system_administrator'));
        $data = ['ip' => '127.0.0.1', 'hours' => 1, 'reason' => 'Synthetic block'];
        $this->api('POST', '/operations/ip-blocks', $data, $token)->assertUnprocessable()->assertJsonPath('error.code', 'SELF_IP_BLOCK');
        $data['ip'] = '203.0.113.9';
        $id = $this->api('POST', '/operations/ip-blocks', $data, $token)->assertCreated()->assertJsonPath('data.ip_masked', '203.0.x.x')->assertDontSee('203.0.113.9')->json('data.id');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $this->api('GET', '/health')->assertForbidden()->assertJsonPath('error.code', 'ADDRESS_BLOCKED');
        $this->travel(2)->hours();
        $this->api('GET', '/health')->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        $this->api('POST', "/operations/ip-blocks/$id/revoke", ['reason' => 'Reviewed'], $token)->assertNoContent();
        $this->assertNotNull(DB::table('blocked_addresses')->find($id)->revoked_at);
    }

    public function test_user_log_projection_and_pdf_never_read_financial_payloads(): void
    {
        $operator = $this->account('system_administrator');
        $token = $this->token($operator);
        app(AuditLogger::class)->record($operator->id, 'login.failed', 'user', (string) $operator->id, null, ['amount' => '987654.32', 'patient' => 'Private Person'], 'Private note');
        app(AuditLogger::class)->record($operator->id, 'shift.closed', 'shift', '1', null, ['amount' => '987654.32']);
        $response = $this->api('GET', '/operations/logs'.$this->range('user'), [], $token)->assertOk()->assertDontSee('987654.32')->assertDontSee('Private')->assertDontSee('shift.closed')->assertDontSee('actor_id');
        $this->assertNotNull($response->json('data.0.account_ref'));
        $pdf = $this->api('GET', '/operations/logs/pdf'.$this->range('user'), [], $token)->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertDatabaseHas('audit_logs', ['action' => 'operations.logs_exported']);
    }

    public function test_security_headers_apply_to_success_and_error_responses(): void
    {
        Route::get('/api/v1/synthetic-validation-error', fn () => abort(422));
        $this->api('GET', '/synthetic-validation-error')->assertUnprocessable()->assertJsonPath('error.code', 'VALIDATION_FAILED');
        $this->api('GET', '/health')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->api('GET', '/unknown-route')->assertNotFound()->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; base-uri 'none'");
        $this->api('POST', '/auth/login', [])->assertUnprocessable()->assertHeader('X-Frame-Options', 'DENY');
    }

    public function test_retention_prunes_operational_history_but_keeps_financial_audit(): void
    {
        $this->freezeTime();
        $operator = $this->account('system_administrator');
        app(AuditLogger::class)->record($operator->id, 'login.failed', 'user');
        DB::table('operational_events')->insert(['category' => 'security', 'code' => 'authentication_failed', 'route' => 'access.login', 'method' => 'POST', 'http_status' => 401, 'duration_ms' => 1, 'created_at' => now()->subDays(91)]);
        DB::table('operational_events')->insert(['category' => 'activity', 'code' => 'request_completed', 'route' => 'health', 'method' => 'GET', 'http_status' => 200, 'duration_ms' => 1, 'created_at' => now()]);
        $auditCount = DB::table('audit_logs')->count();
        app(OperationsMonitor::class)->prune();
        $this->assertDatabaseCount('operational_events', 1);
        $this->assertDatabaseCount('audit_logs', $auditCount);
    }

    public function test_frontend_error_intake_rejects_free_text_and_records_only_allowed_codes(): void
    {
        $token = $this->token($this->account());
        $this->api('POST', '/operations/client-events', ['code' => 'render_failed', 'component' => 'reports', 'message' => 'Amount 987654.32'], $token)->assertUnprocessable();
        $this->api('POST', '/operations/client-events', ['code' => 'render_failed', 'component' => 'reports'], $token)->assertNoContent();
        $this->assertDatabaseHas('operational_events', ['code' => 'client_render_failed', 'route' => 'frontend.reports']);
        $this->assertStringNotContainsString('987654.32', json_encode(DB::table('operational_events')->get()));
    }

    public function test_health_samples_expose_operational_counts_only(): void
    {
        Storage::fake('local');
        Queue::fake();
        $token = $this->token($this->account('system_administrator'));
        $result = $this->api('POST', '/operations/diagnostics', [], $token)->assertOk()->assertJsonPath('data.database_ok', true);
        $this->assertArrayNotHasKey('revenue', $result->json('data'));
        $this->assertDatabaseHas('security_incidents', ['code' => 'backup_overdue']);
        Storage::disk('local')->assertExists('operations/health.json');
        $this->assertContains('offsite_backup_not_configured', array_column(app(OperationsMonitor::class)->configurationFindings(), 'code'));
    }

    public function test_database_outage_email_does_not_depend_on_the_database_queue(): void
    {
        Storage::fake('local');
        Queue::fake();
        Mail::fake();
        $operator = $this->account('system_administrator');
        $this->account('administrator');
        $monitor = app(OperationsMonitor::class);
        $monitor->sample();
        $this->assertStringNotContainsString($operator->email, Storage::disk('local')->get('operations/recipients.enc'));
        DB::partialMock()->shouldReceive('select')->with('SELECT 1')->andThrow(new \RuntimeException('Synthetic database outage'));
        $this->assertFalse($monitor->sample()['database_ok']);
        $monitor->sample();
        Mail::assertSent(AccessMessage::class, fn ($mail) => $mail->hasTo($operator->email) && $mail->messageTitle === 'PFMS database outage');
        Mail::assertSentCount(1);
        Storage::disk('local')->assertExists('operations/database-outage.json');
    }
}
