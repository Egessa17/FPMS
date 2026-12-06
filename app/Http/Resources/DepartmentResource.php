<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DepartmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'code' => $this->code, 'name' => $this->name,
            'operation_mode' => $this->code === 'PHARMACY' ? 'independent' : 'shift',
            'day_shift' => $this->day_shift, 'night_shift' => $this->night_shift,
            'operating_hours' => $this->code === 'PHARMACY' ? ['opens' => '08:00', 'closes' => '24:00', 'timezone' => 'Africa/Kampala'] : null,
            'is_active' => $this->is_active, 'version' => $this->version,
            'deactivated_at' => $this->deactivated_at?->toIso8601String(), 'deactivation_reason' => $this->deactivation_reason,
            'created_at' => $this->created_at?->toIso8601String(), 'updated_at' => $this->updated_at?->toIso8601String()];
    }
}
