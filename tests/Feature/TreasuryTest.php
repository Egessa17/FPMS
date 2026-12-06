<?php

namespace Tests\Feature;

use App\Models\DirectorLoan;
use App\Models\Shift;
use App\Models\StaffMember;
use App\Services\ShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\AccessFixtures;
use Tests\TestCase;

class TreasuryTest extends TestCase
{
    use AccessFixtures, RefreshDatabase;

    private function movement(Shift $shift, DirectorLoan $loan, string $kind, string $amount): array
    {
        return ['version' => $loan->fresh()->version, 'shift_id' => $shift->id, 'shift_version' => $shift->fresh()->version,
            'kind' => $kind, 'amount' => $amount, 'channel' => 'cash', 'reference' => 'Synthetic financing', 'reason' => 'Synthetic movement', 'idempotency_key' => (string) Str::uuid()];
    }

    public function test_opening_loan_needs_another_director_and_does_not_inflate_cash(): void
    {
        $token = $this->token($this->account());
        $owner = $this->account('director');
        $other = $this->token($this->account('director'));
        $id = $this->api('POST', '/director-loans', ['director_id' => $owner->id, 'description' => 'Opening principal', 'opening_date' => '2026-01-01', 'opening_principal' => '1000', 'reason' => 'Historical opening'], $token)->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        $decision = ['version' => 1, 'decision' => 'approved', 'reason' => 'Verified opening'];
        $this->api('POST', "/director-loans/$id/decision", $decision, $this->token($owner))->assertForbidden();
        $this->api('POST', "/director-loans/$id/decision", $decision, $other)->assertOk()->assertJsonPath('data.outstanding', '1000.00');
        $this->api('POST', "/director-loans/$id/decision", $decision, $other)->assertConflict();
        $this->assertDatabaseCount('treasury_entries', 0);
        $shift = Shift::factory()->create()->refresh();
        $loan = DirectorLoan::findOrFail($id);
        $this->api('POST', "/director-loans/$id/entries", $this->movement($shift, $loan, 'loan_repaid', '400'), $token)->assertOk();
        $this->api('GET', "/director-loans/$id", [], $token)->assertJsonPath('data.outstanding', '600.00');
        $this->api('GET', "/shifts/$shift->id", [], $token)->assertJsonPath('data.totals.expected_cash', '9600.00')->assertJsonPath('data.totals.total_expenses', '0.00');
    }

    public function test_receipts_repayments_and_duplicate_protection_preserve_principal_and_operating_totals(): void
    {
        $token = $this->token($this->account());
        $loan = DirectorLoan::factory()->create()->refresh();
        $shift = Shift::factory()->create()->refresh();
        $receipt = $this->movement($shift, $loan, 'loan_received', '1000');
        $id = $this->api('POST', "/director-loans/$loan->id/entries", $receipt, $token)->assertOk()->json('data.id');
        $this->api('POST', "/director-loans/$loan->id/entries", $receipt, $token)->assertOk()->assertJsonPath('data.id', $id);
        $this->api('POST', "/director-loans/$loan->id/entries", array_replace($receipt, ['amount' => '1001']), $token)->assertConflict();
        $this->api('GET', "/shifts/$shift->id", [], $token)->assertJsonPath('data.totals.gross', '0.00')->assertJsonPath('data.totals.expected_cash', '11000.00');
        $repayment = $this->api('POST', "/director-loans/$loan->id/entries", $this->movement($shift, $loan, 'loan_repaid', '500'), $token)->assertOk()->json('data.id');
        $this->api('POST', "/director-loans/$loan->id/entries", $this->movement($shift, $loan, 'loan_repaid', '501'), $token)->assertUnprocessable()->assertJsonPath('error.code', 'EXCESS_LOAN_REPAYMENT');
        $this->api('POST', "/treasury-entries/$id/void", ['shift_version' => $shift->fresh()->version, 'reason' => 'Invalid receipt correction'], $token)->assertUnprocessable();
        $this->assertDatabaseCount('treasury_voids', 0);
        $this->api('POST', "/treasury-entries/$repayment/void", ['shift_version' => $shift->fresh()->version, 'reason' => 'Mistaken repayment entry'], $token)->assertOk();
        $this->api('GET', "/director-loans/$loan->id", [], $token)->assertJsonPath('data.outstanding', '1000.00');
        $this->assertDatabaseCount('treasury_entries', 2);
    }

    public function test_closed_financing_entry_requires_unlock_and_reclose_recalculates_cash(): void
    {
        $admin = $this->account();
        $token = $this->token($admin);
        $loan = DirectorLoan::factory()->create()->refresh();
        $shift = Shift::factory()->create()->refresh();
        $id = $this->api('POST', "/director-loans/$loan->id/entries", $this->movement($shift, $loan, 'loan_received', '1000'), $token)->assertOk()->json('data.id');
        $service = app(ShiftService::class);
        $service->reconcile($admin->id, $shift->id, ['version' => 2, 'cash_counted' => '11000', 'banked' => '0', 'reason' => 'Count']);
        $service->close($admin->id, $shift->id, ['version' => 3, 'reason' => 'Close']);
        $this->api('POST', "/treasury-entries/$id/void", ['shift_version' => 4, 'reason' => 'Correct receipt'], $token)->assertConflict();
        $unlock = $this->api('POST', "/shifts/$shift->id/unlock-requests", ['version' => 4, 'category' => 'payment_correction'], $token)->assertCreated()->json('data.id');
        $this->api('POST', "/unlock-requests/$unlock/decision", ['version' => 1, 'decision' => 'approved', 'decision_code' => 'verified_request'], $this->token($this->account('system_administrator')))->assertOk();
        $this->api('POST', "/treasury-entries/$id/void", ['shift_version' => 5, 'reason' => 'Mistaken receipt'], $token)->assertOk();
        $service->reconcile($admin->id, $shift->id, ['version' => 6, 'cash_counted' => '10000', 'banked' => '0', 'reason' => 'Correct count']);
        $this->api('POST', "/shifts/$shift->id/close", ['version' => 7, 'reason' => 'Reclose'], $token)->assertOk()->assertJsonPath('data.totals.cash_retained', '10000.00');
        $old = json_decode(DB::table('shift_revisions')->where('shift_id', $shift->id)->where('revision', 1)->value('snapshot'), true);
        $this->assertNull($old['treasury_entries'][0]['void']);
        $this->assertDatabaseCount('shift_postings', 2);
    }

    public function test_advances_change_cash_without_becoming_operating_expenses_and_can_be_voided_if_unused(): void
    {
        $token = $this->token($this->account());
        $staff = StaffMember::factory()->create();
        $shift = Shift::factory()->create()->refresh();
        $data = ['shift_id' => $shift->id, 'shift_version' => 1, 'amount' => '500', 'channel' => 'cash', 'reference' => 'SYN-ADV', 'reason' => 'Advance', 'idempotency_key' => (string) Str::uuid()];
        $id = $this->api('POST', "/staff/$staff->id/advances", $data, $token)->assertOk()->json('data.id');
        $this->api('GET', "/staff/$staff->id/advances", [], $token)->assertJsonPath('data.available', '500.00');
        $this->api('GET', "/shifts/$shift->id", [], $token)->assertJsonPath('data.totals.expected_cash', '9500.00')->assertJsonPath('data.totals.total_expenses', '0.00');
        $this->api('POST', "/treasury-entries/$id/void", ['shift_version' => 2, 'reason' => 'Mistaken advance'], $token)->assertOk();
        $this->api('GET', "/staff/$staff->id/advances", [], $token)->assertJsonPath('data.outstanding', '0.00');
    }

    public function test_director_cannot_enter_loan_movements_and_technical_admin_cannot_view_them(): void
    {
        $director = $this->token($this->account('director'));
        $system = $this->token($this->account('system_administrator'));
        $loan = DirectorLoan::factory()->create()->refresh();
        $shift = Shift::factory()->create()->refresh();
        $this->api('POST', "/director-loans/$loan->id/entries", $this->movement($shift, $loan, 'loan_received', '1000'), $director)->assertForbidden();
        $this->api('GET', "/director-loans/$loan->id", [], $system)->assertForbidden();
        $this->api('GET', "/director-loans/$loan->id", [], $director)->assertOk();
        $this->assertDatabaseCount('treasury_entries', 0);
    }
}
