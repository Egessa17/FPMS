<?php

namespace Tests\Feature;

use App\Models\PayrollRun;
use App\Models\Shift;
use App\Models\StaffMember;
use App\Models\StaffPayProfile;
use App\Services\PayrollCalculator;
use App\Services\PayrollService;
use App\Services\TreasuryService;
use Database\Seeders\PayrollRateSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AccessFixtures;
use Tests\TestCase;

class PayrollTest extends TestCase
{
    use AccessFixtures, RefreshDatabase;

    public static function rates(): array
    {
        return [
            ['2026-07-01', 'resident', 'primary', '335000.00', '0.00'],
            ['2026-07-01', 'resident', 'primary', '410000.00', '15000.00'],
            ['2026-07-01', 'resident', 'primary', '485000.00', '33750.00'],
            ['2026-07-01', 'resident', 'primary', '500000.00', '38250.00'],
            ['2026-07-01', 'resident', 'primary', '10000000.00', '2888250.00'],
            ['2026-07-01', 'resident', 'primary', '10000001.00', '2888250.40'],
            ['2025-07-01', 'resident', 'primary', '235000.00', '0.00'],
            ['2025-07-01', 'resident', 'primary', '335000.00', '10000.00'],
            ['2025-07-01', 'resident', 'primary', '410000.00', '25000.00'],
            ['2025-07-01', 'resident', 'primary', '500000.00', '52000.00'],
            ['2026-07-01', 'non_resident', 'primary', '500000.00', '75500.00'],
            ['2026-07-01', 'resident', 'secondary', '500000.00', '150000.00'],
        ];
    }

    #[DataProvider('rates')]
    public function test_paye_uses_verified_bands_and_tax_status(string $date, string $residency, string $mode, string $gross, string $paye): void
    {
        $rules = collect(config('payroll.rate_sets'))->firstWhere('effective_from', $date)['rules'];
        $result = app(PayrollCalculator::class)->calculate(['monthly_salary' => $gross, 'tax_residency' => $residency, 'tax_mode' => $mode, 'nssf_eligible' => true],
            ['allowance' => '0', 'advance_recovery' => '0', 'medical_deduction' => '0', 'local_service_tax' => '0'], $rules);
        $this->assertSame($paye, $result['paye']);
    }

    private function prepared(): array
    {
        $admin = $this->account();
        $token = $this->token($admin);
        $director = $this->token($this->account('director'));
        $this->seed(PayrollRateSeeder::class);
        $profile = StaffPayProfile::factory()->create()->refresh();
        $id = $this->api('POST', '/payroll', ['month' => '2026-09', 'reason' => 'Synthetic payroll'], $token)->assertCreated()->json('data.id');

        return [PayrollRun::findOrFail($id), $profile, $admin, $token, $director];
    }

    public function test_profile_requires_explicit_eligibility_and_preserves_payroll_snapshot(): void
    {
        $admin = $this->account();
        $token = $this->token($admin);
        $staff = StaffMember::factory()->create();
        $this->seed(PayrollRateSeeder::class);
        $this->api('POST', '/payroll', ['month' => '2026-09', 'reason' => 'Synthetic'], $token)->assertUnprocessable()->assertJsonPath('error.code', 'PAY_PROFILES_REQUIRED');
        $data = ['version' => 0, 'monthly_salary' => '500000', 'tax_residency' => 'resident', 'tax_mode' => 'primary', 'nssf_eligible' => false, 'reason' => 'Setup'];
        $this->api('PUT', "/staff/$staff->id/pay-profile", $data, $token)->assertUnprocessable();
        $data['nssf_reason'] = 'Synthetic eligibility exemption';
        $this->api('PUT', "/staff/$staff->id/pay-profile", $data, $token)->assertOk()->assertJsonPath('data.version', 1);
        $id = $this->api('POST', '/payroll', ['month' => '2026-09', 'reason' => 'Synthetic'], $token)->assertCreated()->json('data.id');
        $this->api('PUT', "/staff/$staff->id/pay-profile", array_replace($data, ['version' => 1, 'monthly_salary' => '600000']), $token)->assertOk();
        $this->api('GET', "/payroll/$id", [], $token)->assertJsonPath('data.lines.0.profile.monthly_salary', '500000.00')->assertJsonPath('data.totals.employer_nssf', '0.00');
        $this->api('PUT', "/staff/$staff->id/pay-profile", $data, $token)->assertConflict();
    }

    public function test_allowance_medical_and_rounding_calculations_are_separate(): void
    {
        [$run,$profile,,$token] = $this->prepared();
        $data = ['version' => 1, 'allowance' => '50000', 'advance_recovery' => '0', 'medical_deduction' => '1000', 'local_service_tax' => '0', 'reason' => 'Daily allowances and medical'];
        $this->api('PUT', "/payroll/$run->id/staff/$profile->staff_member_id", $data, $token)->assertOk()
            ->assertJsonPath('data.totals.gross', '550000.00')->assertJsonPath('data.totals.paye', '53250.00')
            ->assertJsonPath('data.totals.employee_nssf', '27500.00')->assertJsonPath('data.totals.employer_nssf', '55000.00')
            ->assertJsonPath('data.totals.net_pay', '468250.00')->assertJsonPath('data.totals.expense', '605000.00');
        $rules = config('payroll.rate_sets.1.rules');
        $result = app(PayrollCalculator::class)->calculate(['monthly_salary' => '335000.10', 'tax_residency' => 'resident', 'tax_mode' => 'primary', 'nssf_eligible' => true],
            ['allowance' => '0', 'advance_recovery' => '0', 'medical_deduction' => '0', 'local_service_tax' => '0'], $rules);
        $this->assertSame('0.02', $result['paye']);
        $this->assertSame('16750.01', $result['employee_nssf']);
        $this->api('PUT', "/payroll/$run->id/staff/$profile->staff_member_id", array_replace($data, ['version' => 2, 'medical_deduction' => '999999']), $token)->assertUnprocessable()->assertJsonPath('error.code', 'NEGATIVE_NET_PAY');
    }

    public function test_approval_posts_one_expense_and_payments_settle_without_double_counting(): void
    {
        [$run,$profile,$admin,$token,$director] = $this->prepared();
        $this->api('GET', '/payroll-expenses', [], $director)->assertOk()->assertJsonCount(0, 'data');
        $this->api('GET', "/payroll/$run->id/payslips/$profile->staff_member_id", [], $token)->assertConflict();
        $this->api('POST', "/payroll/$run->id/submit", ['version' => 1, 'reason' => 'Review'], $token)->assertOk();
        $this->api('GET', "/payroll/$run->id/payslips/$profile->staff_member_id", [], $director)->assertOk()->assertSee('PREVIEW');
        $decision = ['version' => 2, 'decision' => 'approved', 'reason' => 'Verified'];
        $this->api('POST', "/payroll/$run->id/decision", $decision, $token)->assertForbidden();
        $this->api('POST', "/payroll/$run->id/decision", $decision, $director)->assertOk()->assertJsonPath('data.expense.amount', '550000.00');
        $this->api('POST', "/payroll/$run->id/decision", $decision, $director)->assertConflict();
        $this->api('GET', '/payroll-expenses?month=2026-09', [], $director)->assertJsonCount(1, 'data');
        $this->api('GET', "/payroll/$run->id/payslips/$profile->staff_member_id", [], $token)->assertOk()->assertSee('Approved payslip')->assertSee('Arial');
        $shift = Shift::factory()->create(['opening_cash' => '1000000'])->refresh();
        $payment = ['version' => 3, 'shift_id' => $shift->id, 'shift_version' => 1, 'amount' => '200000', 'kind' => 'payroll_net', 'staff_member_id' => $profile->staff_member_id,
            'channel' => 'cash', 'reference' => 'SYN-001', 'idempotency_key' => (string) Str::uuid(), 'reason' => 'Part payment'];
        $id = $this->api('POST', "/payroll/$run->id/payments", $payment, $token)->assertOk()->json('data.id');
        $this->api('POST', "/payroll/$run->id/payments", $payment, $token)->assertOk()->assertJsonPath('data.id', $id);
        $this->api('POST', "/payroll/$run->id/payments", array_replace($payment, ['amount' => '300000', 'shift_version' => 2, 'idempotency_key' => (string) Str::uuid()]), $token)->assertUnprocessable()->assertJsonPath('error.code', 'EXCESS_PAYROLL_PAYMENT');
        $this->api('GET', "/shifts/$shift->id", [], $token)->assertJsonPath('data.totals.expected_cash', '800000.00')->assertJsonPath('data.totals.total_expenses', '0.00');
        $this->assertDatabaseCount('payroll_expenses', 1);
        $this->assertDatabaseCount('treasury_entries', 1);
    }

    public function test_rejection_preserves_submitted_revision_and_resubmission_uses_new_revision(): void
    {
        [$run,$profile,,$token,$director] = $this->prepared();
        $this->api('POST', "/payroll/$run->id/submit", ['version' => 1, 'reason' => 'Review'], $token)->assertOk();
        $data = ['version' => 2, 'allowance' => '100', 'advance_recovery' => '0', 'medical_deduction' => '0', 'local_service_tax' => '0', 'reason' => 'Edit'];
        $this->api('PUT', "/payroll/$run->id/staff/$profile->staff_member_id", $data, $token)->assertConflict();
        $this->api('POST', "/payroll/$run->id/decision", ['version' => 2, 'decision' => 'rejected', 'reason' => 'Correct allowances'], $director)->assertOk();
        $this->api('PUT', "/payroll/$run->id/staff/$profile->staff_member_id", array_replace($data, ['version' => 3]), $token)->assertOk();
        $this->api('POST', "/payroll/$run->id/submit", ['version' => 4, 'reason' => 'Resubmit'], $token)->assertOk();
        $this->api('GET', "/payroll/$run->id/versions", [], $director)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.snapshot.lines.0.calculation.allowance', '0.00');
        $this->assertDatabaseCount('payroll_expenses', 0);
    }

    public function test_advances_are_reserved_on_submission_and_recovered_only_once_at_approval(): void
    {
        [$run,$profile,$admin,$token,$director] = $this->prepared();
        $shift = Shift::factory()->create(['opening_cash' => '1000000'])->refresh();
        $entry = app(TreasuryService::class)->entry($admin->id, 'advance_disbursed', ['staff_member_id' => $profile->staff_member_id, 'shift_id' => $shift->id, 'shift_version' => 1,
            'amount' => '100000', 'channel' => 'cash', 'reference' => 'SYN-ADV', 'idempotency_key' => (string) Str::uuid(), 'reason' => 'Salary advance']);
        $line = ['version' => 1, 'allowance' => '0', 'advance_recovery' => '60000', 'medical_deduction' => '0', 'local_service_tax' => '0', 'reason' => 'Recover advance'];
        $this->api('PUT', "/payroll/$run->id/staff/$profile->staff_member_id", $line, $token)->assertOk();
        $this->api('POST', "/payroll/$run->id/submit", ['version' => 2, 'reason' => 'Review'], $token)->assertOk();
        $this->api('GET', "/staff/$profile->staff_member_id/advances", [], $token)->assertJsonPath('data.available', '40000.00')->assertJsonPath('data.outstanding', '100000.00');
        $second = $this->api('POST', '/payroll', ['month' => '2026-10', 'reason' => 'Next month'], $token)->assertCreated()->json('data.id');
        $this->api('PUT', "/payroll/$second/staff/$profile->staff_member_id", $line, $token)->assertOk();
        $this->api('POST', "/payroll/$second/submit", ['version' => 2, 'reason' => 'Overallocate'], $token)->assertUnprocessable()->assertJsonPath('error.code', 'EXCESS_ADVANCE_RECOVERY');
        $this->api('POST', "/treasury-entries/{$entry['id']}/void", ['shift_version' => 2, 'reason' => 'Invalid void'], $token)->assertConflict();
        $this->api('POST', "/payroll/$run->id/decision", ['version' => 3, 'decision' => 'approved', 'reason' => 'Verified'], $director)->assertOk();
        $this->api('GET', "/staff/$profile->staff_member_id/advances", [], $token)->assertJsonPath('data.recovered', '60000.00')->assertJsonPath('data.outstanding', '40000.00');
        $this->assertDatabaseCount('advance_recoveries', 1);
    }

    public function test_system_administrator_cannot_access_payroll_profiles_or_payslips(): void
    {
        [$run,$profile,,$token] = $this->prepared();
        $system = $this->token($this->account('system_administrator'));
        foreach (['/payroll', '/payroll-expenses', '/payroll-rates', '/staff-pay-profiles', "/payroll/$run->id", "/payroll/$run->id/payslips/$profile->staff_member_id", "/staff/$profile->staff_member_id/advances", '/director-loans'] as $path) {
            $this->api('GET', $path, [], $system)->assertForbidden();
        }
        $this->api('GET', '/payroll')->assertUnauthorized();
        $this->api('POST', '/payroll', ['month' => '2026-10', 'reason' => 'Synthetic', 'totals' => ['expense' => '1']], $token)->assertUnprocessable();
    }

    public function test_bank_details_are_encrypted_and_excluded_from_payroll_snapshots(): void
    {
        [$run, $profile, , $token] = $this->prepared();
        $this->api('PUT', "/staff/$profile->staff_member_id/pay-profile", ['version' => 1, 'monthly_salary' => '500000',
            'tax_residency' => 'resident', 'tax_mode' => 'primary', 'nssf_eligible' => true,
            'bank_name' => 'Synthetic Bank', 'bank_account' => 'SYNTHETIC-ACCOUNT-001', 'reason' => 'Future payment details'], $token)->assertOk();
        $stored = DB::table('staff_pay_profiles')->where('id', $profile->id)->first();
        $this->assertStringNotContainsString('SYNTHETIC-ACCOUNT', $stored->bank_account);
        $this->assertStringNotContainsString('Synthetic Bank', $stored->bank_name);
        $this->api('GET', "/staff/$profile->staff_member_id/pay-profile", [], $token)->assertJsonPath('data.bank_account', 'SYNTHETIC-ACCOUNT-001');
        $this->api('POST', '/payroll', ['month' => '2026-10', 'reason' => 'New draft'], $token)->assertCreated()
            ->assertJsonMissingPath('data.lines.0.profile.bank_account')->assertJsonMissingPath('data.lines.0.profile.bank_name');
    }

    public function test_optional_bank_payments_and_nssf_remittances_do_not_change_physical_cash(): void
    {
        [$run, $profile, $admin, $token, $director] = $this->prepared();
        $this->api('POST', "/payroll/$run->id/submit", ['version' => 1, 'reason' => 'Submit'], $token)->assertOk();
        $this->api('POST', "/payroll/$run->id/decision", ['version' => 2, 'decision' => 'approved', 'reason' => 'Approve'], $director)->assertOk();
        $shift = Shift::factory()->create()->refresh();
        $payment = ['version' => 3, 'shift_id' => $shift->id, 'shift_version' => 1, 'amount' => '100000',
            'kind' => 'payroll_net', 'staff_member_id' => $profile->staff_member_id, 'channel' => 'bank_transfer',
            'reference' => 'SYN-BANK', 'idempotency_key' => (string) Str::uuid(), 'reason' => 'Optional bank payment'];
        $this->api('POST', "/payroll/$run->id/payments", $payment, $token)->assertOk();
        unset($payment['staff_member_id']);
        $payment = array_replace($payment, ['shift_version' => 2, 'kind' => 'payroll_nssf', 'amount' => '75001', 'idempotency_key' => (string) Str::uuid()]);
        $this->api('POST', "/payroll/$run->id/payments", $payment, $token)->assertUnprocessable()->assertJsonPath('error.code', 'EXCESS_PAYROLL_PAYMENT');
        $this->api('POST', "/payroll/$run->id/payments", array_replace($payment, ['amount' => '75000']), $token)->assertOk();
        $this->api('GET', "/shifts/$shift->id", [], $token)->assertJsonPath('data.totals.expected_cash', '10000.00')
            ->assertJsonPath('data.totals.net_channel_movements.bank_transfer', '-175000.00')->assertJsonPath('data.totals.total_expenses', '0.00');
        $this->assertDatabaseCount('payroll_expenses', 1);
    }

    public function test_approved_payroll_is_immutable_in_the_database(): void
    {
        [$run,,$admin,,$director] = $this->prepared();
        $service = app(PayrollService::class);
        $service->submit($admin->id, $run->id, ['version' => 1, 'reason' => 'Submit']);
        $approver = $this->account('director');
        $service->decide($approver->id, $run->id, ['version' => 2, 'decision' => 'approved', 'reason' => 'Approve']);
        $this->expectException(QueryException::class);
        DB::table('payroll_runs')->where('id', $run->id)->update(['totals' => '{}']);
    }
}
