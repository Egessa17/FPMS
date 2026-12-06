<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\FinancialOpening;
use App\Models\Service;
use App\Models\Shift;
use App\Models\StaffMember;
use App\Services\SetupService;
use Database\Seeders\ShiftDemoSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AccessFixtures;
use Tests\TestCase;

class ShiftTest extends TestCase
{
    use AccessFixtures, RefreshDatabase;

    private function draft(string $period = 'day'): array
    {
        $admin = $this->account();
        $shift = Shift::factory()->create(['created_by' => $admin->id, 'period' => $period, 'order_key' => '2026-01-01_'.($period === 'day' ? '0' : '1')]);

        return [$shift, $this->token($admin), $admin];
    }

    private function change(Shift $shift, array $data = []): array
    {
        return $data + ['version' => $shift->fresh()->version, 'reason' => 'Synthetic acceptance action'];
    }

    private function lineData(Service $service, array $splits = []): array
    {
        return ['service_id' => $service->id, 'quantity' => '4', 'splits' => $splits + ['cash' => '2', 'mtn_momo' => '1', 'airtel_money' => '0', 'airtel_merchant' => '0', 'credit' => '1']];
    }

    public function test_openings_need_director_approval_are_one_time_and_can_be_rejected_and_resubmitted(): void
    {
        $admin = $this->account();
        $director = $this->account('director');
        $token = $this->token($admin);
        $dt = $this->token($director);
        $data = ['business_date' => '2026-01-01', 'cash' => '10000', 'debt' => '5000', 'reason' => 'Initial balances'];
        $this->api('POST', '/shifts', ['business_date' => '2026-01-01', 'period' => 'day'], $token)->assertConflict()->assertJsonPath('error.code', 'OPENING_REQUIRED');
        $id = $this->api('POST', '/opening-balances', $data, $token)->assertCreated()->json('data.id');
        $this->api('POST', '/opening-balances', $data, $token)->assertConflict();
        $this->api('POST', "/opening-balances/$id/decision", ['version' => 1, 'decision' => 'approved', 'reason' => 'Check'], $token)->assertForbidden();
        $this->api('POST', "/opening-balances/$id/decision", ['version' => 1, 'decision' => 'rejected', 'reason' => 'Correct opening'], $dt)->assertOk()->assertJsonPath('data.status', 'rejected');
        $id = $this->api('POST', '/opening-balances', $data, $token)->assertCreated()->json('data.id');
        $this->api('POST', "/opening-balances/$id/decision", ['version' => 1, 'decision' => 'approved', 'reason' => 'Verified'], $dt)->assertOk()->assertJsonPath('data.status', 'approved');
        $this->api('POST', "/opening-balances/$id/decision", ['version' => 1, 'decision' => 'approved', 'reason' => 'Repeated'], $dt)->assertConflict();
        $this->api('POST', '/opening-balances', $data, $token)->assertConflict();
        $shift = $this->api('POST', '/shifts', ['business_date' => '2026-01-01', 'period' => 'day'], $token)->assertCreated()->assertJsonPath('data.totals.opening_cash', '10000.00')->json('data.id');
        $this->api('POST', '/shifts', ['business_date' => '2026-01-01', 'period' => 'day'], $token)->assertOk()->assertJsonPath('data.id', $shift);
        $this->api('POST', '/shifts', ['business_date' => '2026-01-01', 'period' => 'night'], $token)->assertConflict()->assertJsonPath('error.code', 'DRAFT_EXISTS');
        $this->assertDatabaseHas('audit_logs', ['action' => 'opening.approved', 'actor_id' => $director->id]);
    }

    public function test_full_shift_reconciles_channels_closes_once_and_carries_cash_and_debt_forward(): void
    {
        [$shift,$token] = $this->draft();
        $director = $this->account('director');
        $service = Service::factory()->create();
        $staff = StaffMember::factory()->create(['department_id' => $service->department_id]);
        $base = '/shifts/'.$shift->id;
        $this->api('POST', $base.'/lines', $this->change($shift, $this->lineData($service)), $token)->assertOk()->assertJsonPath('data.totals.gross', '4000.00');
        $this->api('PUT', $base.'/roster', $this->change($shift, ['staff_ids' => [$staff->id]]), $token)->assertOk();
        $this->api('POST', $base.'/movements', $this->change($shift, ['kind' => 'debt_recovery', 'channel' => 'cash', 'amount' => '500', 'description' => 'Debt collected']), $token)->assertOk();
        $this->api('POST', $base.'/movements', $this->change($shift, ['kind' => 'expense', 'channel' => 'cash', 'amount' => '200', 'description' => 'Supplies']), $token)->assertOk();
        $this->api('POST', $base.'/movements', $this->change($shift, ['kind' => 'expense', 'channel' => 'mtn_momo', 'amount' => '100', 'description' => 'Transport']), $token)->assertOk();
        $this->api('PUT', $base.'/reconciliation', $this->change($shift, ['cash_counted' => '12300', 'banked' => '12000', 'bank_reference' => 'SYNTHETIC-001']), $token)
            ->assertOk()->assertJsonPath('data.totals.expected_cash', '12300.00')->assertJsonPath('data.totals.cash_variance', '0.00');
        $closed = $this->api('POST', $base.'/close', $this->change($shift), $token)->assertOk()
            ->assertJsonPath('data.status', 'closed')->assertJsonPath('data.totals.cash_retained', '300.00')
            ->assertJsonPath('data.totals.debt_after', '5500.00')->assertJsonPath('data.totals.paid_revenue', '3000.00')
            ->assertJsonPath('data.totals.total_expenses', '300.00')->assertJsonPath('data.totals.net_channel_movements.mtn_momo', '900.00')
            ->assertJsonPath('data.totals.provisional', false)->json('data');
        $this->api('POST', $base.'/close', $this->change($shift), $token)->assertConflict()->assertJsonPath('error.code', 'SHIFT_CLOSED');
        $this->assertDatabaseCount('shift_postings', 1);
        $this->assertDatabaseCount('shift_notices', 1);
        $this->api('GET', '/shift-notices', [], $this->token($director))->assertOk()->assertJsonPath('data.0.shift_id', $shift->id);
        $this->api('GET', $base, [], $this->token($director))->assertOk()->assertJson(['data' => ['totals' => $closed['totals']]]);
        $this->api('POST', '/shifts', ['business_date' => '2026-01-01', 'period' => 'night'], $token)->assertCreated()
            ->assertJsonPath('data.business_date', '2026-01-01')->assertJsonPath('data.totals.opening_cash', '300.00')->assertJsonPath('data.totals.opening_debt', '5500.00');
        $this->assertDatabaseHas('audit_logs', ['action' => 'shift.closed', 'subject_id' => (string) $shift->id]);
    }

    public function test_fractional_channel_rounding_and_price_name_and_unit_snapshots_survive_catalogue_changes(): void
    {
        [$shift,$token,$admin] = $this->draft();
        $service = Service::factory()->create(['unit' => 'Gram']);
        $data = $this->lineData($service, ['cash' => '0.5', 'mtn_momo' => '0.5', 'credit' => '0']);
        $data['quantity'] = '1';
        $data['unit_price'] = '0.01';
        $base = '/shifts/'.$shift->id;
        $response = $this->api('POST', $base.'/lines', $this->change($shift, $data), $token)->assertOk()
            ->assertJsonPath('data.lines.0.quantity', '1.000')->assertJsonPath('data.lines.0.unit', 'Gram')
            ->assertJsonPath('data.lines.0.amounts.cash', '0.01')->assertJsonPath('data.totals.gross', '0.02');
        $oldName = $service->name;
        $oldPrice = $response->json('data.lines.0.service_price_id');
        $lineId = $response->json('data.lines.0.id');
        app(SetupService::class)->changePrice($admin->id, $service->id, ['version' => 1, 'amount' => '2500', 'reason' => 'Revision']);
        app(SetupService::class)->updateService($admin->id, $service->id, ['version' => 2, 'name' => 'Updated synthetic name', 'unit' => 'Pack', 'reason' => 'Revision']);
        $this->api('GET', $base, [], $token)->assertOk()->assertJsonPath('data.lines.0.service_price_id', $oldPrice)
            ->assertJsonPath('data.lines.0.service_name', $oldName)->assertJsonPath('data.lines.0.unit', 'Gram')
            ->assertJsonPath('data.lines.0.unit_price', '0.01')->assertJsonPath('data.lines.0.catalogue_price', '1000.00');
        unset($data['unit_price']);
        $this->api('PATCH', $base.'/lines/'.$lineId, $this->change($shift, $data), $token)->assertOk()
            ->assertJsonPath('data.lines.0.service_price_id', $oldPrice)->assertJsonPath('data.lines.0.unit', 'Gram')
            ->assertJsonPath('data.lines.0.unit_price', '0.01')->assertJsonPath('data.totals.gross', '0.02');
    }

    #[DataProvider('invalidLines')]
    public function test_invalid_line_values_leave_no_changes(array $override, string $error): void
    {
        [$shift,$token] = $this->draft();
        $service = Service::factory()->create();
        $data = array_replace_recursive($this->lineData($service), $override);
        $this->api('POST', '/shifts/'.$shift->id.'/lines', $this->change($shift, $data), $token)->assertUnprocessable()->assertJsonPath('error.code', $error);
        $this->assertDatabaseCount('shift_lines', 0);
        $this->assertSame(1, $shift->fresh()->version);
    }

    public static function invalidLines(): array
    {
        return [
            'split mismatch' => [['quantity' => '5'], 'SPLIT_MISMATCH'],
            'floating quantity' => [['quantity' => 4.0], 'VALIDATION_FAILED'],
            'negative split' => [['splits' => ['cash' => '-2']], 'VALIDATION_FAILED'],
            'extra channel' => [['splits' => ['bank' => '1']], 'VALIDATION_FAILED'],
            'too many decimals' => [['quantity' => '4.0001'], 'VALIDATION_FAILED'],
            'zero quantity' => [['quantity' => '0'], 'VALIDATION_FAILED'],
            'negative price' => [['unit_price' => '-1'], 'VALIDATION_FAILED'],
            'floating price' => [['unit_price' => 1.5], 'VALIDATION_FAILED'],
            'injected total' => [['gross' => '1'], 'VALIDATION_FAILED'],
            'overflow' => [['unit_price' => '9999999999999999.99'], 'AMOUNT_OUT_OF_RANGE'],
        ];
    }

    #[DataProvider('dayOnly')]
    public function test_day_only_departments_reject_night_sales_and_rosters(string $code): void
    {
        [$shift,$token] = $this->draft('night');
        $department = Department::factory()->create(['code' => $code, 'day_shift' => $code !== 'PHARMACY', 'night_shift' => false]);
        $service = Service::factory()->create(['department_id' => $department->id]);
        $staff = StaffMember::factory()->create(['department_id' => $department->id]);
        $base = '/shifts/'.$shift->id;
        $this->api('POST', $base.'/lines', $this->change($shift, $this->lineData($service)), $token)->assertUnprocessable()->assertJsonPath('error.code', 'DEPARTMENT_UNAVAILABLE');
        $this->api('PUT', $base.'/roster', $this->change($shift, ['staff_ids' => [$staff->id]]), $token)->assertUnprocessable();
        $this->assertDatabaseCount('shift_lines', 0);
        $this->assertDatabaseCount('shift_staff', 0);
    }

    public static function dayOnly(): array
    {
        return [['RADIOLOGY'], ['DENTAL'], ['PHARMACY']];
    }

    public function test_pharmacy_is_counted_once_in_day_sales_and_roster_is_required(): void
    {
        [$shift,$token] = $this->draft();
        $this->seed(ShiftDemoSeeder::class);
        $service = Service::where('code', 'SYNTHETIC_DRUG')->firstOrFail();
        $base = '/shifts/'.$shift->id;
        $this->api('POST', $base.'/lines', $this->change($shift, $this->lineData($service)), $token)->assertOk()->assertJsonPath('data.totals.gross', '2000.00');
        $this->api('PUT', $base.'/reconciliation', $this->change($shift, ['cash_counted' => '11000', 'banked' => '0']), $token)->assertOk();
        $this->api('POST', $base.'/close', $this->change($shift), $token)->assertConflict()->assertJsonPath('error.code', 'ROSTER_REQUIRED');
        $staff = StaffMember::where('name', 'Synthetic Pharmacist')->firstOrFail();
        $this->api('PUT', $base.'/roster', $this->change($shift, ['staff_ids' => [$staff->id]]), $token)->assertOk();
        $this->api('POST', $base.'/close', $this->change($shift), $token)->assertOk()->assertJsonPath('data.totals.gross', '2000.00');
    }

    public function test_variance_requires_explanation_and_banking_cannot_exceed_counted_cash(): void
    {
        [$shift,$token] = $this->draft();
        $base = '/shifts/'.$shift->id;
        $this->api('POST', $base.'/close', $this->change($shift), $token)->assertConflict()->assertJsonPath('error.code', 'RECONCILIATION_REQUIRED');
        $this->api('PUT', $base.'/reconciliation', $this->change($shift, ['cash_counted' => '9900', 'banked' => '10000', 'bank_reference' => 'TEST']), $token)->assertUnprocessable()->assertJsonPath('error.code', 'EXCESS_BANKING');
        $this->api('PUT', $base.'/reconciliation', $this->change($shift, ['cash_counted' => '9900', 'banked' => '9000']), $token)->assertUnprocessable()->assertJsonPath('error.code', 'BANK_REFERENCE_REQUIRED');
        $this->api('PUT', $base.'/reconciliation', $this->change($shift, ['cash_counted' => '9900', 'banked' => '9000', 'bank_reference' => 'TEST']), $token)->assertOk();
        $this->api('POST', $base.'/close', $this->change($shift), $token)->assertConflict()->assertJsonPath('error.code', 'VARIANCE_REASON_REQUIRED');
        $this->api('PUT', $base.'/reconciliation', $this->change($shift, ['cash_counted' => '9900', 'banked' => '9000', 'bank_reference' => 'TEST', 'variance_reason' => 'Counted shortage']), $token)->assertOk();
        $this->api('POST', $base.'/close', $this->change($shift), $token)->assertOk()->assertJsonPath('data.totals.cash_variance', '-100.00')->assertJsonPath('data.totals.cash_retained', '900.00');
    }

    public function test_excess_debt_recovery_cannot_post_and_movement_correction_is_audited(): void
    {
        [$shift,$token] = $this->draft();
        $base = '/shifts/'.$shift->id;
        $row = $this->api('POST', $base.'/movements', $this->change($shift, ['kind' => 'debt_recovery', 'channel' => 'mtn_momo', 'amount' => '6000', 'description' => 'Collection']), $token)->assertOk()->json('data.movements.0.id');
        $this->api('PUT', $base.'/reconciliation', $this->change($shift, ['cash_counted' => '10000', 'banked' => '0']), $token)->assertOk();
        $this->api('POST', $base.'/close', $this->change($shift), $token)->assertConflict()->assertJsonPath('error.code', 'EXCESS_DEBT_RECOVERY');
        $this->assertDatabaseCount('shift_postings', 0);
        $this->api('DELETE', $base.'/movements/'.$row, $this->change($shift), $token)->assertOk()->assertJsonPath('data.totals.total_debt_recovered', '0.00');
        $this->assertDatabaseHas('audit_logs', ['action' => 'shift.detail_removed']);
    }

    public function test_stale_versions_and_cross_shift_child_ids_cannot_change_data(): void
    {
        [$shift,$token] = $this->draft();
        $service = Service::factory()->create();
        $base = '/shifts/'.$shift->id;
        $line = $this->api('POST', $base.'/lines', $this->change($shift, $this->lineData($service)), $token)->assertOk()->json('data.lines.0.id');
        $this->api('DELETE', $base.'/lines/'.$line, ['version' => 1, 'reason' => 'Stale'], $token)->assertConflict()->assertJsonPath('error.code', 'STALE_VERSION');
        $this->api('DELETE', $base.'/lines/999999', $this->change($shift), $token)->assertNotFound();
        $this->api('PATCH', $base.'/lines/'.$line, $this->change($shift, $this->lineData($service) + ['unit_price' => '2000']), $token)->assertOk()->assertJsonPath('data.totals.gross', '8000.00');
        $this->api('DELETE', $base.'/lines/'.$line, $this->change($shift), $token)->assertOk()->assertJsonPath('data.totals.gross', '0.00');
    }

    public function test_closed_shift_rejects_all_mutations_and_database_tampering(): void
    {
        [$shift,$token] = $this->draft();
        $base = '/shifts/'.$shift->id;
        $service = Service::factory()->create();
        $staff = StaffMember::factory()->create(['department_id' => $service->department_id]);
        $line = $this->api('POST', $base.'/lines', $this->change($shift, $this->lineData($service)), $token)->assertOk()->json('data.lines.0.id');
        $this->api('PUT', $base.'/roster', $this->change($shift, ['staff_ids' => [$staff->id]]), $token)->assertOk();
        $this->api('PUT', $base.'/reconciliation', $this->change($shift, ['cash_counted' => '12000', 'banked' => '0']), $token)->assertOk();
        $this->api('POST', $base.'/close', $this->change($shift), $token)->assertOk();
        foreach ([
            ['POST', '/lines', $this->lineData($service)], ['PATCH', '/lines/'.$line, $this->lineData($service)],
            ['DELETE', '/lines/'.$line, []], ['PUT', '/roster', ['staff_ids' => []]],
            ['POST', '/movements', ['kind' => 'expense', 'channel' => 'cash', 'amount' => '1', 'description' => 'Test']],
            ['DELETE', '/movements/999', []], ['PUT', '/reconciliation', ['cash_counted' => '12000', 'banked' => '0']],
        ] as [$method,$path,$data]) {
            $this->api($method, $base.$path, $this->change($shift, $data), $token)->assertConflict()->assertJsonPath('error.code', 'SHIFT_CLOSED');
        }
        foreach (["UPDATE shifts SET status = 'draft' WHERE id = ".$shift->id,
            "DELETE FROM shift_lines WHERE id = $line", 'UPDATE shift_postings SET debt_after = 0', 'TRUNCATE shift_staff'] as $sql) {
            try {
                DB::transaction(fn () => DB::statement($sql));
                $this->fail('Financial history changed');
            } catch (QueryException) {
            }
        }
        $this->assertDatabaseCount('shift_lines', 1);
        $this->assertDatabaseCount('shift_postings', 1);
    }

    public function test_close_rolls_back_posting_status_and_notices_if_audit_fails(): void
    {
        [$shift,$token] = $this->draft();
        $this->account('director');
        $this->api('PUT', '/shifts/'.$shift->id.'/reconciliation', $this->change($shift, ['cash_counted' => '10000', 'banked' => '0']), $token)->assertOk();
        DB::statement("ALTER TABLE audit_logs ADD CONSTRAINT synthetic_close_failure CHECK (action <> 'shift.closed')");
        $this->api('POST', '/shifts/'.$shift->id.'/close', $this->change($shift), $token)->assertStatus(500);
        $this->assertSame('draft', $shift->fresh()->status);
        $this->assertDatabaseCount('shift_postings', 0);
        $this->assertDatabaseCount('shift_notices', 0);
    }

    public function test_role_boundaries_and_unauthenticated_requests_do_not_expose_finances(): void
    {
        [$shift,$token] = $this->draft();
        $director = $this->token($this->account('director'));
        $system = $this->token($this->account('system_administrator'));
        foreach (['/shifts', '/shifts/'.$shift->id, '/opening-balances', '/shift-notices'] as $path) {
            $this->api('GET', $path)->assertUnauthorized();
            $this->api('GET', $path, [], $system)->assertForbidden()->assertJsonMissingPath('data');
        }
        foreach ([$director, $system] as $denied) {
            foreach ([['POST', '/shifts', ['business_date' => '2026-01-02', 'period' => 'day']],
                ['POST', '/opening-balances', []], ['POST', '/shifts/'.$shift->id.'/close', []],
                ['POST', '/shifts/'.$shift->id.'/lines', []], ['PUT', '/shifts/'.$shift->id.'/roster', []],
                ['POST', '/shifts/'.$shift->id.'/movements', []], ['PUT', '/shifts/'.$shift->id.'/reconciliation', []],
                ['PATCH', '/shifts/'.$shift->id.'/lines/1', []], ['DELETE', '/shifts/'.$shift->id.'/lines/1', []],
                ['DELETE', '/shifts/'.$shift->id.'/movements/1', []]] as [$method,$path,$data]) {
                $this->api($method, $path, $data, $denied)->assertForbidden();
            }
        }
        $this->api('GET', '/shifts/'.$shift->id, [], $director)->assertOk();
        $this->api('GET', '/shift-notices', [], $token)->assertForbidden();
        $this->api('POST', '/opening-balances/1/decision', [], $system)->assertForbidden();
    }

    public function test_chronology_and_future_dates_are_rejected_without_creating_a_shift(): void
    {
        $this->travelTo(Carbon::parse('2026-01-02 23:00:00', 'Africa/Kampala'));
        $admin = $this->account();
        $token = $this->token($admin);
        FinancialOpening::factory()->approved()->create();
        $this->api('POST', '/shifts', ['business_date' => '2025-12-31', 'period' => 'night'], $token)->assertConflict()->assertJsonPath('error.code', 'SHIFT_ORDER');
        $this->api('POST', '/shifts', ['business_date' => '2026-01-03', 'period' => 'day'], $token)->assertUnprocessable();
        $this->assertDatabaseCount('shifts', 0);
    }

    public function test_inactive_staff_and_services_are_rejected_and_credit_expenses_are_invalid(): void
    {
        [$shift,$token,$admin] = $this->draft();
        $base = '/shifts/'.$shift->id;
        $service = Service::factory()->create();
        $staff = StaffMember::factory()->create(['department_id' => $service->department_id]);
        app(SetupService::class)->serviceStatus($admin->id, $service->id, false, ['version' => 1, 'reason' => 'Inactive']);
        app(SetupService::class)->staffStatus($admin->id, $staff->id, false, ['version' => 1, 'reason' => 'Inactive']);
        $this->api('POST', $base.'/lines', $this->change($shift, $this->lineData($service)), $token)->assertUnprocessable()->assertJsonPath('error.code', 'SERVICE_INACTIVE');
        $this->api('PUT', $base.'/roster', $this->change($shift, ['staff_ids' => [$staff->id]]), $token)->assertUnprocessable()->assertJsonPath('error.code', 'STAFF_INACTIVE');
        $this->api('POST', $base.'/movements', $this->change($shift, ['kind' => 'expense', 'channel' => 'credit', 'amount' => '100', 'description' => 'Invalid']), $token)->assertUnprocessable();
    }

    public function test_new_tables_are_private_and_synthetic_seeder_is_idempotent_and_restricted(): void
    {
        $this->seed(ShiftDemoSeeder::class);
        $this->seed(ShiftDemoSeeder::class);
        $this->assertSame(1, Service::where('code', 'SYNTHETIC_DRUG')->count());
        $this->assertCount(0, DB::select("SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND NOT rowsecurity"));
        $this->assertCount(0, DB::select("SELECT policyname FROM pg_policies WHERE schemaname = 'public'"));
        config(['database.connections.pgsql.database' => 'not_test']);
        $this->expectException(\LogicException::class);
        (new ShiftDemoSeeder)->run();
    }

    public function test_a_submitter_cannot_approve_their_own_opening_after_becoming_a_director(): void
    {
        $director = $this->account('director');
        $opening = FinancialOpening::factory()->create(['submitted_by' => $director->id]);
        $this->api('POST', '/opening-balances/'.$opening->id.'/decision',
            ['version' => 1, 'decision' => 'approved', 'reason' => 'Self approval attempt'], $this->token($director))
            ->assertForbidden()->assertJsonPath('error.code', 'SELF_APPROVAL');
        $this->assertSame('pending', $opening->fresh()->status);
    }

    public function test_a_child_id_from_another_shift_cannot_be_modified(): void
    {
        [$first, $token] = $this->draft();
        $movement = $this->api('POST', '/shifts/'.$first->id.'/movements', $this->change($first,
            ['kind' => 'expense', 'channel' => 'cash', 'amount' => '100', 'description' => 'Synthetic expense']), $token)
            ->assertOk()->json('data.movements.0.id');
        $this->api('PUT', '/shifts/'.$first->id.'/reconciliation',
            $this->change($first, ['cash_counted' => '9900', 'banked' => '0']), $token)->assertOk();
        $this->api('POST', '/shifts/'.$first->id.'/close', $this->change($first), $token)->assertOk();
        $second = $this->api('POST', '/shifts', ['business_date' => '2026-01-01', 'period' => 'night'], $token)
            ->assertCreated()->json('data.id');
        $this->api('DELETE', '/shifts/'.$second.'/movements/'.$movement,
            ['version' => 1, 'reason' => 'Wrong shift'], $token)->assertNotFound();
        $this->assertDatabaseHas('shift_movements', ['id' => $movement, 'shift_id' => $first->id, 'amount' => '100.00']);
    }

    public function test_fractional_quantities_support_three_places_and_all_paid_channels(): void
    {
        [$shift, $token] = $this->draft();
        $service = Service::factory()->create();
        $this->api('POST', '/shifts/'.$shift->id.'/lines', $this->change($shift, [
            'service_id' => $service->id, 'unit_price' => '12.34', 'quantity' => '1.001',
            'splits' => ['cash' => '0.001', 'mtn_momo' => '0.250', 'airtel_money' => '0.250',
                'airtel_merchant' => '0.250', 'credit' => '0.250'],
        ]), $token)->assertOk()->assertJsonPath('data.totals.revenue.cash', '0.01')
            ->assertJsonPath('data.totals.revenue.mtn_momo', '3.09')
            ->assertJsonPath('data.totals.revenue.airtel_money', '3.09')
            ->assertJsonPath('data.totals.revenue.airtel_merchant', '3.09')
            ->assertJsonPath('data.totals.credit_given', '3.09')->assertJsonPath('data.totals.gross', '12.37');
    }
}
