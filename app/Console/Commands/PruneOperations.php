<?php

namespace App\Console\Commands;

use App\Services\AuditLogger;
use App\Services\BackupService;
use App\Services\OperationsMonitor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class PruneOperations extends Command
{
    protected $signature = 'pfms:operations-prune';

    protected $description = 'Apply approved operational-log and local-backup retention';

    public function handle(): int
    {
        try {
            $counts = app(OperationsMonitor::class)->prune();
            $backups = Cache::lock('operations.recovery', 3600)->block(1, fn () => app(BackupService::class)->prune());
            DB::transaction(fn () => app(AuditLogger::class)->record(null, 'operations.retention_applied', 'system', null, null, ['operational_records' => array_sum($counts), 'backups' => $backups]));
            $this->info('Retention applied; financial audit history preserved.');

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Operation failed. Review the masked operational status and configuration.');

            return self::FAILURE;
        }
    }
}
