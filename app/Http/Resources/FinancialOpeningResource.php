<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FinancialOpeningResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'business_date' => $this->business_date, 'cash' => $this->cash, 'debt' => $this->debt,
            'status' => $this->status, 'version' => $this->version, 'reason' => $this->reason, 'submitted_by' => $this->submitted_by,
            'decided_by' => $this->decided_by, 'decision_reason' => $this->decision_reason, 'decided_at' => $this->decided_at?->toIso8601String()];
    }
}
