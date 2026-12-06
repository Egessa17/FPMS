<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Service;
use App\Models\StaffMember;
use Database\Seeders\DepartmentSeeder;
use Database\Seeders\SetupDemoSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AccessFixtures;
use Tests\TestCase;

class SetupTest extends TestCase
{
    use AccessFixtures, RefreshDatabase;

    public function test_administrator_creates_department_service_price_and_non_login_staff(): void
    {
        $admin = $this->account();
        $token = $this->token($admin);
        $department = $this->api('POST', '/departments', ['code' => 'test_opd', 'name' => 'Synthetic OPD', 'day_shift' => true, 'night_shift' => true], $token)
            ->assertCreated()->assertJsonPath('data.code', 'TEST_OPD')->assertJsonPath('data.version', 1)->json('data.id');
        $service = $this->api('POST', '/services', ['department_id' => $department, 'code' => 'TEST_CONSULT', 'name' => 'Synthetic Consultation', 'price' => '25000'], $token)
            ->assertCreated()->assertJsonPath('data.current_price', '25000.00')->assertJsonPath('data.version', 1)->json('data.id');
        $staff = $this->api('POST', '/staff', ['department_id' => $department, 'name' => 'Synthetic Staff', 'role' => 'Clinician'], $token)
            ->assertCreated()->assertJsonPath('data.is_active', true)->assertJsonMissingPath('data.password')
            ->assertJsonMissingPath('data.salary')->json('data.id');
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('service_prices', ['service_id' => $service, 'amount' => '25000.00', 'service_version' => 1]);
        $this->assertDatabaseHas('staff_members', ['id' => $staff, 'department_id' => $department]);
        foreach (['department.created', 'service.created', 'staff.created'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['action' => $action, 'actor_id' => $admin->id]);
        }
    }

    public function test_seeded_departments_have_required_availability_and_seeding_preserves_edits(): void
    {
        $this->seed(DepartmentSeeder::class);
        $this->assertDatabaseHas('departments', ['code' => 'RADIOLOGY', 'day_shift' => true, 'night_shift' => false]);
        $this->assertDatabaseHas('departments', ['code' => 'DENTAL', 'day_shift' => true, 'night_shift' => false]);
        $this->assertDatabaseHas('departments', ['code' => 'PHARMACY', 'day_shift' => false, 'night_shift' => false]);
        $admin = $this->account();
        $pharmacy = Department::where('code', 'PHARMACY')->first();
        $this->api('GET', '/departments/'.$pharmacy->id, [], $this->token($admin))->assertOk()
            ->assertJsonPath('data.operation_mode', 'independent')->assertJsonPath('data.operating_hours.closes', '24:00');
        $this->api('PATCH', '/departments/'.$pharmacy->id, ['version' => 1, 'name' => 'Pharmacy Updated', 'reason' => 'Synthetic edit'], $this->token($admin))->assertOk();
        $auditCount = DB::table('audit_logs')->count();
        $this->seed(DepartmentSeeder::class);
        $this->assertDatabaseCount('departments', 3);
        $this->assertDatabaseHas('departments', ['id' => $pharmacy->id, 'name' => 'Pharmacy Updated', 'version' => 2]);
        $this->assertDatabaseCount('audit_logs', $auditCount);
    }

    #[DataProvider('invalidSchedules')]
    public function test_invalid_department_schedules_are_rejected(string $code, bool $day, bool $night): void
    {
        $admin = $this->account();
        $this->api('POST', '/departments', ['code' => $code, 'name' => 'Synthetic department', 'day_shift' => $day, 'night_shift' => $night], $this->token($admin))
            ->assertUnprocessable()->assertJsonPath('error.code', 'INVALID_SHIFT_AVAILABILITY');
        $this->assertDatabaseCount('departments', 0);
    }

    public static function invalidSchedules(): array
    {
        return [['RADIOLOGY', true, true], ['DENTAL', true, true], ['PHARMACY', true, false],
            ['PHARMACY', false, true], ['GENERAL', false, false]];
    }

    public function test_department_schedule_updates_and_codes_cannot_bypass_special_rules(): void
    {
        $this->seed(DepartmentSeeder::class);
        $admin = $this->account();
        $token = $this->token($admin);
        $department = Department::where('code', 'RADIOLOGY')->first();
        $this->api('PATCH', '/departments/'.$department->id, ['night_shift' => true, 'version' => 1, 'reason' => 'Invalid'], $token)->assertUnprocessable();
        $this->api('PATCH', '/departments/'.$department->id, ['code' => 'GENERAL', 'version' => 1, 'reason' => 'Invalid'], $token)->assertUnprocessable();
        $this->assertFalse($department->fresh()->night_shift);
        $this->assertSame(1, $department->fresh()->version);
    }

    public function test_price_changes_are_immediate_precise_and_append_only(): void
    {
        $this->freezeTime();
        $admin = $this->account();
        $token = $this->token($admin);
        $service = Service::factory()->create()->refresh();
        $oldPrice = $service->prices()->first();
        $this->travel(1)->seconds();
        $this->api('POST', '/services/'.$service->id.'/prices', ['amount' => '9999999999999999.99', 'version' => 1, 'reason' => 'Synthetic boundary'], $token)
            ->assertOk()->assertJsonPath('data.current_price', '9999999999999999.99')->assertJsonPath('data.version', 2);
        $this->assertSame('1000.00', $oldPrice->fresh()->amount);
        $history = $this->api('GET', '/services/'.$service->id.'/prices', [], $token)->assertOk()->assertJsonCount(2, 'data');
        $history->assertJsonPath('data.0.amount', '9999999999999999.99')->assertJsonPath('data.1.amount', '1000.00');
        $this->assertTrue($service->fresh()->latestPrice->effective_at->equalTo(now()));
        $this->assertDatabaseHas('audit_logs', ['action' => 'service.price_changed', 'actor_id' => $admin->id]);
        foreach (['UPDATE service_prices SET amount = 1', 'DELETE FROM service_prices', 'TRUNCATE service_prices CASCADE'] as $sql) {
            try {
                DB::transaction(fn () => DB::statement($sql));
                $this->fail('Price history was mutated.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('append-only', $exception->getMessage());
            }
        }
    }

    #[DataProvider('invalidAmounts')]
    public function test_invalid_money_inputs_are_rejected_without_price_changes(mixed $amount): void
    {
        $admin = $this->account();
        $service = Service::factory()->create()->refresh();
        $this->api('POST', '/services/'.$service->id.'/prices', ['amount' => $amount, 'version' => 1, 'reason' => 'Invalid amount'], $this->token($admin))
            ->assertUnprocessable();
        $this->assertDatabaseCount('service_prices', 1);
        $this->assertSame(1, $service->fresh()->version);
    }

    public static function invalidAmounts(): array
    {
        return [[1250], [12.5], ['-1'], ['1.001'], ['1e3'], ['10000000000000000'], ['001.00'], [null]];
    }

    public function test_unchanged_and_scheduled_prices_are_rejected(): void
    {
        $admin = $this->account();
        $service = Service::factory()->create()->refresh();
        $token = $this->token($admin);
        $this->api('POST', '/services/'.$service->id.'/prices', ['amount' => '1000', 'version' => 1, 'reason' => 'Same'], $token)
            ->assertConflict()->assertJsonPath('error.code', 'UNCHANGED_PRICE');
        $this->api('POST', '/services/'.$service->id.'/prices', ['amount' => '2000', 'version' => 1, 'reason' => 'Future', 'effective_at' => '2030-01-01'], $token)
            ->assertUnprocessable();
        $this->assertDatabaseCount('service_prices', 1);
    }

    public function test_department_deactivation_requires_handling_active_services_and_staff(): void
    {
        $admin = $this->account();
        $token = $this->token($admin);
        $department = Department::factory()->create()->refresh();
        $service = Service::factory()->create(['department_id' => $department->id])->refresh();
        $staff = StaffMember::factory()->create(['department_id' => $department->id])->refresh();
        $change = ['version' => 1, 'reason' => 'Synthetic closure'];
        $this->api('POST', '/departments/'.$department->id.'/deactivate', $change, $token)->assertConflict();
        $this->api('POST', '/services/'.$service->id.'/deactivate', $change, $token)->assertOk();
        $this->api('POST', '/departments/'.$department->id.'/deactivate', $change, $token)->assertConflict();
        $this->api('POST', '/staff/'.$staff->id.'/deactivate', $change, $token)->assertOk();
        $this->api('POST', '/departments/'.$department->id.'/deactivate', $change, $token)
            ->assertOk()->assertJsonPath('data.is_active', false);
        $this->api('GET', '/services/'.$service->id.'/prices', [], $token)->assertOk()->assertJsonCount(1, 'data');
        $this->api('GET', '/staff/'.$staff->id, [], $token)->assertOk()->assertJsonPath('data.deactivation_reason', 'Synthetic closure');
        $this->assertDatabaseHas('staff_members', ['id' => $staff->id, 'is_active' => false]);
        $this->assertDatabaseHas('services', ['id' => $service->id, 'is_active' => false]);
    }

    public function test_inactive_departments_reject_new_records_and_child_reactivation(): void
    {
        $admin = $this->account();
        $token = $this->token($admin);
        $department = Department::factory()->create(['is_active' => false, 'deactivated_at' => now(), 'deactivation_reason' => 'Synthetic']);
        $staff = StaffMember::factory()->create(['department_id' => $department->id, 'is_active' => false, 'deactivated_at' => now(), 'deactivation_reason' => 'Synthetic'])->refresh();
        $service = Service::factory()->create(['department_id' => $department->id, 'is_active' => false, 'deactivated_at' => now(), 'deactivation_reason' => 'Synthetic'])->refresh();
        $this->api('POST', '/services', ['department_id' => $department->id, 'code' => 'NEW_TEST', 'name' => 'Test', 'price' => '0'], $token)->assertConflict();
        $this->api('POST', '/staff', ['department_id' => $department->id, 'name' => 'Test', 'role' => 'Test'], $token)->assertConflict();
        $this->api('POST', '/staff/'.$staff->id.'/reactivate', ['version' => 1, 'reason' => 'Test'], $token)->assertConflict();
        $this->api('POST', '/services/'.$service->id.'/reactivate', ['version' => 1, 'reason' => 'Test'], $token)->assertConflict();
        $this->api('POST', '/departments/'.$department->id.'/reactivate', ['version' => 1, 'reason' => 'Reopen'], $token)->assertOk();
        $this->api('POST', '/staff/'.$staff->id.'/reactivate', ['version' => 1, 'reason' => 'Return'], $token)->assertOk()->assertJsonPath('data.deactivated_at', null);
        $this->api('POST', '/services/'.$service->id.'/reactivate', ['version' => 1, 'reason' => 'Return'], $token)->assertOk();
    }

    public function test_default_lists_exclude_inactive_records_but_history_can_be_requested(): void
    {
        $admin = $this->account();
        $token = $this->token($admin);
        $active = StaffMember::factory()->create()->refresh();
        $inactive = StaffMember::factory()->create(['department_id' => $active->department_id, 'is_active' => false, 'deactivated_at' => now(), 'deactivation_reason' => 'Synthetic']);
        $this->api('GET', '/staff', [], $token)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $active->id);
        $this->api('GET', '/staff?status=all', [], $token)->assertOk()->assertJsonCount(2, 'data');
        $this->api('GET', '/staff?status=inactive&department_id='.$active->department_id, [], $token)->assertOk()->assertJsonPath('data.0.id', $inactive->id);
        $this->api('GET', '/staff?per_page=1000', [], $token)->assertUnprocessable();
        $this->api('GET', '/services?status=invalid', [], $token)->assertUnprocessable();
        $this->api('GET', '/departments?sort=name;DROP TABLE users', [], $token)->assertUnprocessable();
    }

    public function test_staff_transfer_and_metadata_updates_keep_audited_history(): void
    {
        $admin = $this->account();
        $token = $this->token($admin);
        $staff = StaffMember::factory()->create()->refresh();
        $oldDepartment = $staff->department_id;
        $nextDepartment = Department::factory()->create();
        $this->api('PATCH', '/staff/'.$staff->id, ['department_id' => $nextDepartment->id, 'name' => 'Updated Synthetic Staff',
            'role' => 'Senior Synthetic Clinician', 'version' => 1, 'reason' => 'Synthetic transfer'], $token)
            ->assertOk()->assertJsonPath('data.department_id', $nextDepartment->id)->assertJsonPath('data.version', 2);
        $audit = DB::table('audit_logs')->where('action', 'staff.updated')->first();
        $before = json_decode(Crypt::decryptString($audit->before), true);
        $after = json_decode(Crypt::decryptString($audit->after), true);
        $this->assertSame($oldDepartment, $before['department_id']);
        $this->assertSame($nextDepartment->id, $after['department_id']);
        $this->assertDatabaseCount('users', 1);
        $this->api('PATCH', '/staff/'.$staff->id, ['salary' => '10000', 'version' => 2, 'reason' => 'No payroll yet'], $token)->assertUnprocessable();
    }

    public function test_stale_versions_block_overwrites_and_duplicate_price_updates(): void
    {
        $admin = $this->account();
        $token = $this->token($admin);
        $service = Service::factory()->create()->refresh();
        $payload = ['amount' => '1500', 'version' => 1, 'reason' => 'Change'];
        $this->api('POST', '/services/'.$service->id.'/prices', $payload, $token)->assertOk();
        $this->api('POST', '/services/'.$service->id.'/prices', $payload, $token)->assertConflict()->assertJsonPath('error.code', 'STALE_VERSION');
        $this->api('POST', '/services/'.$service->id.'/deactivate', ['version' => 1, 'reason' => 'Stale'], $token)->assertConflict();
        $this->assertDatabaseCount('service_prices', 2);
        $this->assertTrue($service->fresh()->is_active);
    }

    #[DataProvider('nonEditors')]
    public function test_only_administrator_can_modify_setup(string $role): void
    {
        $user = $this->account($role);
        $token = $this->token($user);
        $department = Department::factory()->create();
        $service = Service::factory()->create(['department_id' => $department->id]);
        $staff = StaffMember::factory()->create(['department_id' => $department->id]);
        foreach ([
            ['POST', '/departments'], ['PATCH', '/departments/'.$department->id], ['POST', '/departments/'.$department->id.'/deactivate'],
            ['POST', '/departments/'.$department->id.'/reactivate'], ['POST', '/services'], ['PATCH', '/services/'.$service->id],
            ['POST', '/services/'.$service->id.'/prices'], ['POST', '/services/'.$service->id.'/deactivate'], ['POST', '/services/'.$service->id.'/reactivate'],
            ['POST', '/staff'], ['PATCH', '/staff/'.$staff->id], ['POST', '/staff/'.$staff->id.'/deactivate'], ['POST', '/staff/'.$staff->id.'/reactivate'],
        ] as [$method, $path]) {
            $this->api($method, $path, [], $token)->assertForbidden();
        }
        $this->assertFalse(Gate::forUser($user)->allows('setup.manage'));
        $this->assertFalse(Gate::forUser($user)->allows('staff.manage'));
    }

    public static function nonEditors(): array
    {
        return [['director'], ['system_administrator']];
    }

    public function test_director_can_read_while_system_administrator_cannot_access_setup_data(): void
    {
        $director = $this->account('director');
        $sysadmin = $this->account('system_administrator');
        $service = Service::factory()->create();
        $staff = StaffMember::factory()->create();
        foreach (['/departments', '/services', '/services/'.$service->id, '/services/'.$service->id.'/prices', '/staff', '/staff/'.$staff->id] as $path) {
            $this->api('GET', $path, [], $this->token($director))->assertOk();
            $this->api('GET', $path, [], $this->token($sysadmin))->assertForbidden()->assertDontSee('1000.00');
        }
        $this->api('GET', '/services')->assertUnauthorized();
    }

    public function test_duplicate_codes_names_immutable_fields_and_missing_data_are_rejected(): void
    {
        $admin = $this->account();
        $token = $this->token($admin);
        $department = Department::factory()->create();
        $service = Service::factory()->create(['department_id' => $department->id]);
        $this->api('POST', '/departments', ['code' => 'UNIQUE_CODE', 'name' => strtolower($department->name), 'day_shift' => true, 'night_shift' => false], $token)->assertUnprocessable();
        $this->api('POST', '/services', ['code' => $service->code, 'department_id' => $department->id, 'name' => 'Other', 'price' => '0'], $token)->assertUnprocessable();
        $this->api('POST', '/services', ['code' => 'UNIQUE_SERVICE', 'department_id' => $department->id, 'name' => strtolower($service->name), 'price' => '0'], $token)->assertUnprocessable();
        $this->api('POST', '/staff', ['name' => 'Test', 'role' => 'Test', 'department_id' => 999999], $token)->assertUnprocessable();
        $this->api('POST', '/staff', ['name' => 'Test', 'role' => 'Test', 'department_id' => $department->id, 'is_active' => false], $token)->assertUnprocessable();
        foreach (['/departments', '/services', '/staff'] as $path) {
            $this->api('POST', $path, [], $token)->assertUnprocessable();
        }
        $this->api('DELETE', '/services/'.$service->id, [], $token)->assertStatus(405);
    }

    public function test_catalogue_and_audit_changes_roll_back_together(): void
    {
        $admin = $this->account();
        $department = Department::factory()->create();
        DB::statement("ALTER TABLE audit_logs ADD CONSTRAINT synthetic_audit_failure CHECK (action <> 'service.created')");
        $this->api('POST', '/services', ['department_id' => $department->id, 'code' => 'ROLLBACK', 'name' => 'Rollback test', 'price' => '10'], $this->token($admin))->assertStatus(500);
        $this->assertDatabaseCount('services', 0);
        $this->assertDatabaseCount('service_prices', 0);
    }

    public function test_synthetic_seed_is_idempotent_and_never_runs_against_live_configuration(): void
    {
        $this->seed(SetupDemoSeeder::class);
        $this->seed(SetupDemoSeeder::class);
        $this->assertDatabaseCount('departments', 1);
        $this->assertDatabaseCount('services', 1);
        $this->assertDatabaseCount('staff_members', 1);
        $this->assertDatabaseCount('service_prices', 1);
        config(['database.connections.pgsql.database' => 'postgres']);
        $this->expectException(\LogicException::class);
        $this->seed(SetupDemoSeeder::class);
    }

    public function test_all_setup_tables_have_rls_and_no_public_policies(): void
    {
        $this->assertSame([], DB::select("SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND NOT rowsecurity"));
        $this->assertSame([], DB::select("SELECT policyname FROM pg_policies WHERE schemaname = 'public'"));
    }
}
