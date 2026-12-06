<?php

namespace App\Http\Resources;

use App\Models\Requisition;
use App\Services\PurchasingService;
use App\Services\ShiftTotals;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;

class RequisitionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return DB::transaction(function () {
            $record = Requisition::whereKey($this->id)->sharedLock()->firstOrFail();
            $paid = PurchasingService::paid('requisition_id', $record->id);

            return $record->toArray() + ['paid_total' => $paid, 'remaining' => ShiftTotals::subtract($record->amount, $paid),
                'payment_status' => bccomp($paid, '0', 2) === 0 ? 'unpaid' : (bccomp($paid, $record->amount, 2) === 0 ? 'paid' : 'partially_paid'),
                'payments' => DB::table('requisition_payments')->where('requisition_id', $record->id)->orderBy('id')->pluck('id')
                    ->map(fn ($id) => PurchasingService::receipt($id))->all()];
        });
    }
}
