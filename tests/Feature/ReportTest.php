<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\DirectorLoan;
use App\Models\FinancialOpening;
use App\Models\FinancialReport;
use App\Models\Service;
use App\Models\Shift;
use App\Models\StaffMember;
use App\Models\StaffPayProfile;
use App\Services\PayrollService;
use App\Services\ReportChart;
use App\Services\ReportPeriod;
use App\Services\ReportService;
use App\Services\ShiftService;
use App\Services\TreasuryService;
use Database\Seeders\PayrollRateSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AccessFixtures;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use AccessFixtures, RefreshDatabase;

    private function criteria(array $extra = []): array
    {
        return array_replace(['period' => 'daily', 'date' => '2026-01-01', 'scope' => 'daily', 'reason' => 'Synthetic report'], $extra);
    }

    private function closed(int $actor, string $date = '2026-01-01', string $period = 'day'): Shift
    {
        $service = app(ShiftService::class);
        $shift = $service->open($actor, ['business_date' => $date, 'period' => $period]);
        $shift = $service->reconcile($actor, $shift->id, ['version' => $shift->version, 'cash_counted' => $shift->opening_cash, 'banked' => '0', 'reason' => 'Counted']);

        return $service->close($actor, $shift->id, ['version' => $shift->version, 'reason' => 'Closed']);
    }

    public static function periods(): array
    {
        return [
            'week' => ['weekly', '2026-01-04', '2025-12-29', '2026-01-04'],
            'fortnight' => ['fortnightly', '2026-01-05', '2026-01-05', '2026-01-18'],
            'leap month' => ['monthly', '2024-02-29', '2024-02-01', '2024-02-29'],
            'quarter' => ['quarterly', '2026-11-15', '2026-10-01', '2026-12-31'],
            'half' => ['half_year', '2026-08-31', '2026-07-01', '2026-12-31'],
            'year' => ['annual', '2026-06-02', '2026-01-01', '2026-12-31'],
        ];
    }

    #[DataProvider('periods')]
    public function test_calendar_boundaries(string $period, string $date, string $start, string $end): void
    {
        $range = ReportPeriod::resolve($this->criteria(compact('period', 'date')));
        $this->assertSame($start, $range['start']);
        $this->assertSame($end, $range['end']);
        $this->assertSame('Africa/Kampala', $range['timezone']);
    }

    public function test_reports_require_financial_access_and_validate_criteria(): void
    {
        $this->api('GET', '/reports', [])->assertUnauthorized();
        $technical = $this->token($this->account('system_administrator'));
        $this->api('POST', '/reports', $this->criteria(), $technical)->assertForbidden();
        $token = $this->token($this->account());
        $this->api('POST', '/reports', [], $token)->assertUnprocessable()->assertJsonValidationErrors(['period', 'date', 'scope', 'reason'], 'error.details');
        $this->api('POST', '/reports', $this->criteria(['period' => 'shift']), $token)->assertUnprocessable()->assertJsonPath('error.code', 'SHIFT_SCOPE_REQUIRED');
        $this->api('POST', '/reports', $this->criteria(['period' => 'fortnightly']), $token)->assertUnprocessable()->assertJsonPath('error.code', 'MONDAY_REQUIRED');
        $this->api('POST', '/reports', $this->criteria(['scope' => 'night', 'comparison' => 'day_vs_night']), $token)->assertUnprocessable()->assertJsonValidationErrors('scope', 'error.details');
        $this->api('POST', '/reports', $this->criteria(['payload' => ['revenue' => 999]]), $token)->assertUnprocessable();
        $this->api('GET', '/reports?per_page=101', [], $token)->assertUnprocessable();
        $id = $this->api('POST', '/reports', $this->criteria(), $token)->assertCreated()->assertJsonPath('data.payload.provisional', true)->json('data.id');
        $this->api('GET', "/reports/$id", [], $this->token($this->account('director')))->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'report.generated', 'subject_id' => (string) $id]);
    }

    public function test_closed_only_archive_is_encrypted_and_refresh_preserves_original(): void
    {
        $actor = $this->account();
        $token = $this->token($actor);
        FinancialOpening::factory()->approved()->create();
        $shift = Shift::factory()->create(['financial_opening_id' => FinancialOpening::first()->id, 'created_by' => $actor->id]);
        $id = $this->api('POST', '/reports', $this->criteria(), $token)->assertCreated()->assertJsonPath('data.payload.closed_shift_count', 0)->json('data.id');
        $original = FinancialReport::findOrFail($id)->payload;
        $this->assertStringNotContainsString('closed_shift_count', DB::table('financial_reports')->where('id', $id)->value('payload'));
        $this->closed($actor->id);
        $this->api('GET', "/reports/$id", [], $token)->assertJsonPath('data.outdated', true)->assertJsonPath('data.payload.closed_shift_count', 0);
        $revision = $this->api('POST', "/reports/$id/refresh", ['reason' => 'Closed shift now available'], $token)->assertCreated()
            ->assertJsonPath('data.revision', 2)->assertJsonPath('data.payload.closed_shift_count', 1)->json('data.id');
        $this->assertSame($original, FinancialReport::findOrFail($id)->payload);
        $this->api('POST', "/reports/$revision/refresh", ['reason' => 'Unchanged'], $token)->assertOk()->assertJsonPath('data.id', $revision);
        $this->api('POST', "/reports/$id/refresh", ['reason' => 'Old revision'], $token)->assertConflict()->assertJsonPath('error.code', 'REPORT_SUPERSEDED');
        $this->closed($actor->id, '2026-01-02');
        $this->api('GET', "/reports/$revision", [], $token)->assertJsonPath('data.outdated', false);
    }

    public function test_payroll_allocation_reconciles_month_and_is_shared_between_shifts(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 2));
        $actor = $this->account();
        $director = $this->account('director');
        FinancialOpening::factory()->approved()->create();
        $profile = StaffPayProfile::factory()->create(['monthly_salary' => '0.20', 'nssf_eligible' => false, 'nssf_reason' => 'Synthetic exemption']);
        $this->seed(PayrollRateSeeder::class);
        $payroll = app(PayrollService::class);
        $run = $payroll->create($actor->id, ['month' => '2026-01', 'reason' => 'Synthetic']);
        $report = app(ReportService::class)->create($actor->id, $this->criteria(['period' => 'monthly']));
        $this->assertSame('0.00', $report->payload['totals']['payroll']);
        $run = $payroll->submit($actor->id, $run->id, ['version' => $run->version, 'reason' => 'Review']);
        $run = $payroll->decide($director->id, $run->id, ['version' => $run->version, 'decision' => 'approved', 'reason' => 'Approve']);
        $shifts = app(ShiftService::class);
        $shift = $shifts->open($actor->id, ['business_date' => '2026-01-31', 'period' => 'day']);
        app(TreasuryService::class)->entry($actor->id, 'payroll_net', [
            'version' => $run->version, 'payroll_run_id' => $run->id, 'staff_member_id' => $profile->staff_member_id,
            'shift_id' => $shift->id, 'shift_version' => $shift->version, 'amount' => '0.20', 'channel' => 'cash',
            'reference' => 'Synthetic payroll settlement', 'reason' => 'Paid', 'idempotency_key' => (string) Str::uuid(),
        ]);
        $shift = $shifts->reconcile($actor->id, $shift->id, ['version' => $shift->fresh()->version, 'cash_counted' => '9999.80', 'banked' => '0', 'reason' => 'Counted']);
        $shifts->close($actor->id, $shift->id, ['version' => $shift->version, 'reason' => 'Closed']);
        $this->assertTrue(app(ReportService::class)->outdated($report));
        $updated = app(ReportService::class)->refresh($actor->id, $report->id, 'Approved');
        $this->assertSame('0.20', $updated->payload['totals']['payroll']);
        $this->assertSame('0.00', $updated->payload['series'][0]['payroll']);
        $this->assertSame('0.20', $updated->payload['series'][30]['payroll']);
        $this->assertSame('-0.20', $updated->payload['totals']['profit_loss']);
        $this->assertSame('0.00', $updated->payload['totals']['operating_expenses']);
        $this->assertSame('0.20', $updated->payload['treasury_outflows']['cash']);
        $comparison = app(ReportService::class)->create($actor->id, $this->criteria(['period' => 'monthly', 'comparison' => 'day_vs_night']))->payload;
        $this->assertSame('0.20', $comparison['comparison']['day']['totals']['shared_payroll']);
        $this->assertNull($comparison['comparison']['night']['totals']['profit_loss']);
        $this->assertSame('0.20', $comparison['totals']['payroll']);
    }

    public function test_archives_cannot_be_overwritten(): void
    {
        $report = FinancialReport::factory()->create();
        $this->expectException(QueryException::class);
        DB::table('financial_reports')->where('id', $report->id)->update(['revision' => 2]);
    }

    public function test_growth_handles_zero_negative_baseline_and_previous_shift(): void
    {
        $this->assertNull(ReportService::growth('100.00', '0.00'));
        $this->assertSame('150.00', ReportService::growth('50.00', '-100.00'));
        $this->assertSame('-25.00', ReportService::growth('75.00', '100.00'));
        $other = ReportPeriod::comparison($this->criteria(['period' => 'shift', 'scope' => 'day', 'comparison' => 'previous_period']));
        $this->assertSame('2025-12-31', $other['date']);
        $this->assertSame('night', $other['scope']);
    }

    public function test_sales_debt_expenses_and_financing_reconcile_without_double_counting(): void
    {
        $actor = $this->account();
        $token = $this->token($actor);
        $shift = Shift::factory()->create(['created_by' => $actor->id])->refresh();
        $service = Service::factory()->create();
        $staff = StaffMember::factory()->create(['department_id' => $service->department_id]);
        $base = '/shifts/'.$shift->id;
        $change = fn (array $data) => $data + ['version' => $shift->fresh()->version, 'reason' => 'Synthetic transaction'];
        $this->api('POST', $base.'/lines', $change(['service_id' => $service->id, 'quantity' => '4',
            'splits' => ['cash' => '2', 'mtn_momo' => '1', 'airtel_money' => '0', 'airtel_merchant' => '0', 'credit' => '1']]), $token)->assertOk();
        $this->api('PUT', $base.'/roster', $change(['staff_ids' => [$staff->id]]), $token)->assertOk();
        $this->api('POST', $base.'/movements', $change(['kind' => 'debt_recovery', 'channel' => 'cash', 'amount' => '500', 'description' => 'Recovered']), $token)->assertOk();
        $this->api('POST', $base.'/movements', $change(['kind' => 'expense', 'channel' => 'cash', 'amount' => '200', 'description' => 'Supplies']), $token)->assertOk();
        $loan = DirectorLoan::factory()->create()->refresh();
        $entry = fn (string $kind, string $amount) => ['version' => $loan->fresh()->version, 'shift_id' => $shift->id, 'shift_version' => $shift->fresh()->version,
            'kind' => $kind, 'amount' => $amount, 'channel' => 'bank_transfer', 'reference' => 'Synthetic bank', 'reason' => 'Synthetic', 'idempotency_key' => (string) Str::uuid()];
        $this->api('POST', "/director-loans/$loan->id/entries", $entry('loan_received', '1000'), $token)->assertOk();
        $this->api('POST', "/director-loans/$loan->id/entries", $entry('loan_repaid', '250'), $token)->assertOk();
        $this->api('PUT', $base.'/reconciliation', $change(['cash_counted' => '12300', 'banked' => '12000', 'bank_reference' => 'Synthetic']), $token)->assertOk();
        $this->api('POST', $base.'/close', $change([]), $token)->assertOk();
        $report = app(ReportService::class)->create($actor->id, $this->criteria());
        $data = $report->payload;
        $this->assertSame('4000.00', $data['totals']['revenue']);
        $this->assertSame('200.00', $data['totals']['operating_expenses']);
        $this->assertSame('3800.00', $data['totals']['profit_loss']);
        $this->assertSame('500.00', $data['totals']['debt_recovered']);
        $this->assertSame('5500.00', $data['balances']['closing_debt']);
        $this->assertSame('750.00', $data['balances']['loans'][0]['outstanding']);
        $this->assertSame('1000.00', $data['treasury_inflows']['bank_transfer']);
        $this->assertSame('250.00', $data['treasury_outflows']['bank_transfer']);
        $this->assertSame('12000.00', $data['totals']['banked']);
        $this->assertSame('0.00', $data['totals']['cash_variance']);
        $this->assertSame('200.00', $data['unallocated_operating_expenses']);
        $this->assertSame(1, $data['staff'][0]['shifts_worked']);
        $this->assertSame('4000.00', $data['staff'][0]['on_duty_department_revenue']);
        $this->assertSame('4.000', $data['services'][0]['quantity']);
        $this->assertFalse($data['series'][0]['complete']);
        $this->assertNull(app(ReportChart::class)->data($data, 'revenue')['series']['revenue'][0]);
        $unlock = $this->api('POST', $base.'/unlock-requests', ['version' => $shift->fresh()->version, 'category' => 'payment_correction'], $token)->assertCreated()->json('data.id');
        $this->api('POST', "/unlock-requests/$unlock/decision", ['version' => 1, 'decision' => 'approved', 'decision_code' => 'verified_request'],
            $this->token($this->account('system_administrator')))->assertOk();
        $this->assertTrue(app(ReportService::class)->outdated($report));
        $reopened = app(ReportService::class)->refresh($actor->id, $report->id, 'Reopened');
        $this->assertSame('0.00', $reopened->payload['totals']['revenue']);
        $this->assertSame(0, $reopened->payload['closed_shift_count']);
        $this->assertContains('shift_reopened', array_column($reopened->payload['issues'], 'code'));
    }

    public function test_complete_week_has_moving_average_and_department_comparison_uses_snapshots(): void
    {
        $actor = $this->account();
        FinancialOpening::factory()->approved()->create(['business_date' => '2026-01-05']);
        $profile = StaffPayProfile::factory()->create();
        $department = Department::findOrFail($profile->staffMember->department_id);
        $other = Department::factory()->create();
        $this->seed(PayrollRateSeeder::class);
        $payroll = app(PayrollService::class);
        $run = $payroll->create($actor->id, ['month' => '2026-01', 'reason' => 'Synthetic']);
        $run = $payroll->submit($actor->id, $run->id, ['version' => $run->version, 'reason' => 'Review']);
        $payroll->decide($this->account('director')->id, $run->id, ['version' => $run->version, 'decision' => 'approved', 'reason' => 'Approve']);
        for ($day = 5; $day <= 11; $day++) {
            $date = '2026-01-'.str_pad((string) $day, 2, '0', STR_PAD_LEFT);
            $this->closed($actor->id, $date, 'day');
            $this->closed($actor->id, $date, 'night');
        }
        $data = app(ReportService::class)->create($actor->id, $this->criteria(['period' => 'weekly', 'date' => '2026-01-05', 'comparison' => 'departments',
            'department_ids' => [$department->id, $other->id]]))->payload;
        $this->assertFalse($data['provisional']);
        $this->assertNull($data['series'][5]['revenue_moving_average_7']);
        $this->assertSame('0.00', $data['series'][6]['revenue_moving_average_7']);
        $this->assertSame('124193.51', $data['totals']['payroll']);
        $this->assertSame($department->name, $data['comparison']['departments'][0]['name']);
        $this->assertSame('0.00', $data['comparison']['departments'][1]['revenue']);
        $previous = app(ReportService::class)->create($actor->id, $this->criteria(['period' => 'weekly', 'date' => '2026-01-05', 'comparison' => 'previous_period']))->payload;
        $this->assertTrue($previous['provisional']);
        $this->assertNull($previous['comparison']['growth_percent']['revenue']);
    }
}
