<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Requisition;
use App\Models\Shift;
use App\Models\SupplierInvoice;
use App\Services\ShiftService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\AccessFixtures;
use Tests\TestCase;

class PurchasingTest extends TestCase
{
    use AccessFixtures, RefreshDatabase;

    private function payment(Requisition $record, Shift $shift, array $extra = []): array
    {
        return $extra + ['version' => $record->fresh()->version, 'shift_id' => $shift->id, 'shift_version' => $shift->fresh()->version,
            'amount' => '400', 'channel' => 'cash', 'reason' => 'Synthetic instalment', 'idempotency_key' => (string) Str::uuid()];
    }

    public function test_requisition_requires_director_decision_and_summary_uses_kampala_day(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-01-01T22:30:00Z'));
        $admin = $this->account();
        $token = $this->token($admin);
        $director = $this->token($this->account('director'));
        $other = $this->token($this->account('director'));
        $department = Department::factory()->create();
        $payload = ['department_id' => $department->id, 'item' => 'Synthetic supplies', 'requester_name' => 'Synthetic Nurse', 'amount' => '1000', 'reason' => 'Restock'];
        $id = $this->api('POST', '/requisitions', $payload, $token)->assertCreated()->assertJsonPath('data.paid_total', '0.00')->json('data.id');
        $decision = ['version' => 1, 'decision' => 'approved', 'reason' => 'Verified'];
        $this->api('POST', "/requisitions/$id/decision", $decision, $token)->assertForbidden();
        $this->api('POST', "/requisitions/$id/decision", $decision, $director)->assertOk()->assertJsonPath('data.status', 'approved');
        $this->api('POST', "/requisitions/$id/decision", array_replace($decision, ['decision' => 'rejected']), $other)->assertConflict();
        $this->api('GET', '/requisitions/decision-summary?date=2026-01-02', [], $director)->assertOk()->assertJsonPath('data.approved.amount', '1000.00')->assertJsonPath('data.approved.count', 1);
        $this->api('GET', '/requisitions/decision-summary?date=2026-01-01', [], $director)->assertJsonPath('data.approved.count', 0);
        $this->api('GET', '/workflow-notices', [], $director)->assertOk()->assertJsonPath('data.0.kind', 'requisition.submitted');
        $this->assertDatabaseHas('audit_logs', ['action' => 'requisition.approved', 'subject_id' => (string) $id]);
        Carbon::setTestNow();
    }

    public function test_partial_payments_are_capped_and_retries_create_exactly_one_expense(): void
    {
        $token = $this->token($this->account());
        $record = Requisition::factory()->approved()->create()->refresh();
        $shift = Shift::factory()->create()->refresh();
        $data = $this->payment($record, $shift);
        $url = "/requisitions/$record->id/payments";
        $id = $this->api('POST', $url, $data, $token)->assertOk()->json('data.id');
        $this->api('POST', $url, $data, $token)->assertOk()->assertJsonPath('data.id', $id);
        $this->api('POST', $url, array_replace($data, ['amount' => '401']), $token)->assertConflict()->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');
        $this->assertDatabaseCount('requisition_payments', 1);
        $this->assertDatabaseCount('shift_movements', 1);
        $this->api('GET', "/requisitions/$record->id", [], $token)->assertJsonPath('data.remaining', '600.00')->assertJsonPath('data.payment_status', 'partially_paid');
        $this->api('POST', $url, $this->payment($record, $shift, ['amount' => '601']), $token)->assertUnprocessable()->assertJsonPath('error.code', 'EXCESS_PAYMENT');
        $this->api('POST', $url, $this->payment($record, $shift, ['amount' => '600', 'channel' => 'mtn_momo']), $token)->assertOk();
        $this->api('GET', "/requisitions/$record->id", [], $token)->assertJsonPath('data.remaining', '0.00')->assertJsonPath('data.payment_status', 'paid');
        $this->api('GET', "/shifts/$shift->id", [], $token)->assertJsonPath('data.totals.total_expenses', '1000.00')
            ->assertJsonPath('data.totals.expenses.cash', '400.00')->assertJsonPath('data.totals.expenses.mtn_momo', '600.00');
    }

    public function test_pending_and_rejected_requests_cannot_be_paid_and_direct_expenses_still_work(): void
    {
        $token = $this->token($this->account());
        $record = Requisition::factory()->create()->refresh();
        $shift = Shift::factory()->create()->refresh();
        $this->api('POST', "/requisitions/$record->id/payments", $this->payment($record, $shift), $token)->assertConflict()->assertJsonPath('error.code', 'APPROVAL_REQUIRED');
        $record->update(['status' => 'rejected']);
        $this->api('POST', "/requisitions/$record->id/payments", $this->payment($record, $shift), $token)->assertConflict();
        $this->api('POST', "/shifts/$shift->id/movements", ['version' => 1, 'kind' => 'expense', 'channel' => 'cash', 'amount' => '10', 'description' => 'Ordinary expense', 'reason' => 'Synthetic'], $token)->assertOk();
        $this->assertDatabaseCount('requisition_payments', 0);
    }

    public function test_linked_expense_requires_audited_void_and_closed_shift_requires_unlock(): void
    {
        $admin = $this->account();
        $token = $this->token($admin);
        $record = Requisition::factory()->approved()->create()->refresh();
        $shift = Shift::factory()->create()->refresh();
        $id = $this->api('POST', "/requisitions/$record->id/payments", $this->payment($record, $shift), $token)->json('data.id');
        $movement = DB::table('shift_movements')->where('payment_id', $id)->value('id');
        $this->api('DELETE', "/shifts/$shift->id/movements/$movement", ['version' => $shift->fresh()->version, 'reason' => 'Wrong route'], $token)->assertConflict()->assertJsonPath('error.code', 'PAYMENT_VOID_REQUIRED');
        $service = app(ShiftService::class);
        $service->reconcile($admin->id, $shift->id, ['version' => $shift->fresh()->version, 'cash_counted' => '9600', 'banked' => '0', 'reason' => 'Count']);
        $service->close($admin->id, $shift->id, ['version' => $shift->fresh()->version, 'reason' => 'Close']);
        $void = fn () => ['version' => $record->fresh()->version, 'shift_version' => $shift->fresh()->version, 'reason' => 'Correct duplicate entry, no refund'];
        $this->api('POST', "/requisitions/$record->id/payments/$id/void", $void(), $token)->assertConflict()->assertJsonPath('error.code', 'SHIFT_CLOSED');
        $unlock = $this->api('POST', "/shifts/$shift->id/unlock-requests", ['version' => $shift->fresh()->version, 'category' => 'payment_correction'], $token)->json('data.id');
        $this->api('POST', "/unlock-requests/$unlock/decision", ['version' => 1, 'decision' => 'approved', 'decision_code' => 'verified_request'], $this->token($this->account('system_administrator')))->assertOk();
        $this->api('POST', "/requisitions/$record->id/payments/$id/void", $void(), $token)->assertOk()->assertJsonPath('data.void.payment_id', $id);
        $this->api('POST', "/requisitions/$record->id/payments/$id/void", $void(), $token)->assertConflict();
        $this->api('GET', "/requisitions/$record->id", [], $token)->assertJsonPath('data.paid_total', '0.00');
        $this->assertDatabaseCount('requisition_payments', 1);
        $this->assertDatabaseCount('shift_movements', 0);
        $service->reconcile($admin->id, $shift->id, ['version' => $shift->fresh()->version, 'cash_counted' => '10000', 'banked' => '0', 'reason' => 'Correct count']);
        $this->api('POST', "/shifts/$shift->id/close", ['version' => $shift->fresh()->version, 'reason' => 'Reclose'], $token)->assertOk()->assertJsonPath('data.totals.total_expenses', '0.00');
        $this->assertDatabaseCount('shift_postings', 2);
    }

    public function test_invoice_details_edit_before_payment_and_caps_and_association_are_enforced(): void
    {
        $token = $this->token($this->account());
        $record = Requisition::factory()->approved()->create()->refresh();
        $shift = Shift::factory()->create()->refresh();
        $data = ['supplier_name' => 'Synthetic Supplier', 'invoice_number' => 'SYN-1', 'invoice_date' => '2026-01-01',
            'total' => '500', 'requisition_id' => $record->id, 'reason' => 'Synthetic invoice'];
        $id = $this->api('POST', '/invoices', $data, $token)->assertCreated()->json('data.id');
        $this->api('POST', '/invoices', array_replace($data, ['supplier_name' => 'synthetic supplier']), $token)->assertConflict();
        $this->api('PATCH', "/invoices/$id", $data + ['version' => 1], $token)->assertOk()->assertJsonPath('data.version', 2);
        $other = SupplierInvoice::factory()->create();
        $this->api('POST', "/requisitions/$record->id/payments", $this->payment($record, $shift, ['invoice_id' => $other->id]), $token)->assertUnprocessable()->assertJsonPath('error.code', 'INVOICE_MISMATCH');
        $this->api('POST', "/requisitions/$record->id/payments", $this->payment($record, $shift, ['invoice_id' => $id, 'amount' => '501']), $token)->assertUnprocessable()->assertJsonPath('error.code', 'EXCESS_INVOICE_PAYMENT');
        $this->api('POST', "/requisitions/$record->id/payments", $this->payment($record, $shift, ['invoice_id' => $id]), $token)->assertOk();
        $this->api('PATCH', "/invoices/$id", $data + ['version' => 2], $token)->assertConflict()->assertJsonPath('error.code', 'INVOICE_LOCKED');
        $this->api('GET', "/invoices/$id", [], $token)->assertJsonPath('data.paid_total', '400.00');
    }

    public function test_private_attachments_are_encrypted_scoped_and_role_protected(): void
    {
        Storage::fake('invoices');
        $token = $this->token($this->account());
        $director = $this->token($this->account('director'));
        $system = $this->token($this->account('system_administrator'));
        $invoice = SupplierInvoice::factory()->create()->refresh();
        $pdf = "%PDF-1.4\nSynthetic private invoice\n%%EOF";
        $upload = fn () => UploadedFile::fake()->createWithContent('invoice.pdf', $pdf);
        $response = $this->api('POST', "/invoices/$invoice->id/attachments", ['version' => 1, 'reason' => 'Evidence', 'file' => $upload()], $token)->assertOk();
        $id = $response->json('data.attachments.0.id');
        $response->assertJsonMissingPath('data.attachments.0.path');
        $row = DB::table('invoice_attachments')->where('id', $id)->first();
        $this->assertStringNotContainsString('Synthetic private', Storage::disk('invoices')->get($row->path));
        $this->api('GET', "/invoices/$invoice->id/attachments/$id", [], $director)->assertOk()->assertContent($pdf)->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->api('GET', "/invoices/$invoice->id/attachments/$id", [], $system)->assertForbidden();
        $other = SupplierInvoice::factory()->create();
        $this->api('GET', "/invoices/$other->id/attachments/$id", [], $token)->assertNotFound();
        $this->api('POST', "/invoices/$invoice->id/attachments", ['version' => 1, 'reason' => 'Stale', 'file' => $upload()], $token)->assertConflict();
        $this->assertCount(1, Storage::disk('invoices')->allFiles());
        $this->api('POST', "/invoices/$invoice->id/attachments", ['version' => 2, 'reason' => 'Unsafe type', 'file' => UploadedFile::fake()->createWithContent('x.svg', '<svg/>')], $token)->assertUnprocessable();
        $this->api('POST', "/invoices/$invoice->id/attachments", ['version' => 2, 'reason' => 'No write access', 'file' => $upload()], $director)->assertForbidden();
    }

    public function test_technical_admin_and_director_cannot_pay_and_unknown_fields_are_rejected(): void
    {
        $record = Requisition::factory()->approved()->create()->refresh();
        $shift = Shift::factory()->create()->refresh();
        foreach (['system_administrator', 'director'] as $role) {
            $this->api('POST', "/requisitions/$record->id/payments", $this->payment($record, $shift), $this->token($this->account($role)))->assertForbidden();
        }
        $this->api('POST', "/requisitions/$record->id/payments", $this->payment($record, $shift, ['paid_by' => 999]), $this->token($this->account()))->assertUnprocessable();
        $this->api('GET', '/requisitions')->assertUnauthorized();
        $this->assertDatabaseCount('requisition_payments', 0);
    }

    public function test_payment_history_cannot_be_deleted_directly(): void
    {
        $token = $this->token($this->account());
        $record = Requisition::factory()->approved()->create()->refresh();
        $shift = Shift::factory()->create()->refresh();
        $this->api('POST', "/requisitions/$record->id/payments", $this->payment($record, $shift), $token)->assertOk();
        $this->expectException(QueryException::class);
        DB::table('requisition_payments')->delete();
    }
}
