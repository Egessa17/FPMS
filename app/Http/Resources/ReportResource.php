<?php

namespace App\Http\Resources;

use App\Models\FinancialReport;
use App\Services\CorrectionService;
use App\Services\ReportService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;

class ReportResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return DB::transaction(function () use ($request) {
            CorrectionService::lock();

            return ['id' => $this->id, 'family_id' => $this->family_id, 'revision' => $this->revision, 'parent_id' => $this->parent_id,
                'criteria' => $this->criteria, 'period_start' => $this->period_start, 'period_end' => $this->period_end, 'scope' => $this->scope,
                'generated_by' => $this->generated_by, 'created_at' => $this->created_at, 'outdated' => app(ReportService::class)->outdated($this->resource),
                'latest_revision_id' => FinancialReport::where('family_id', $this->family_id)->orderByDesc('revision')->value('id'),
                'payload' => $this->when(! $request->routeIs('reports.index'), fn () => $this->payload)];
        });
    }
}
