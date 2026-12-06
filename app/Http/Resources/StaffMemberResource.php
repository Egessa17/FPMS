<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StaffMemberResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'staff_number' => $this->staff_number,
            'name' => $this->name, 'role' => $this->role, 'department_id' => $this->department_id,
            'department' => new DepartmentResource($this->whenLoaded('department')),
            'is_active' => $this->is_active, 'version' => $this->version,
            'deactivated_at' => $this->deactivated_at?->toIso8601String(), 'deactivation_reason' => $this->deactivation_reason,
            'created_at' => $this->created_at?->toIso8601String(), 'updated_at' => $this->updated_at?->toIso8601String()];
    }
}
