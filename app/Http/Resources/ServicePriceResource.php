<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ServicePriceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'service_id' => $this->service_id, 'amount' => $this->amount,
            'service_version' => $this->service_version, 'effective_at' => $this->effective_at->toIso8601String(),
            'created_by' => $this->created_by, 'reason' => $this->reason];
    }
}
