<?php

namespace App\Http\Controllers;

use App\Exceptions\AccessException;
use App\Http\Requests\OperationsRequest;
use App\Services\AuditLogger;
use App\Services\OperationsMonitor;
use App\Services\OperationsService;
use Carbon\CarbonImmutable;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class OperationsController extends Controller
{
    public function __construct(private OperationsService $operations, private OperationsMonitor $monitor, private AuditLogger $audit) {}

    private function range(OperationsRequest $request): array
    {
        return [CarbonImmutable::parse($request->validated('from'), 'Africa/Kampala')->startOfDay()->utc()->format('Y-m-d H:i:s.u'),
            CarbonImmutable::parse($request->validated('to'), 'Africa/Kampala')->endOfDay()->utc()->format('Y-m-d H:i:s.u')];
    }

    public function health(OperationsRequest $request): JsonResponse
    {
        $sample = DB::table('health_samples')->orderByDesc('id')->first();

        return response()->json(['data' => ['latest_sample' => $sample ? json_decode($sample->metrics, true) : null,
            'scheduler_heartbeat' => Cache::get('operations.scheduler_heartbeat'), 'worker_heartbeat' => Cache::get('operations.worker_heartbeat'),
            'open_incidents' => DB::table('security_incidents')->where('status', 'open')->count(),
            'configuration_findings' => $this->monitor->configurationFindings()]]);
    }

    public function diagnostics(OperationsRequest $request): JsonResponse
    {
        $result = $this->monitor->sample();
        DB::transaction(fn () => $this->audit->record($request->user()->id, 'operations.diagnostics', 'system', null, null, ['database_ok' => $result['database_ok']]));

        return response()->json(['data' => $result]);
    }

    public function logs(OperationsRequest $request): JsonResponse
    {
        [$from,$to] = $this->range($request);
        $page = $this->operations->logs($request->validated('type'), $from, $to)->orderByDesc('created_at')->orderByDesc('id')->paginate($request->integer('per_page', 25));
        $page->getCollection()->transform(fn ($row) => $this->operations->safeRow($row));

        return response()->json($page);
    }

    public function incidents(OperationsRequest $request): JsonResponse
    {
        $page = DB::table('security_incidents')->when($request->has('status'), fn ($q) => $q->where('status', $request->validated('status')))
            ->orderByDesc('last_seen_at')->paginate($request->integer('per_page', 25));
        $page->getCollection()->transform(fn ($row) => $this->operations->safeRow($row));

        return response()->json($page);
    }

    public function close(OperationsRequest $request, int $incident): JsonResponse
    {
        return response()->json(['data' => $this->operations->safeRow($this->operations->closeIncident($request->user()->id, $incident, $request->validated()))]);
    }

    public function blocks(OperationsRequest $request): JsonResponse
    {
        return response()->json(DB::table('blocked_addresses')->select(['id', 'ip_masked', 'created_at', 'expires_at', 'revoked_at'])->orderByDesc('id')->paginate($request->integer('per_page', 25)));
    }

    public function block(OperationsRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->operations->block($request->user()->id, $request->validated(), $request->ip())], 201);
    }

    public function unblock(OperationsRequest $request, int $block): Response
    {
        $this->operations->unblock($request->user()->id, $block, $request->validated('reason'));

        return response()->noContent();
    }

    public function scans(OperationsRequest $request): JsonResponse
    {
        $page = DB::table('security_scans')->orderByDesc('id')->paginate($request->integer('per_page', 25));
        $page->getCollection()->transform(function ($row) {
            $row->findings = json_decode($row->findings, true);

            return $row;
        });

        return response()->json($page);
    }

    public function backups(OperationsRequest $request): JsonResponse
    {
        return response()->json(DB::table('backup_runs')->select(['id', 'status', 'byte_size', 'created_at', 'completed_at', 'verified_at', 'verification_status', 'expired_at'])
            ->orderByDesc('created_at')->paginate($request->integer('per_page', 25)));
    }

    public function client(OperationsRequest $request): Response
    {
        DB::table('operational_events')->insert(['category' => 'error', 'code' => 'client_'.$request->validated('code'),
            'actor_id' => $request->user()->id, 'ip_token' => $this->operations->ipToken($request->ip()), 'ip_masked' => $this->operations->maskIp($request->ip()),
            'route' => 'frontend.'.$request->validated('component'), 'method' => 'POST', 'http_status' => 0, 'duration_ms' => 0, 'created_at' => now()]);
        $this->operations->incident('client_error', 'warning', $request->validated('component'));

        return response()->noContent();
    }

    public function pdf(OperationsRequest $request): Response
    {
        [$from,$to] = $this->range($request);
        $type = $request->validated('type');
        if ($type === 'vulnerability') {
            $rows = DB::table('security_scans')->whereBetween('created_at', [$from, $to])->orderBy('id')->limit(1001)->get(['id', 'status', 'findings', 'created_at'])
                ->map(fn ($row) => ['id' => $row->id, 'status' => $row->status, 'findings' => json_decode($row->findings, true), 'created_at' => $row->created_at])->all();
        } else {
            $rows = $this->operations->logs($type, $from, $to)->orderBy('created_at')->orderBy('id')->limit(1001)->get()->map(fn ($row) => $this->operations->safeRow($row))->all();
        }
        if (count($rows) > 1000) {
            throw new AccessException('EXPORT_TOO_LARGE', 'Select a smaller log date range.', 422);
        }
        $html = '<!doctype html><html><meta charset="utf-8"><style>@font-face{font-family:ReportSans;src:url("/usr/share/fonts/truetype/liberation2/LiberationSans-Regular.ttf")}body{font-family:Arial,ReportSans,sans-serif;font-size:10px}table{width:100%;border-collapse:collapse}td{border:1px solid #ccc;padding:5px;word-wrap:break-word}tr{page-break-inside:avoid}</style><body><h1>PFMS technical logs</h1><p>'.e($type).' | '.e($request->validated('from')).' to '.e($request->validated('to')).' | Africa/Kampala</p><p>Masked technical metadata only. Financial audit payloads are excluded.</p>';
        foreach ($rows as $row) {
            $html .= '<table>';
            foreach ($row as $key => $value) {
                $html .= '<tr><td>'.e($key).'</td><td>'.e(is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : (string) $value).'</td></tr>';
            }
            $html .= '</table><br>';
        }
        $html .= $rows === [] ? '<p>No matching records.</p>' : '';
        $options = new Options(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false]);
        $options->setChroot(['/usr/share/fonts/truetype/liberation2']);
        $options->setFontDir(storage_path('framework/cache'));
        $options->setFontCache(storage_path('framework/cache'));
        $pdf = new Dompdf($options);
        $pdf->loadHtml($html.'</body></html>');
        $pdf->setPaper('A4');
        $pdf->render();
        $bytes = $pdf->output();
        unset($pdf);
        gc_collect_cycles();
        DB::transaction(fn () => $this->audit->record($request->user()->id, 'operations.logs_exported', 'technical_logs', null, null,
            ['type' => $type, 'from' => $request->validated('from'), 'to' => $request->validated('to'), 'records' => count($rows)]));

        return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="pfms-'.$type.'-logs.pdf"', 'Cache-Control' => 'no-store']);
    }
}
