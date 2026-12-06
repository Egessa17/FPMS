<?php

namespace App\Services;

use App\Exceptions\ShiftException;
use App\Models\Shift;
use App\Models\UnlockRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class CorrectionService
{
    public const CATEGORIES = ['entry_error', 'missing_entry', 'payment_correction', 'reconciliation_correction', 'other'];

    public const DECISIONS = ['verified_request', 'insufficient_information', 'duplicate_request', 'not_authorized'];

    public function __construct(private AuditLogger $audit, private ShiftTotals $totals) {}

    public static function lock(): void
    {
        DB::select('SELECT pg_advisory_xact_lock(7420193)');
    }

    public static function version(int $actual, int $expected): void
    {
        if ($actual !== $expected) {
            throw new ShiftException('STALE_VERSION', 'This record changed. Reload it before retrying.');
        }
    }

    public static function guard(?int $shiftId = null): void
    {
        if (Shift::where('status', 'reopened')->when($shiftId, fn ($q) => $q->where('id', '<>', $shiftId))->exists()) {
            throw new ShiftException('CORRECTION_IN_PROGRESS', 'Finish the reopened shift before making other shift changes.');
        }
    }

    public static function notify(string $role, string $kind, int $id): void
    {
        foreach (User::where('status', 'active')->whereHas('role', fn ($q) => $q->where('name', $role))->pluck('id') as $user) {
            DB::table('workflow_notices')->insert(['user_id' => $user, 'kind' => $kind, 'record_id' => $id, 'created_at' => now()]);
        }
    }

    public function request(int $actor, int $id, array $data): UnlockRequest
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            self::lock();
            $shift = Shift::whereKey($id)->lockForUpdate()->firstOrFail();
            self::version($shift->version, $data['version']);
            if ($shift->status !== 'closed' || UnlockRequest::where('shift_id', $id)->where('status', 'pending')->exists()) {
                throw new ShiftException('UNLOCK_UNAVAILABLE', 'Only a closed shift without a pending request can be requested.');
            }
            $request = UnlockRequest::create(['shift_id' => $id, 'shift_version' => $shift->version, 'shift_revision' => $shift->revision,
                'category' => $data['category'], 'private_note' => $data['private_note'] ?? null, 'requested_by' => $actor])->refresh();
            $this->audit->record($actor, 'unlock.requested', 'unlock_request', (string) $request->id, null, $request->toArray(), $data['category']);
            self::notify('system_administrator', 'unlock.requested', $request->id);

            return $request;
        }, 3);
    }

    public function decide(int $actor, int $id, array $data): UnlockRequest
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            self::lock();
            $request = UnlockRequest::whereKey($id)->lockForUpdate()->firstOrFail();
            self::version($request->version, $data['version']);
            if ($request->status !== 'pending') {
                throw new ShiftException('ALREADY_DECIDED', 'This request has already been decided.');
            }
            $shift = Shift::whereKey($request->shift_id)->lockForUpdate()->firstOrFail();
            if ($data['decision'] === 'approved') {
                self::guard();
                self::version($shift->version, $request->shift_version);
                if ($shift->status !== 'closed' || $shift->revision !== $request->shift_revision) {
                    throw new ShiftException('STALE_SHIFT', 'Request a correction against the current closed shift.');
                }
            }
            $before = $request->toArray();
            $request->fill(['status' => $data['decision'], 'version' => $request->version + 1, 'decided_by' => $actor,
                'decided_at' => now(), 'decision_code' => $data['decision_code']])->save();
            if ($data['decision'] === 'approved') {
                $shift->fill(['status' => 'reopened', 'version' => $shift->version + 1, 'unlock_request_id' => $id])->save();
            }
            $this->audit->record($actor, 'unlock.'.$data['decision'], 'unlock_request', (string) $id, $before, $request->toArray(), $data['decision_code']);
            self::notify('administrator', 'unlock.'.$data['decision'], $id);

            return $request;
        }, 3);
    }

    public function snapshot(Shift $shift, int $actor, string $reason, ?int $source = null): void
    {
        $snapshot = ['shift' => $shift->toArray()];
        $snapshot['treasury_entries'] = DB::table('treasury_entries')->where('shift_id', $shift->id)->orderBy('id')->pluck('id')->map(fn ($id) => TreasuryService::receipt($id))->all();
        foreach (['lines' => 'shift_lines', 'staff' => 'shift_staff', 'movements' => 'shift_movements'] as $key => $table) {
            $snapshot[$key] = DB::table($table)->where('shift_id', $shift->id)->orderBy('id')->get()->all();
        }
        DB::table('shift_revisions')->insert(['shift_id' => $shift->id, 'revision' => $shift->revision,
            'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'source_shift_id' => $source,
            'created_by' => $actor, 'reason' => $reason, 'created_at' => now()]);
    }

    public function afterClose(Shift $shift, int $actor, string $reason): void
    {
        $this->snapshot($shift, $actor, $reason);
        if (! $shift->unlock_request_id) {
            return;
        }
        $request = UnlockRequest::whereKey($shift->unlock_request_id)->lockForUpdate()->firstOrFail();
        if ($request->status !== 'approved') {
            throw new ShiftException('UNLOCK_REQUIRED', 'An approved correction is required.');
        }
        $cash = $shift->closed_totals['cash_retained'];
        $debt = $shift->closed_totals['debt_after'];
        foreach (Shift::where('order_key', '>', $shift->order_key)->orderBy('order_key')->lockForUpdate()->get() as $later) {
            $before = $later->toArray();
            $changed = bccomp($later->opening_cash, $cash, 2) !== 0 || bccomp($later->opening_debt, $debt, 2) !== 0;
            if ($changed) {
                $later->fill(['opening_cash' => $cash, 'opening_debt' => $debt, 'version' => $later->version + 1,
                    'review_required' => true, 'balance_source_request_id' => $request->id]);
                $totals = $this->totals->calculate($later, true);
                if (bccomp($totals['debt_after'], '0', 2) < 0) {
                    throw new ShiftException('CASCADE_DEBT_NEGATIVE', 'This correction would make a later shift debt balance negative. Resolve the later recovery first.');
                }
                if ($later->status === 'closed') {
                    $later->revision++;
                    $totals['provisional'] = true;
                    $later->closed_totals = $totals;
                    self::post($later, $totals);
                    $later->save();
                    $this->snapshot($later, $actor, 'Carried balances recalculated: '.$reason, $shift->id);
                } else {
                    $later->variance_reason = null;
                    $later->save();
                }
                $this->audit->record($actor, 'shift.balances_recalculated', 'shift', (string) $later->id, $before, $later->toArray(), $reason);
                self::notify('administrator', 'shift.review_required', $later->id);
            }
            if ($later->status === 'closed') {
                $cash = $later->closed_totals['cash_retained'];
                $debt = $later->closed_totals['debt_after'];
            }
        }
        $request->fill(['status' => 'completed', 'version' => $request->version + 1])->save();
        $this->audit->record($actor, 'unlock.completed', 'unlock_request', (string) $request->id, null, ['shift_id' => $shift->id, 'revision' => $shift->revision], $reason);
        self::notify('director', 'shift.corrected', $shift->id);
    }

    public static function post(Shift $shift, array $totals): void
    {
        DB::table('shift_postings')->insert(['shift_id' => $shift->id, 'revision' => $shift->revision,
            'cash_after' => $totals['cash_retained'], 'debt_after' => $totals['debt_after'], 'credit_given' => $totals['credit_given'],
            'debt_recovered' => $totals['total_debt_recovered'], 'posted_at' => now()]);
    }

    public function review(int $actor, int $id, array $data): Shift
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            self::lock();
            self::guard();
            $shift = Shift::whereKey($id)->lockForUpdate()->firstOrFail();
            self::version($shift->version, $data['version']);
            if ($shift->status !== 'closed' || ! $shift->review_required) {
                throw new ShiftException('REVIEW_UNAVAILABLE', 'This closed shift does not require a balance review.');
            }
            DB::table('shift_reviews')->insert(['shift_id' => $id, 'revision' => $shift->revision, 'reviewed_by' => $actor,
                'reason' => $data['reason'], 'created_at' => now()]);
            $shift->fill(['review_required' => false, 'version' => $shift->version + 1])->save();
            $this->audit->record($actor, 'shift.reviewed', 'shift', (string) $id, null, ['revision' => $shift->revision], $data['reason']);

            return $shift;
        }, 3);
    }
}
