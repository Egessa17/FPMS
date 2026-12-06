<?php

namespace Tests\Feature;

use App\Models\Shift;
use App\Services\ShiftService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\AccessFixtures;
use Tests\TestCase;

class CorrectionTest extends TestCase
{
    use AccessFixtures, RefreshDatabase;

    private function closed(): array
    {
        $admin = $this->account();
        $shift = Shift::factory()->create(['created_by' => $admin->id])->refresh();
        $service = app(ShiftService::class);
        $service->reconcile($admin->id, $shift->id, ['version' => 1, 'cash_counted' => '10000', 'banked' => '0', 'reason' => 'Synthetic count']);
        $shift = $service->close($admin->id, $shift->id, ['version' => 2, 'reason' => 'Synthetic close']);

        return [$shift, $admin, $this->token($admin), $this->token($this->account('system_administrator'))];
    }

    private function reopen(Shift $shift, string $admin, string $system): int
    {
        $id = $this->api('POST', "/shifts/$shift->id/unlock-requests", ['version' => $shift->fresh()->version,
            'category' => 'entry_error', 'private_note' => 'Private amount UGX 987654'], $admin)->assertCreated()->json('data.id');
        $this->api('POST', "/unlock-requests/$id/decision", ['version' => 1, 'decision' => 'approved', 'decision_code' => 'verified_request'], $system)
            ->assertOk()->assertJsonMissingPath('data.private_note');

        return $id;
    }

    public function test_historical_correction_preserves_versions_recalculates_balances_and_requires_review(): void
    {
        [$first,$admin,$token,$system] = $this->closed();
        $service = app(ShiftService::class);
        $later = $service->open($admin->id, ['business_date' => '2026-01-01', 'period' => 'night']);
        $service->reconcile($admin->id, $later->id, ['version' => 1, 'cash_counted' => '10000', 'banked' => '0', 'reason' => 'Synthetic count']);
        $service->close($admin->id, $later->id, ['version' => 2, 'reason' => 'Synthetic close']);
        $draft = $service->open($admin->id, ['business_date' => '2026-01-02', 'period' => 'day']);
        $original = DB::table('shift_revisions')->where('shift_id', $first->id)->value('snapshot');
        $request = $this->reopen($first, $token, $system);
        $this->api('GET', "/shifts/$later->id", [], $token)->assertJsonPath('data.totals.provisional', true);
        $this->api('POST', "/shifts/$draft->id/movements", ['version' => 1, 'reason' => 'Blocked', 'kind' => 'expense', 'channel' => 'cash', 'amount' => '10', 'description' => 'Synthetic'], $token)
            ->assertConflict()->assertJsonPath('error.code', 'CORRECTION_IN_PROGRESS');
        $service->movement($admin->id, $first->id, ['version' => $first->fresh()->version, 'reason' => 'Missed recovery',
            'kind' => 'debt_recovery', 'channel' => 'cash', 'amount' => '100', 'description' => 'Synthetic recovery']);
        $service->reconcile($admin->id, $first->id, ['version' => $first->fresh()->version, 'cash_counted' => '10100', 'banked' => '0', 'reason' => 'Correct count']);
        $this->api('POST', "/shifts/$first->id/close", ['version' => $first->fresh()->version, 'reason' => 'Reclose corrected shift'], $token)->assertOk()->assertJsonPath('data.revision', 2);
        $this->assertSame($original, DB::table('shift_revisions')->where('shift_id', $first->id)->where('revision', 1)->value('snapshot'));
        $this->api('GET', "/shifts/$later->id", [], $token)->assertOk()->assertJsonPath('data.revision', 2)
            ->assertJsonPath('data.review_required', true)->assertJsonPath('data.totals.opening_cash', '10100.00')
            ->assertJsonPath('data.totals.cash_variance', '-100.00')->assertJsonPath('data.totals.debt_after', '4900.00');
        $this->api('GET', "/shifts/$draft->id", [], $token)->assertJsonPath('data.totals.opening_cash', '10000.00')->assertJsonPath('data.totals.opening_debt', '4900.00');
        $this->assertDatabaseHas('unlock_requests', ['id' => $request, 'status' => 'completed']);
        $this->assertDatabaseCount('shift_postings', 4);
        $this->api('POST', "/shifts/$later->id/review", ['version' => $later->fresh()->version, 'reason' => 'Reviewed changed variance'], $token)
            ->assertOk()->assertJsonPath('data.totals.provisional', false)->assertJsonPath('data.review_required', false);
        $this->api('GET', "/shifts/$first->id/revisions/1", [], $token)->assertOk()->assertJsonPath('data.snapshot.shift.closed_totals.cash_retained', '10000.00');
        $this->api('GET', "/shifts/$first->id/revisions", [], $token)->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_system_administrator_sees_only_safe_unlock_metadata_and_cannot_view_finances(): void
    {
        [$shift,,$token,$system] = $this->closed();
        $id = $this->reopen($shift, $token, $system);
        foreach (["/unlock-requests/$id", '/unlock-requests'] as $path) {
            $response = $this->api('GET', $path, [], $system)->assertOk();
            $this->assertStringNotContainsString('987654', $response->getContent());
            $this->assertStringNotContainsString('opening_cash', $response->getContent());
        }
        foreach (["/shifts/$shift->id", "/shifts/$shift->id/revisions", '/requisitions', '/invoices'] as $path) {
            $this->api('GET', $path, [], $system)->assertForbidden();
        }
        $this->api('GET', "/unlock-requests/$id", [], $token)->assertJsonPath('data.private_note', 'Private amount UGX 987654');
        $this->assertStringNotContainsString('987654', DB::table('unlock_requests')->where('id', $id)->value('private_note'));
        $this->api('GET', '/workflow-notices', [], $system)->assertOk()->assertJsonPath('data.0.kind', 'unlock.requested');
        $this->api('POST', "/unlock-requests/$id/decision", ['version' => 2, 'decision' => 'approved', 'decision_code' => 'verified_request'], $token)->assertForbidden();
    }

    public function test_negative_downstream_debt_rolls_back_reclose_and_keeps_approved_correction_open(): void
    {
        [$first,$admin,$token,$system] = $this->closed();
        $service = app(ShiftService::class);
        $later = $service->open($admin->id, ['business_date' => '2026-01-01', 'period' => 'night']);
        $service->movement($admin->id, $later->id, ['version' => 1, 'reason' => 'Synthetic recovery', 'kind' => 'debt_recovery', 'channel' => 'mtn_momo', 'amount' => '5000', 'description' => 'Synthetic']);
        $service->reconcile($admin->id, $later->id, ['version' => 2, 'cash_counted' => '10000', 'banked' => '0', 'reason' => 'Count']);
        $service->close($admin->id, $later->id, ['version' => 3, 'reason' => 'Close']);
        $id = $this->reopen($first, $token, $system);
        $service->movement($admin->id, $first->id, ['version' => $first->fresh()->version, 'reason' => 'Synthetic recovery', 'kind' => 'debt_recovery', 'channel' => 'mtn_momo', 'amount' => '100', 'description' => 'Synthetic']);
        $this->api('POST', "/shifts/$first->id/close", ['version' => $first->fresh()->version, 'reason' => 'Invalid carry'], $token)
            ->assertConflict()->assertJsonPath('error.code', 'CASCADE_DEBT_NEGATIVE');
        $this->assertDatabaseHas('shifts', ['id' => $first->id, 'status' => 'reopened', 'revision' => 1]);
        $this->assertDatabaseHas('unlock_requests', ['id' => $id, 'status' => 'approved']);
        $this->assertDatabaseCount('shift_postings', 2);
        $this->assertDatabaseCount('shift_revisions', 2);
    }

    public function test_rejected_unlock_can_be_requested_again_and_stale_decisions_are_rejected(): void
    {
        [$shift,,$token,$system] = $this->closed();
        $payload = ['version' => $shift->version, 'category' => 'entry_error', 'private_note' => 'Synthetic'];
        $this->api('POST', "/shifts/$shift->id/unlock-requests", array_replace($payload, ['category' => 'Cash 12345']), $token)->assertUnprocessable();
        $id = $this->api('POST', "/shifts/$shift->id/unlock-requests", $payload, $token)->assertCreated()->json('data.id');
        $this->api('POST', "/shifts/$shift->id/unlock-requests", $payload, $token)->assertConflict();
        $this->api('POST', "/unlock-requests/$id/decision", ['version' => 1, 'decision' => 'rejected', 'decision_code' => 'insufficient_information'], $system)->assertOk();
        $this->api('POST', "/unlock-requests/$id/decision", ['version' => 1, 'decision' => 'approved', 'decision_code' => 'verified_request'], $system)->assertConflict();
        $this->assertSame('closed', $shift->fresh()->status);
        $this->api('POST', "/shifts/$shift->id/unlock-requests", $payload, $token)->assertCreated();
    }

    public function test_old_revision_cannot_be_modified_in_database(): void
    {
        [$shift] = $this->closed();
        $this->expectException(QueryException::class);
        DB::table('shift_revisions')->where('shift_id', $shift->id)->update(['reason' => 'Tampered']);
    }
}
