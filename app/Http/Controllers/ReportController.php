<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReportRequest;
use App\Http\Resources\ReportResource;
use App\Models\FinancialReport;
use App\Services\ReportExporter;
use App\Services\ReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class ReportController extends Controller
{
    public function __construct(private ReportService $reports, private ReportExporter $exports) {}

    public function index(ReportRequest $request): AnonymousResourceCollection
    {
        return ReportResource::collection(FinancialReport::orderByDesc('id')->paginate($request->integer('per_page', 25)));
    }

    public function store(ReportRequest $request): ReportResource
    {
        return new ReportResource($this->reports->create($request->user()->id, $request->validated()));
    }

    public function show(ReportRequest $request, int $report): ReportResource
    {
        return new ReportResource(FinancialReport::findOrFail($report));
    }

    public function refresh(ReportRequest $request, int $report): ReportResource
    {
        return new ReportResource($this->reports->refresh($request->user()->id, $report, $request->validated('reason')));
    }

    public function export(ReportRequest $request, int $report): JsonResponse
    {
        return response()->json(['data' => $this->exports->create($request->user()->id, $report, $request->validated('format'), $request->validated('reason'))]);
    }

    public function download(ReportRequest $request, int $report, int $export): Response
    {
        return $this->exports->download($report, $export);
    }

    public function chart(ReportRequest $request, int $report, string $chart): Response
    {
        $archive = FinancialReport::findOrFail($report);

        return response($this->exports->chart($archive->payload, $chart), 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff', 'X-Report-Outdated' => $this->reports->outdated($archive) ? 'true' : 'false']);
    }
}
