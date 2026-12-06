<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Service;
use App\Services\SetupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\AccessFixtures;
use Tests\TestCase;

class PharmacyImportTest extends TestCase
{
    use AccessFixtures, RefreshDatabase;

    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $path) {
            File::delete($path);
        }
        parent::tearDown();
    }

    private function preview(array $overrides = []): string
    {
        $path = tempnam(sys_get_temp_dir(), 'pfms-synthetic-');
        $this->files[] = $path;
        file_put_contents($path, json_encode(['schema_version' => 1, 'products' => [
            array_replace(['code' => 'PHARM_SYNTHETIC_01', 'name' => 'Synthetic Tablet', 'unit' => 'Tablet', 'category' => 'Synthetic',
                'source_product_code' => 'SYNTHETIC-01', 'price' => '500.00'], $overrides),
        ]]));

        return $path;
    }

    public function test_default_preview_validates_without_writes_and_apply_is_hash_pinned_and_audited(): void
    {
        $admin = $this->account();
        Department::factory()->create(['code' => 'PHARMACY', 'day_shift' => false, 'night_shift' => false]);
        $file = $this->preview();
        $this->artisan('pfms:import-pharmacy', ['file' => $file])->assertSuccessful();
        $this->assertDatabaseCount('services', 0);
        $this->artisan('pfms:import-pharmacy', ['file' => $file, '--apply' => true, '--actor' => $admin->id, '--sha256' => 'incorrect'])->assertFailed();
        $args = ['file' => $file, '--apply' => true, '--actor' => $admin->id, '--sha256' => hash_file('sha256', $file)];
        $this->artisan('pfms:import-pharmacy', $args)->assertSuccessful();
        $this->artisan('pfms:import-pharmacy', $args)->assertSuccessful();
        $this->assertDatabaseCount('services', 1);
        $this->assertDatabaseCount('service_prices', 1);
        $this->assertDatabaseHas('services', ['source_product_code' => 'SYNTHETIC-01', 'unit' => 'Tablet']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'pharmacy.catalogue_imported', 'actor_id' => $admin->id]);
    }

    public function test_bad_prices_unknown_fields_and_non_administrator_imports_are_rejected(): void
    {
        $system = $this->account('system_administrator');
        foreach ([['price' => '0.00'], ['price' => 500], ['stock' => 20], ['name' => '---']] as $override) {
            $this->artisan('pfms:import-pharmacy', ['file' => $this->preview($override)])->assertFailed();
        }
        $file = $this->preview();
        $this->artisan('pfms:import-pharmacy', ['file' => $file, '--apply' => true, '--actor' => $system->id, '--sha256' => hash_file('sha256', $file)])->assertFailed();
        $this->assertDatabaseCount('services', 0);
    }

    public function test_conflicting_import_rolls_back_all_products_and_prices(): void
    {
        $admin = $this->account();
        $department = Department::factory()->create(['code' => 'PHARMACY', 'day_shift' => false, 'night_shift' => false]);
        Service::factory()->create(['department_id' => $department->id, 'code' => 'CONFLICT', 'name' => 'Reserved']);
        $file = $this->preview();
        $plan = json_decode(file_get_contents($file), true);
        $plan['products'][] = ['code' => 'CONFLICT', 'name' => 'New synthetic', 'unit' => 'Bottle', 'category' => 'Synthetic', 'source_product_code' => 'SYNTHETIC-02', 'price' => '1'];
        file_put_contents($file, json_encode($plan));
        $before = DB::table('audit_logs')->count();
        $this->artisan('pfms:import-pharmacy', ['file' => $file, '--apply' => true, '--actor' => $admin->id, '--sha256' => hash_file('sha256', $file)])->assertFailed();
        $this->assertDatabaseCount('services', 1);
        $this->assertDatabaseCount('service_prices', 1);
        $this->assertDatabaseCount('audit_logs', $before);
    }

    public function test_inactive_imports_can_be_corrected_without_activation_and_prices_keep_history(): void
    {
        $admin = $this->account();
        $token = $this->token($admin);
        Department::factory()->create(['code' => 'PHARMACY', 'day_shift' => false, 'night_shift' => false]);
        $file = $this->preview(['name' => '---', 'price' => '0.00', 'is_active' => false, 'review_reason' => 'Correct name and price']);
        $this->artisan('pfms:import-pharmacy', ['file' => $file, '--apply' => true, '--actor' => $admin->id,
            '--sha256' => hash_file('sha256', $file)])->assertSuccessful();
        $service = Service::where('source_product_code', 'SYNTHETIC-01')->firstOrFail();
        $this->assertFalse($service->is_active);
        $this->api('POST', '/services/'.$service->id.'/reactivate', ['version' => 1, 'reason' => 'Premature'], $token)
            ->assertUnprocessable()->assertJsonPath('error.code', 'PRODUCT_REVIEW_REQUIRED');
        $this->api('PATCH', '/services/'.$service->id, ['version' => 1, 'name' => 'Corrected Synthetic Tablet', 'unit' => 'Pack', 'reason' => 'Correct source'], $token)
            ->assertOk()->assertJsonPath('data.is_active', false);
        $this->api('POST', '/services/'.$service->id.'/prices', ['version' => 2, 'amount' => '1500.00', 'reason' => 'Verified selling price'], $token)
            ->assertOk()->assertJsonPath('data.is_active', false)->assertJsonPath('data.current_price', '1500.00');
        $this->api('POST', '/services/'.$service->id.'/reactivate', ['version' => 3, 'reason' => 'Correction complete'], $token)
            ->assertOk()->assertJsonPath('data.is_active', true);
        $this->assertDatabaseHas('service_prices', ['service_id' => $service->id, 'amount' => '0.00', 'service_version' => 1]);
        $this->assertDatabaseHas('service_prices', ['service_id' => $service->id, 'amount' => '1500.00', 'service_version' => 3]);
        $audit = DB::table('audit_logs')->where('action', 'service.created')->first();
        $payload = json_decode(Crypt::decryptString($audit->after), true);
        $this->assertSame('0.00', $payload['price']);
        $this->assertFalse($payload['is_active']);
    }

    public function test_bulk_import_rolls_back_if_audit_insert_fails(): void
    {
        $admin = $this->account();
        Department::factory()->create(['code' => 'PHARMACY', 'day_shift' => false, 'night_shift' => false]);
        $file = $this->preview();
        DB::statement("ALTER TABLE audit_logs ADD CONSTRAINT synthetic_import_failure CHECK (action <> 'service.created')");
        $this->artisan('pfms:import-pharmacy', ['file' => $file, '--apply' => true, '--actor' => $admin->id,
            '--sha256' => hash_file('sha256', $file)])->assertFailed();
        $this->assertDatabaseCount('services', 0);
        $this->assertDatabaseCount('service_prices', 0);
    }

    public function test_a_large_import_audits_every_product_and_preserves_existing_edits_on_reimport(): void
    {
        $admin = $this->account();
        Department::factory()->create(['code' => 'PHARMACY', 'day_shift' => false, 'night_shift' => false]);
        $file = $this->preview();
        $plan = json_decode(file_get_contents($file), true);
        $template = $plan['products'][0];
        $plan['products'] = [];
        for ($i = 0; $i < 205; $i++) {
            $plan['products'][] = array_replace($template, ['code' => 'SYNTHETIC_'.$i, 'source_product_code' => 'SYNTHETIC-'.$i, 'name' => 'Synthetic Product '.$i]);
        }
        file_put_contents($file, json_encode($plan));
        $args = ['file' => $file, '--apply' => true, '--actor' => $admin->id, '--sha256' => hash_file('sha256', $file)];
        $this->artisan('pfms:import-pharmacy', $args)->assertSuccessful();
        $this->assertDatabaseCount('services', 205);
        $this->assertDatabaseCount('service_prices', 205);
        $this->assertSame(205, DB::table('audit_logs')->where('action', 'service.created')->count());
        $service = Service::firstOrFail();
        app(SetupService::class)->changePrice($admin->id, $service->id, ['version' => 1, 'amount' => '600.00', 'reason' => 'Later price revision']);
        $this->artisan('pfms:import-pharmacy', $args)->assertFailed();
        $this->assertSame('600.00', $service->fresh()->latestPrice->amount);
        $this->assertDatabaseCount('service_prices', 206);
    }

    public function test_interrupted_later_batch_resumes_without_duplicate_prices_or_audits(): void
    {
        $admin = $this->account();
        Department::factory()->create(['code' => 'PHARMACY', 'day_shift' => false, 'night_shift' => false]);
        $file = $this->preview();
        $plan = json_decode(file_get_contents($file), true);
        $template = $plan['products'][0];
        $plan['products'] = [];
        for ($i = 0; $i < 105; $i++) {
            $plan['products'][] = array_replace($template, ['code' => 'RESUME_'.$i, 'source_product_code' => 'RESUME-'.$i, 'name' => 'Synthetic Resume '.$i]);
        }
        file_put_contents($file, json_encode($plan));
        DB::statement("ALTER TABLE services ADD CONSTRAINT synthetic_later_batch_failure CHECK (code <> 'RESUME_104')");
        $args = ['file' => $file, '--apply' => true, '--actor' => $admin->id, '--sha256' => hash_file('sha256', $file)];
        $this->artisan('pfms:import-pharmacy', $args)->assertFailed();
        $this->assertDatabaseCount('services', 100);
        $this->assertDatabaseCount('service_prices', 100);
        $this->assertSame(100, DB::table('audit_logs')->where('action', 'service.created')->count());
        DB::statement('ALTER TABLE services DROP CONSTRAINT synthetic_later_batch_failure');
        $this->artisan('pfms:import-pharmacy', $args)->assertSuccessful();
        $this->assertDatabaseCount('services', 105);
        $this->assertDatabaseCount('service_prices', 105);
        $this->assertSame(105, DB::table('audit_logs')->where('action', 'service.created')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'pharmacy.catalogue_imported')->count());
    }
}
