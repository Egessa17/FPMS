<?php

namespace App\Services;

use App\Models\FinancialReport;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\MemoryDrawing;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Throwable;

final class ReportExporter
{
    public function __construct(private ReportService $reports, private ReportChart $charts, private AuditLogger $audit) {}

    public function chart(array $payload, string $type): string
    {
        return $this->charts->render($payload, $type);
    }

    private function summary(FinancialReport $report, bool $outdated): array
    {
        $payload = $report->payload;

        return ['report_id' => $report->id, 'revision' => $report->revision, 'generated_at' => $payload['generated_at'],
            'period_start' => $report->period_start, 'period_end' => $report->period_end, 'scope' => $report->scope, 'currency' => 'UGX',
            'status' => ($outdated ? 'OUTDATED - refresh for current figures; ' : '').($payload['provisional'] ? 'PROVISIONAL - incomplete sources' : 'Complete at generation'),
            'source_fingerprint' => $report->source_fingerprint] + $payload['totals'];
    }

    private function pairs(array $values): array
    {
        $rows = [];
        foreach ($values as $key => $value) {
            $rows[] = ['measure' => (string) $key, 'value' => is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value];
        }

        return $rows;
    }

    private function sections(FinancialReport $report, bool $outdated): array
    {
        $data = $report->payload;
        $sections = ['Summary' => $this->pairs($this->summary($report, $outdated)), 'Daily' => $data['series'],
            'Departments' => $data['departments'], 'Services' => $data['services'], 'Staff' => $data['staff'], 'Issues' => $data['issues'],
            'Loans' => $data['balances']['loans'], 'Balances' => $this->pairs(array_diff_key($data['balances'], ['loans' => true])),
            'Expense categories' => $this->pairs($data['expense_categories']), 'Revenue channels' => $this->pairs($data['revenue_channels']),
            'Expense channels' => $this->pairs($data['expense_channels']), 'Treasury inflows' => $this->pairs($data['treasury_inflows']),
            'Treasury outflows' => $this->pairs($data['treasury_outflows']), 'Sources' => $data['shift_sources'], 'Policies' => $this->pairs($data['policies'])];
        $comparison = $data['comparison'] ?? null;
        if (isset($comparison['baseline'])) {
            $sections['Comparison'] = $this->pairs(['type' => $comparison['type'], 'baseline_period' => $comparison['baseline']['period']]);
            foreach ($comparison['growth_percent'] as $measure => $growth) {
                $sections['Comparison'][] = ['measure' => $measure, 'selected' => $data['totals'][$measure], 'baseline' => $comparison['baseline']['totals'][$measure], 'growth_percent' => $growth];
            }
            $sections['Comparison issues'] = $comparison['baseline']['issues'];
        } elseif (isset($comparison['day'])) {
            $sections['Comparison'] = [['scope' => 'day'] + $comparison['day']['totals'], ['scope' => 'night'] + $comparison['night']['totals']];
        } elseif (isset($comparison['departments'])) {
            $sections['Comparison'] = $comparison['departments'];
        }

        return $sections;
    }

    private function text(mixed $value): string
    {
        return $value === null ? 'Unavailable' : (is_bool($value) ? ($value ? 'Yes' : 'No') : (is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : (string) $value));
    }

    public function html(FinancialReport $report, bool $outdated): string
    {
        $html = '<!doctype html><html><head><meta charset="utf-8"><style>@font-face{font-family:ReportSans;src:url("/usr/share/fonts/truetype/liberation2/LiberationSans-Regular.ttf")}body{font-family:Arial,ReportSans,sans-serif;font-size:9px;color:#192839}h1{font-size:22px}h2{font-size:14px;margin-top:22px}table{border-collapse:collapse;width:100%;table-layout:fixed}th,td{padding:5px;border:1px solid #dde3e8;overflow-wrap:break-word}th{background:#edf2f5;text-align:left}thead{display:table-header-group}tr{page-break-inside:avoid}.chart{page-break-before:always}.chart img{width:100%}.notice{padding:10px;background:#fff3cd}</style></head><body><h1>Palace Medical Centre</h1><h2>Financial report #'.$report->id.' / revision '.$report->revision.'</h2><p class="notice">'.e($this->summary($report, $outdated)['status']).'</p><p>Exact amounts in UGX. Unapproved payroll and open shifts are excluded. Shared payroll is not deducted from Day/Night operating margins.</p>';
        foreach ($this->sections($report, $outdated) as $title => $rows) {
            $html .= '<h2>'.e($title).'</h2>';
            if ($rows === []) {
                $html .= '<p>No recorded rows.</p>';

                continue;
            }
            $allColumns = array_values(array_unique(array_merge(...array_map('array_keys', $rows))));
            $groups = array_chunk(array_slice($allColumns, 1), 5) ?: [[]];
            foreach ($groups as $group) {
                $columns = [$allColumns[0], ...$group];
                $html .= '<table><thead><tr>';
                foreach ($columns as $column) {
                    $html .= '<th>'.e(str_replace('_', ' ', $column)).'</th>';
                }
                $html .= '</tr></thead><tbody>';
                foreach ($rows as $row) {
                    $html .= '<tr>';
                    foreach ($columns as $column) {
                        $html .= '<td>'.e($this->text($row[$column] ?? null)).'</td>';
                    }
                    $html .= '</tr>';
                }
                $html .= '</tbody></table><br>';
            }
        }
        foreach (ReportChart::TYPES as $type) {
            if ($type === 'comparison' && ! ($report->payload['comparison'] ?? null)) {
                continue;
            }
            $html .= '<div class="chart"><h2>'.e(str_replace('_', ' ', $type)).'</h2><img src="data:image/png;base64,'.base64_encode($this->chart($report->payload, $type)).'"></div>';
        }

        return $html.'</body></html>';
    }

    private function pdf(FinancialReport $report, bool $outdated): string
    {
        $work = Storage::disk('reports')->path('.working');
        if (! is_dir($work)) {
            mkdir($work, 0700, true);
        }
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setChroot(['/usr/share/fonts/truetype/liberation2', $work]);
        $options->setTempDir($work);
        $options->setFontDir($work);
        $options->setFontCache($work);
        $pdf = new Dompdf($options);
        $pdf->loadHtml($this->html($report, $outdated), 'UTF-8');
        $pdf->setPaper('A4', 'landscape');
        $pdf->render();
        $pdf->getCanvas()->page_text(30, 570, 'PFMS archive #'.$report->id.' | Page {PAGE_NUM} of {PAGE_COUNT}', null, 8);

        $bytes = $pdf->output();
        unset($pdf);
        gc_collect_cycles();

        return $bytes;
    }

    private function xlsx(FinancialReport $report, bool $outdated): string
    {
        $book = new Spreadsheet;
        $book->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
        $book->getProperties()->setCreator('PFMS')->setTitle('Financial report #'.$report->id);
        $book->removeSheetByIndex(0);
        foreach ($this->sections($report, $outdated) as $title => $rows) {
            $sheet = $book->createSheet()->setTitle($title);
            $columns = $rows === [] ? ['message'] : array_values(array_unique(array_merge(...array_map('array_keys', $rows))));
            $rows = $rows ?: [['message' => 'No recorded rows']];
            foreach ($columns as $column => $name) {
                $sheet->setCellValueExplicit([$column + 1, 1], str_replace('_', ' ', $name), DataType::TYPE_STRING);
                $sheet->getColumnDimensionByColumn($column + 1)->setWidth($column === 0 ? 35 : 24);
            }
            foreach ($rows as $index => $row) {
                foreach ($columns as $column => $name) {
                    $sheet->setCellValueExplicit([$column + 1, $index + 2], $this->text($row[$name] ?? null), DataType::TYPE_STRING);
                }
            }
            $sheet->freezePane('A2');
            $sheet->getStyle('1:1')->getFont()->setBold(true);
            $sheet->setAutoFilter($sheet->calculateWorksheetDimension());
        }
        $notes = $book->getSheetByName('Policies');
        $notes->setCellValueExplicit('A7', 'Spreadsheet precision', DataType::TYPE_STRING);
        $notes->setCellValueExplicit('B7', 'Amounts are exact decimal text to preserve all digits. Convert selected cells to numbers only within Excel precision limits.', DataType::TYPE_STRING);
        $sheet = $book->createSheet()->setTitle('Charts');
        $index = 0;
        foreach (ReportChart::TYPES as $type) {
            if ($type === 'comparison' && ! ($report->payload['comparison'] ?? null)) {
                continue;
            }
            $drawing = new MemoryDrawing;
            $drawing->setName($type)->setDescription('Archived '.$type.' chart');
            $drawing->setImageResource(imagecreatefromstring($this->chart($report->payload, $type)));
            $drawing->setRenderingFunction(MemoryDrawing::RENDERING_PNG);
            $drawing->setMimeType(MemoryDrawing::MIMETYPE_PNG);
            $drawing->setCoordinates('A'.(1 + $index * 29))->setHeight(400)->setWorksheet($sheet);
            $index++;
        }
        $book->setActiveSheetIndex(0);
        $stream = fopen('php://temp', 'w+b');
        try {
            (new Xlsx($book))->save($stream);
            rewind($stream);

            return stream_get_contents($stream);
        } finally {
            fclose($stream);
            $book->disconnectWorksheets();
            unset($book);
            gc_collect_cycles();
        }
    }

    public function create(int $actor, int $id, string $format, string $reason): array
    {
        abort_unless(in_array($format, ['pdf', 'xlsx'], true), 422);
        $path = null;
        try {
            return DB::transaction(function () use ($actor, $id, $format, $reason, &$path) {
                CorrectionService::lock();
                $report = FinancialReport::findOrFail($id);
                $outdated = $this->reports->outdated($report);
                $existing = DB::table('report_exports')->where('financial_report_id', $id)->where('format', $format)->where('outdated', $outdated)->first();
                if ($existing) {
                    return $this->metadata($existing);
                }
                $bytes = $format === 'pdf' ? $this->pdf($report, $outdated) : $this->xlsx($report, $outdated);
                $path = (string) Str::uuid().'.enc';
                Storage::disk('reports')->put($path, Crypt::encryptString($bytes));
                $export = DB::table('report_exports')->insertGetId(['financial_report_id' => $id, 'format' => $format, 'outdated' => $outdated,
                    'path' => $path, 'byte_size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'created_by' => $actor, 'created_at' => now()]);
                $this->audit->record($actor, 'report.exported', 'financial_report', (string) $id, null, ['export_id' => $export, 'format' => $format, 'outdated' => $outdated], $reason);

                return $this->metadata(DB::table('report_exports')->find($export));
            });
        } catch (Throwable $exception) {
            if ($path !== null) {
                Storage::disk('reports')->delete($path);
            }
            throw $exception;
        }
    }

    private function metadata(object $row): array
    {
        return ['id' => $row->id, 'report_id' => $row->financial_report_id, 'format' => $row->format, 'outdated_at_export' => $row->outdated,
            'byte_size' => $row->byte_size, 'sha256' => $row->sha256, 'created_at' => $row->created_at,
            'download_url' => route('reports.download', ['report' => $row->financial_report_id, 'export' => $row->id])];
    }

    public function download(int $reportId, int $exportId): Response
    {
        return DB::transaction(function () use ($reportId, $exportId) {
            CorrectionService::lock();
            $report = FinancialReport::findOrFail($reportId);
            $export = DB::table('report_exports')->where('id', $exportId)->where('financial_report_id', $reportId)->firstOrFail();
            $bytes = Crypt::decryptString(Storage::disk('reports')->get($export->path));
            abort_unless(hash_equals($export->sha256, hash('sha256', $bytes)), 500, 'Export integrity check failed.');

            return response($bytes, 200, ['Content-Type' => $export->format === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="financial-report-'.$reportId.'-r'.$report->revision.'.'.$export->format.'"',
                'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff', 'X-Report-Outdated' => $this->reports->outdated($report) ? 'true' : 'false']);
        });
    }
}
