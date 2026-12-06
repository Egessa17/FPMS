<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\AccessFixtures;
use Tests\TestCase;

class HostingTest extends TestCase
{
    use AccessFixtures, RefreshDatabase;

    public function test_public_health_and_revision_do_not_expose_configuration(): void
    {
        config(['hosting.revision' => str_repeat('a', 40)]);
        $this->get('/up')->assertOk();
        $this->getJson('/deployment-status')->assertExactJson(['revision' => str_repeat('a', 40)]);
        config(['hosting.revision' => 'not-a-commit']);
        $this->getJson('/deployment-status')->assertExactJson(['revision' => null]);
    }

    public function test_hosted_demo_rejects_file_operations_but_preserves_catalogue_access(): void
    {
        config(['hosting.artifacts_enabled' => false]);
        $token = $this->token($this->account());
        $this->withToken($token)->postJson('/api/v1/invoices/999/attachments')->assertStatus(503)->assertJsonPath('error.code', 'DEMO_FILES_DISABLED');
        $this->withToken($token)->postJson('/api/v1/reports/999/exports')->assertStatus(503)->assertJsonPath('error.code', 'DEMO_FILES_DISABLED');
        foreach (['/api/v1/invoices/999/attachments/999', '/api/v1/reports/999/exports/999', '/api/v1/payroll/999/payslips/999', '/api/v1/operations/logs/pdf'] as $path) {
            $this->withToken($token)->getJson($path)->assertStatus(503)->assertJsonPath('error.code', 'DEMO_FILES_DISABLED');
        }
        $this->withToken($token)->getJson('/api/v1/services')->assertOk();
        $this->withoutVite()->get('/')->assertSee('name="pfms-artifacts-enabled" content="false"', false);
    }

    public function test_local_file_operations_are_not_blocked_by_demo_guard(): void
    {
        config(['hosting.artifacts_enabled' => true]);
        $token = $this->token($this->account());
        $this->withToken($token)->postJson('/api/v1/reports/999/exports', ['format' => 'pdf', 'reason' => 'Synthetic export'])->assertNotFound();
    }
}
