<?php

namespace App\Console\Commands;

use App\Models\Department;
use App\Models\Service;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Money;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Throwable;

class ImportPharmacy extends Command
{
    protected $signature = 'pfms:import-pharmacy {file : Reviewed JSON preview} {--apply : Import after explicit review} {--actor= : Active Administrator ID} {--sha256= : Exact reviewed file hash}';

    protected $description = 'Validate or transactionally import reviewed pharmacy products, including inactive records awaiting correction';

    public function handle(): int
    {
        $pdo = null;
        $previousEmulation = null;
        try {
            $path = $this->argument('file');
            if (! is_file($path) || filesize($path) > 5000000) {
                throw new RuntimeException('Preview file missing or larger than 5 MB.');
            }
            $bytes = file_get_contents($path);
            $hash = hash('sha256', $bytes);
            $plan = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
            if (! is_array($plan) || ! in_array($plan['schema_version'] ?? null, [1, 2], true) || ! isset($plan['products']) ||
                ! is_array($plan['products']) || ! array_is_list($plan['products']) ||
                count($plan['products']) < 1 || count($plan['products']) > 10000) {
                throw new RuntimeException('Invalid preview structure.');
            }
            $codes = $names = $sources = [];
            $products = [];
            foreach ($plan['products'] as $index => $row) {
                $rules = ['code' => ['required', 'string', 'max:32', 'regex:/^[A-Z][A-Z0-9_]*$/D'],
                    'name' => ['required', 'string', 'max:160'], 'unit' => ['required', 'string', 'max:40'],
                    'category' => ['required', 'string', 'max:120'], 'source_product_code' => ['required', 'string', 'max:80'],
                    'price' => ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,15})(?:\\.[0-9]{1,2})?$/D'],
                    'is_active' => ['sometimes', 'boolean'], 'review_reason' => ['sometimes', 'nullable', 'string', 'max:1000']];
                if (! is_array($row) || array_diff(array_keys($row), array_keys($rules)) || Validator::make($row, $rules)->fails()) {
                    throw new RuntimeException('Invalid product at preview index '.$index.'.');
                }
                $active = $row['is_active'] ?? true;
                if (! is_bool($active) || ($active && (bccomp($row['price'], '0', 2) <= 0 || ! preg_match('/[\\pL\\pN]/u', $row['name']))) ||
                    (! $active && empty(trim($row['review_reason'] ?? '')))) {
                    throw new RuntimeException('Active products need a valid name and positive price; inactive products need a review reason.');
                }
                $name = mb_strtolower(trim($row['name']));
                if (isset($codes[$row['code']]) || isset($names[$name]) || isset($sources[$row['source_product_code']])) {
                    throw new RuntimeException('Duplicate code, source code or name in preview.');
                }
                $codes[$row['code']] = $names[$name] = $sources[$row['source_product_code']] = true;
                $products[] = array_replace($row, ['is_active' => $active, 'price' => Money::from($row['price'])->amount, 'review_reason' => $active ? null : $row['review_reason']]);
            }
            $activeCount = count(array_filter($products, fn ($p) => $p['is_active']));
            $this->line('Validated products: '.count($products).' (active '.$activeCount.', inactive '.(count($products) - $activeCount).')');
            $this->line('SHA256: '.$hash);
            if (! $this->option('apply')) {
                $this->info('Preview only. No database writes. Selling units and prices are preserved.');

                return self::SUCCESS;
            }
            if (! is_string($this->option('sha256')) || ! hash_equals($hash, $this->option('sha256'))) {
                throw new RuntimeException('The reviewed SHA256 is required and must match this file.');
            }
            $pdo = DB::connection()->getPdo();
            $previousEmulation = $pdo->getAttribute(\PDO::ATTR_EMULATE_PREPARES);
            $pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, true);
            $this->line('Checking Administrator account...');
            $actor = User::find($this->option('actor'));
            if (! $actor || $actor->status !== 'active' || $actor->role->name !== 'administrator') {
                throw new RuntimeException('An active Administrator actor is required.');
            }
            $this->line('Starting resumable import in atomic batches of 100...');
            $result = ['created' => 0, 'skipped' => 0];
            $pharmacy = Department::where('code', 'PHARMACY')->firstOrFail();
            if (! $pharmacy->is_active) {
                throw new RuntimeException('Pharmacy must be active.');
            }
            $known = Service::with('latestPrice')->whereIn('source_product_code', array_column($products, 'source_product_code'))->get()->keyBy('source_product_code');
            $remaining = [];
            foreach ($products as $row) {
                $current = $known->get($row['source_product_code']);
                if ($current) {
                    if ($current->department_id !== $pharmacy->id || $current->is_active !== $row['is_active'] ||
                        $current->code !== $row['code'] || $current->name !== $row['name'] || $current->unit !== $row['unit'] ||
                        $current->category !== $row['category'] || $current->latestPrice?->amount !== $row['price']) {
                        throw new RuntimeException('Existing product differs from this preview. Import will not overwrite it.');
                    }
                    $result['skipped']++;
                } else {
                    $remaining[] = $row;
                }
            }
            $this->line('Already verified: '.$result['skipped'].'; remaining: '.count($remaining));
            $freshConnection = function () use (&$pdo): void {
                if (DB::transactionLevel() === 0) {
                    DB::purge();
                    $pdo = DB::connection()->getPdo();
                    $pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, true);
                }
            };
            foreach (array_chunk($remaining, 100) as $batchNumber => $batch) {
                $freshConnection();
                $batchResult = DB::transaction(function () use ($batch, $actor, $hash) {
                    $products = $batch;
                    DB::select('SELECT pg_advisory_xact_lock(7420194)');
                    $department = Department::where('code', 'PHARMACY')->lockForUpdate()->firstOrFail();
                    if (! $department->is_active) {
                        throw new RuntimeException('Pharmacy must be active.');
                    }
                    $this->line('Checking existing catalogue records...');
                    $existing = Service::with('latestPrice')->whereIn('source_product_code', array_column($products, 'source_product_code'))->get()->keyBy('source_product_code');
                    $pending = [];
                    $skipped = 0;
                    $now = now();
                    foreach ($products as $row) {
                        $current = $existing->get($row['source_product_code']);
                        if ($current) {
                            if ($current->department_id !== $department->id || $current->is_active !== $row['is_active'] ||
                                $current->code !== $row['code'] || $current->name !== $row['name'] || $current->unit !== $row['unit'] ||
                                $current->category !== $row['category'] || $current->latestPrice?->amount !== $row['price']) {
                                throw new RuntimeException('Existing product differs from this preview. Use audited catalogue updates; import will not overwrite it.');
                            }
                            $skipped++;

                            continue;
                        }
                        $pending[$row['source_product_code']] = $row;
                    }
                    $serviceRows = [];
                    foreach ($pending as $row) {
                        $serviceRows[] = ['department_id' => $department->id, 'code' => $row['code'], 'name' => $row['name'],
                            'unit' => $row['unit'], 'category' => $row['category'], 'source_product_code' => $row['source_product_code'],
                            'is_active' => $row['is_active'] ? 'true' : 'false', 'version' => 1, 'deactivated_at' => $row['is_active'] ? null : $now,
                            'deactivation_reason' => $row['review_reason'], 'created_by' => $actor->id, 'updated_by' => $actor->id, 'created_at' => $now, 'updated_at' => $now];
                    }
                    $this->line('Writing catalogue rows...');
                    foreach (array_chunk($serviceRows, 200) as $chunk) {
                        DB::table('services')->insert($chunk);
                        $this->line('Catalogue batch written: '.count($chunk));
                    }
                    if ($pending) {
                        $ids = DB::table('services')->whereIn('source_product_code', array_keys($pending))->pluck('id', 'source_product_code');
                        $prices = $audits = [];
                        foreach ($pending as $source => $row) {
                            $id = $ids[$source];
                            $prices[] = ['service_id' => $id, 'amount' => $row['price'], 'service_version' => 1, 'effective_at' => $now->format('Y-m-d H:i:s.u'),
                                'created_by' => $actor->id, 'reason' => 'Initial imported catalogue price'];
                            $audits[] = ['actor_id' => $actor->id, 'action' => 'service.created', 'subject_type' => 'services', 'subject_id' => (string) $id,
                                'after' => $row + ['id' => $id, 'department_id' => $department->id, 'version' => 1, 'file_sha256' => $hash],
                                'reason' => 'Authorized pharmacy workbook import'];
                        }
                        $this->line('Writing initial price history...');
                        foreach (array_chunk($prices, 200) as $chunk) {
                            DB::table('service_prices')->insert($chunk);
                        }
                        $this->line('Writing encrypted product audit records...');
                        app(AuditLogger::class)->recordBatch($audits);
                        app(AuditLogger::class)->record($actor->id, 'pharmacy.catalogue_batch_imported', 'department', (string) $department->id, null,
                            ['file_sha256' => $hash, 'created' => count($pending), 'skipped' => $skipped], 'Authorized pharmacy workbook import');
                    }

                    $this->line('Committing complete product batch...');

                    return ['created' => count($pending), 'skipped' => $skipped];
                }, 3);
                $result['created'] += $batchResult['created'];
                $result['skipped'] += $batchResult['skipped'];
                $this->line('Committed batch '.($batchNumber + 1).': created '.$batchResult['created'].', unchanged '.$batchResult['skipped']);
            }
            $freshConnection();
            DB::transaction(function () use ($actor, $hash, $result, $products) {
                DB::select('SELECT pg_advisory_xact_lock(7420194)');
                if (! DB::table('audit_logs')->where('action', 'pharmacy.catalogue_imported')->where('subject_id', $hash)->exists()) {
                    app(AuditLogger::class)->record($actor->id, 'pharmacy.catalogue_imported', 'pharmacy_import', $hash, null,
                        $result + ['total_products' => count($products), 'file_sha256' => $hash], 'Completed authorized catalogue import');
                }
            }, 3);
            $this->info('Imported '.$result['created'].' products; unchanged '.$result['skipped'].'.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
                $this->line('Failure category: '.get_class($cause).' / '.$cause->getCode());
            }
            $this->error($exception instanceof RuntimeException && ! $exception instanceof QueryException
                ? $exception->getMessage() : 'Import failed. Check committed state before retrying the same file; the import never overwrites existing products.');

            return self::FAILURE;
        } finally {
            if ($pdo !== null && $previousEmulation !== null) {
                $pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, $previousEmulation);
            }
        }
    }
}
