<?php

namespace Tests\Feature;

use App\Models\FinancialOpening;
use App\Models\FinancialReport;
use App\Services\ReportExporter;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\AccessFixtures;
use Tests\TestCase;

class ReportExportTest extends TestCase
{
    use AccessFixtures,RefreshDatabase;

    public function test_pdf_xlsx_and_chart_exports_are_real_private_and_safe(): void
    {
        Storage::fake('reports');
        $actor = $this->account();
        $token = $this->token($actor);
        $report = FinancialReport::factory()->make(['generated_by' => $actor->id]);
        $payload = $report->payload;
        $payload['services'] = [['service_id' => 1, 'name' => '=HYPERLINK("https://example.invalid")<script>bad</script>', 'revenue' => '9999999999999999.99']];
        $report->payload = $payload;
        $report->save();
        $base = "/reports/$report->id";
        $exporter = app(ReportExporter::class);
        $html = $exporter->html($report, false);
        $this->assertStringNotContainsString('<script>bad</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;bad&lt;/script&gt;', $html);
        $pdf = $this->api('POST', $base.'/exports', ['format' => 'pdf', 'reason' => 'Synthetic PDF'], $token)->assertOk()->json('data');
        $download = $this->api('GET', $base.'/exports/'.$pdf['id'], [], $token)->assertOk()->assertHeader('content-type', 'application/pdf')->assertHeader('X-Report-Outdated', 'false');
        $bytes = $download->getContent();
        $this->assertStringStartsWith('%PDF-', $bytes);
        $this->assertStringContainsString('%%EOF', $bytes);
        $this->assertSame(hash('sha256', $bytes), $pdf['sha256']);
        $this->assertArrayNotHasKey('path', $pdf);
        $row = DB::table('report_exports')->find($pdf['id']);
        $this->assertStringNotContainsString('%PDF-', Storage::disk('reports')->get($row->path));
        $this->api('POST', $base.'/exports', ['format' => 'pdf', 'reason' => 'Same export'], $token)->assertJsonPath('data.id', $pdf['id']);
        $xlsx = $this->api('POST', $base.'/exports', ['format' => 'xlsx', 'reason' => 'Synthetic Excel'], $token)->assertOk()->json('data');
        $download = $this->api('GET', $base.'/exports/'.$xlsx['id'], [], $token)->assertOk();
        $path = Storage::disk('reports')->path('synthetic-test.xlsx');
        file_put_contents($path, $download->getContent());
        try {
            $book = IOFactory::load($path);
            $cell = $book->getSheetByName('Services')->getCell('B2');
            $this->assertSame(DataType::TYPE_STRING, $cell->getDataType());
            $this->assertSame('=HYPERLINK("https://example.invalid")<script>bad</script>', $cell->getValue());
            $this->assertSame('9999999999999999.99', $book->getSheetByName('Services')->getCell('C2')->getValue());
            $this->assertSame('Arial', $book->getDefaultStyle()->getFont()->getName());
            $this->assertCount(5, $book->getSheetByName('Charts')->getDrawingCollection());
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
        $png = $this->api('GET', $base.'/charts/revenue', [], $token)->assertOk()->assertHeader('content-type', 'image/png')->getContent();
        $this->assertSame([1200, 620], array_slice(getimagesizefromstring($png), 0, 2));
        $this->assertDatabaseHas('audit_logs', ['action' => 'report.exported', 'subject_id' => (string) $report->id]);
        $this->assertDatabaseCount('report_exports', 2);
    }

    public function test_export_downloads_require_financial_access_and_match_the_archive(): void
    {
        Storage::fake('reports');
        $actor = $this->account();
        $report = FinancialReport::factory()->create(['generated_by' => $actor->id]);
        $export = app(ReportExporter::class)->create($actor->id, $report->id, 'pdf', 'Synthetic');
        $path = "/reports/$report->id/exports/".$export['id'];
        $this->api('GET', $path, [])->assertUnauthorized();
        $technical = $this->token($this->account('system_administrator'));
        $this->api('GET', $path, [], $technical)->assertForbidden();
        $this->api('GET', "/reports/$report->id/charts/revenue", [], $technical)->assertForbidden();
        $token = $this->token($actor);
        $other = FinancialReport::factory()->create();
        $this->api('GET', "/reports/$other->id/exports/".$export['id'], [], $token)->assertNotFound();
        $this->api('POST', "/reports/$report->id/exports", ['format' => 'html', 'reason' => 'Invalid'], $token)->assertUnprocessable();
        $this->api('GET', "/reports/$report->id/charts/invalid", [], $token)->assertNotFound();
    }

    public function test_annual_pdf_handles_a_full_year_of_missing_shift_details(): void
    {
        Storage::fake('reports');
        $this->travelTo(now()->setDate(2026, 12, 31));
        $actor = $this->account();
        FinancialOpening::factory()->approved()->create();
        $report = app(ReportService::class)->create($actor->id, ['period' => 'annual', 'date' => '2026-01-01', 'scope' => 'daily', 'reason' => 'Annual coverage']);
        $this->assertCount(365, $report->payload['series']);
        $this->assertCount(742, $report->payload['issues']);
        $export = app(ReportExporter::class)->create($actor->id, $report->id, 'pdf', 'Annual preview');
        $bytes = app(ReportExporter::class)->download($report->id, $export['id'])->getContent();
        $this->assertStringStartsWith('%PDF-', $bytes);
        $this->assertStringContainsString('%%EOF', $bytes);
    }

    public function test_stale_exports_are_labelled_and_original_bytes_are_preserved(): void
    {
        Storage::fake('reports');
        $actor = $this->account();
        $token = $this->token($actor);
        $report = app(ReportService::class)->create($actor->id, ['period' => 'daily', 'date' => '2026-01-01', 'scope' => 'daily', 'reason' => 'Synthetic']);
        $exporter = app(ReportExporter::class);
        $original = $exporter->create($actor->id, $report->id, 'pdf', 'Original');
        FinancialOpening::factory()->approved()->create();
        $stale = $exporter->create($actor->id, $report->id, 'pdf', 'Old snapshot warning');
        $this->assertNotSame($original['id'], $stale['id']);
        $this->assertTrue($stale['outdated_at_export']);
        $this->assertStringContainsString('OUTDATED', $exporter->html($report, true));
        $bytes = $this->api('GET', "/reports/$report->id/exports/".$original['id'], [], $token)->assertOk()->assertHeader('X-Report-Outdated', 'true')->getContent();
        $this->assertSame($original['sha256'], hash('sha256', $bytes));
        $this->assertDatabaseCount('report_exports', 2);
    }
}
