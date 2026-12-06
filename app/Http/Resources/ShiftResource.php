<?php

namespace App\Http\Resources;

use App\Models\Shift;
use App\Services\ShiftTotals;
use App\Services\TreasuryService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;

class ShiftResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return DB::transaction(function () use ($request) {
            $snapshot = Shift::whereKey($this->id)->sharedLock()->firstOrFail();
            $this->resource->setRawAttributes($snapshot->getAttributes(), true);

            return $this->snapshot($request);
        });
    }

    private function snapshot(Request $request): array
    {
        $lines = DB::table('shift_lines')->where('shift_id', $this->id)->orderBy('id')->get()->map(function ($row) {
            $value = (array) $row;
            $value['splits'] = json_decode($row->splits, true);
            $value['amounts'] = json_decode($row->amounts, true);

            return $value;
        })->all();

        return ['id' => $this->id, 'business_date' => $this->business_date, 'period' => $this->period, 'status' => $this->status, 'version' => $this->version,
            'revision' => $this->revision, 'review_required' => $this->review_required,
            'bank_reference' => $this->bank_reference, 'variance_reason' => $this->variance_reason,
            'created_by' => $this->created_by, 'closed_by' => $this->closed_by, 'closed_at' => $this->closed_at?->toIso8601String(),
            'lines' => $lines, 'staff' => DB::table('shift_staff')->where('shift_id', $this->id)->orderBy('id')->get(),
            'movements' => DB::table('shift_movements')->where('shift_id', $this->id)->orderBy('id')->get(),
            'treasury_entries' => DB::table('treasury_entries')->where('shift_id', $this->id)->orderBy('id')->pluck('id')->map(fn ($id) => TreasuryService::receipt($id)),
            'totals' => app(ShiftTotals::class)->calculate($this->resource)];
    }
}
