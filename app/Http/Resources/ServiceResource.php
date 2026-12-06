<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ServiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'department_id' => $this->department_id,
            'department' => new DepartmentResource($this->whenLoaded('department')),
            'code' => $this->code, 'name' => $this->name,
            'unit' => $this->unit, 'category' => $this->category, 'source_product_code' => $this->source_product_code,
            'current_price' => $this->latestPrice?->amount, 'price_id' => $this->latestPrice?->id,
            'price_effective_at' => $this->latestPrice?->effective_at?->toIso8601String(),
            'is_active' => $this->is_active, 'version' => $this->version,
            'deactivated_at' => $this->deactivated_at?->toIso8601String(), 'deactivation_reason' => $this->deactivation_reason,
            'created_at' => $this->created_at?->toIso8601String(), 'updated_at' => $this->updated_at?->toIso8601String()];
    }
}
