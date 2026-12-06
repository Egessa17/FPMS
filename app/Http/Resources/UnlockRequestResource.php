<?php

namespace App\Http\Resources;

use App\Models\Shift;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UnlockRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $shift = Shift::findOrFail($this->shift_id);
        $data = ['id' => $this->id, 'shift_id' => $this->shift_id, 'business_date' => $shift->business_date, 'period' => $shift->period,
            'shift_revision' => $this->shift_revision, 'category' => $this->category, 'status' => $this->status, 'version' => $this->version,
            'requested_by' => $this->requested_by, 'decided_by' => $this->decided_by, 'decision_code' => $this->decision_code,
            'decided_at' => $this->decided_at?->toIso8601String(), 'created_at' => $this->created_at?->toIso8601String()];
        if ($request->user()->can('shifts.view')) {
            $data['private_note'] = $this->private_note;
        }

        return $data;
    }
}
