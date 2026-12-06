<?php

namespace App\Http\Resources;

use App\Models\SupplierInvoice;
use App\Services\PurchasingService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;

class SupplierInvoiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return DB::transaction(function () {
            $record = SupplierInvoice::whereKey($this->id)->sharedLock()->firstOrFail();

            return $record->toArray() + ['paid_total' => PurchasingService::paid('invoice_id', $record->id),
                'attachments' => DB::table('invoice_attachments')->where('invoice_id', $record->id)->orderBy('id')
                    ->get(['id', 'mime', 'byte_size', 'sha256', 'uploaded_by', 'created_at'])];
        });
    }
}
