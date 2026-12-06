<?php

namespace Tests\Feature;

use App\Models\DirectorLoan;
use App\Models\FinancialOpening;
use App\Models\Requisition;
use App\Models\Shift;
use App\Models\StaffPayProfile;
use App\Services\PayrollService;
use App\Services\ReportService;
use App\Services\TreasuryService;
use Database\Seeders\PayrollRateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\AccessFixtures;
use Tests\TestCase;

class WorkflowConcurrencyTest extends TestCase
{
    use AccessFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.connections.pgsql.database') !== 'pfms_test' || config('database.connections.pgsql.host') !== 'test-db') {
            throw new \LogicException('Concurrency tests require the isolated test database.');
        }
        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
        RefreshDatabaseState::$migrated = false;
    }

    protected function tearDown(): void
    {
        DB::select('SELECT pg_advisory_unlock_all()');
        $this->artisan('migrate:fresh', ['--force' => true]);
        RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    private function race(array $calls): array
    {
        $script = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $call = json_decode($argv[1], true);
        try {
            $result = app($call['service'] ?? App\Services\PurchasingService::class)->{$call['method']}(...$call['arguments']);
            echo json_encode(['ok' => true, 'id' => is_array($result) ? $result['id'] : $result->id]);
        } catch (App\Exceptions\ShiftException $e) {
            echo json_encode(['ok' => false, 'conflict' => true]);
        } catch (Throwable $e) {
            fwrite(STDERR, get_class($e).': '.$e->getMessage());
            exit(1);
        }
        PHP;
        $environment = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_HOST' => 'test-db',
            'DB_PORT' => '5432', 'DB_DATABASE' => 'pfms_test', 'DB_USERNAME' => 'pfms_test',
            'DB_PASSWORD' => 'synthetic-local-test-password', 'DB_SSLMODE' => 'disable', 'DB_URL' => '',
            'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'];
        DB::select('SELECT pg_advisory_lock(7420193)');
        $processes = [];
        try {
            foreach ($calls as $call) {
                $process = new Process([PHP_BINARY, '-r', $script, json_encode($call)], base_path(), $environment, null, 30);
                $process->start();
                $processes[] = $process;
            }
        } finally {
            DB::select('SELECT pg_advisory_unlock(7420193)');
        }
        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $results[] = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        }

        return $results;
    }

    public function test_concurrent_report_refresh_preserves_one_successor_revision(): void
    {
        $actor = $this->account();
        $report = app(ReportService::class)->create($actor->id, ['period' => 'daily', 'date' => '2026-01-01', 'scope' => 'daily', 'reason' => 'Synthetic archive']);
        FinancialOpening::factory()->approved()->create();
        $call = ['service' => ReportService::class, 'method' => 'refresh', 'arguments' => [$actor->id, $report->id, 'Sources changed']];
        $results = $this->race([$call, $call]);
        $this->assertSame(1, count(array_filter($results, fn ($result) => $result['ok'])));
        $this->assertDatabaseCount('financial_reports', 2);
        $this->assertDatabaseHas('financial_reports', ['family_id' => $report->family_id, 'revision' => 2, 'parent_id' => $report->id]);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'report.refreshed')->count());
    }

    public function test_competing_directors_produce_exactly_one_decision(): void
    {
        $first = $this->account('director');
        $second = $this->account('director');
        $record = Requisition::factory()->create()->refresh();
        $results = $this->race([
            ['method' => 'decide', 'arguments' => [$first->id, $record->id, ['version' => 1, 'decision' => 'approved', 'reason' => 'Synthetic decision']]],
            ['method' => 'decide', 'arguments' => [$second->id, $record->id, ['version' => 1, 'decision' => 'rejected', 'reason' => 'Synthetic decision']]],
        ]);
        $this->assertSame(1, count(array_filter($results, fn ($r) => $r['ok'])));
        $this->assertSame(2, $record->fresh()->version);
        $this->assertSame(1, DB::table('audit_logs')->where('subject_type', 'requisition')->where('subject_id', (string) $record->id)->count());
    }

    public function test_competing_payroll_approvals_create_exactly_one_expense(): void
    {
        $admin = $this->account();
        $first = $this->account('director');
        $second = $this->account('director');
        $this->seed(PayrollRateSeeder::class);
        StaffPayProfile::factory()->create();
        $service = app(PayrollService::class);
        $run = $service->create($admin->id, ['month' => '2026-09', 'reason' => 'Synthetic payroll']);
        $service->submit($admin->id, $run->id, ['version' => 1, 'reason' => 'Review']);
        $decision = ['version' => 2, 'decision' => 'approved', 'reason' => 'Verified'];
        $results = $this->race([
            ['service' => PayrollService::class, 'method' => 'decide', 'arguments' => [$first->id, $run->id, $decision]],
            ['service' => PayrollService::class, 'method' => 'decide', 'arguments' => [$second->id, $run->id, $decision]],
        ]);
        $this->assertSame(1, count(array_filter($results, fn ($r) => $r['ok'])));
        $this->assertDatabaseCount('payroll_expenses', 1);
        $this->assertSame('550000.00', DB::table('payroll_expenses')->value('amount'));
        $this->assertSame('approved', $run->fresh()->status);
    }

    public function test_competing_loan_repayments_cannot_exceed_the_balance(): void
    {
        $admin = $this->account();
        $loan = DirectorLoan::factory()->create(['opening_principal' => '1000'])->refresh();
        $shift = Shift::factory()->create()->refresh();
        $data = ['version' => 1, 'loan_id' => $loan->id, 'shift_id' => $shift->id, 'shift_version' => 1,
            'amount' => '600', 'channel' => 'cash', 'reference' => 'Synthetic', 'reason' => 'Repayment', 'idempotency_key' => (string) Str::uuid()];
        $results = $this->race([
            ['service' => TreasuryService::class, 'method' => 'entry', 'arguments' => [$admin->id, 'loan_repaid', $data]],
            ['service' => TreasuryService::class, 'method' => 'entry', 'arguments' => [$admin->id, 'loan_repaid', array_replace($data, ['idempotency_key' => (string) Str::uuid()])]],
        ]);
        $this->assertSame(1, count(array_filter($results, fn ($r) => $r['ok'])));
        $this->assertDatabaseCount('treasury_entries', 1);
        $this->assertSame('400.00', TreasuryService::loanBalance($loan->fresh()));
    }

    public function test_competing_payments_cannot_overpay_and_duplicate_retries_share_receipt(): void
    {
        $admin = $this->account();
        $record = Requisition::factory()->approved()->create()->refresh();
        $shift = Shift::factory()->create()->refresh();
        $data = ['version' => 1, 'shift_id' => $shift->id, 'shift_version' => 1, 'amount' => '600', 'channel' => 'cash',
            'reason' => 'Synthetic payment', 'idempotency_key' => (string) Str::uuid()];
        $results = $this->race([
            ['method' => 'pay', 'arguments' => [$admin->id, $record->id, $data]],
            ['method' => 'pay', 'arguments' => [$admin->id, $record->id, array_replace($data, ['idempotency_key' => (string) Str::uuid()])]],
        ]);
        $this->assertSame(1, count(array_filter($results, fn ($r) => $r['ok'])));
        $this->assertDatabaseCount('requisition_payments', 1);
        $data = array_replace($data, ['version' => $record->fresh()->version, 'shift_version' => $shift->fresh()->version, 'amount' => '400', 'idempotency_key' => (string) Str::uuid()]);
        $call = ['method' => 'pay', 'arguments' => [$admin->id, $record->id, $data]];
        $results = $this->race([$call, $call]);
        $this->assertTrue($results[0]['ok']);
        $this->assertSame($results[0]['id'], $results[1]['id']);
        $this->assertDatabaseCount('requisition_payments', 2);
        $this->assertDatabaseCount('shift_movements', 2);
        $this->assertSame('1000.00', DB::table('requisition_payments')->sum('amount'));
    }
}
