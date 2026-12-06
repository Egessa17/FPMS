<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\AccessFixtures;
use Tests\TestCase;

class FrontendTest extends TestCase
{
    use AccessFixtures, RefreshDatabase;

    public function test_public_frontend_contains_no_account_or_financial_data(): void
    {
        $this->withoutVite();
        $this->account('administrator', ['name' => 'Private Synthetic Account']);
        $this->get('/')->assertOk()->assertViewIs('app')->assertSee('id="root"', false)
            ->assertDontSee('Private Synthetic Account')->assertDontSee('Synthetic password');
        $this->getJson('/api/v1/does-not-exist')->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
    }

    public function test_catalogue_search_is_case_insensitive_and_preserves_access_and_status_filters(): void
    {
        $department = Department::factory()->create();
        $match = Service::factory()->create(['department_id' => $department->id, 'name' => 'Synthetic Amoxicillin', 'is_active' => true]);
        Service::factory()->create(['department_id' => $department->id, 'name' => 'Synthetic Amoxicillin Archived', 'is_active' => false, 'deactivated_at' => now(), 'deactivation_reason' => 'Synthetic archived item']);
        Service::factory()->create(['department_id' => $department->id, 'name' => 'Synthetic Gauze', 'is_active' => true]);
        $token = $this->token($this->account());
        $this->api('GET', '/services?q=AMOX', [], $token)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $match->id);
        $this->api('GET', '/services?q=amox&status=all', [], $token)->assertOk()->assertJsonCount(2, 'data');
        $this->api('GET', '/services?q='.urlencode("' OR 1=1 --"), [], $token)->assertOk()->assertJsonCount(0, 'data');
        $this->api('GET', '/services?q='.str_repeat('a', 161), [], $token)->assertUnprocessable();
        $this->api('GET', '/services?q=amox', [], $this->token($this->account('system_administrator')))->assertForbidden();
        $this->api('GET', '/services?q=amox')->assertUnauthorized();
    }

    public function test_loan_director_picker_exposes_only_active_director_names_to_financial_roles(): void
    {
        $admin = $this->account();
        $director = $this->account('director');
        $technical = $this->account('system_administrator');
        $this->account('director', ['status' => 'suspended']);
        $response = $this->api('GET', '/director-loans/directors', [], $this->token($admin))->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame(['id' => $director->id, 'name' => $director->name], $response->json('data.0'));
        $this->api('GET', '/director-loans/directors', [], $this->token($technical))->assertForbidden();
        $this->api('GET', '/director-loans/directors?per_page=101', [], $this->token($director))->assertUnprocessable();
        $this->api('GET', '/director-loans/directors')->assertUnauthorized();
    }
}
