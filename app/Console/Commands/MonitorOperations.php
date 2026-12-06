<?php

namespace App\Console\Commands;

use App\Services\OperationsMonitor;
use Illuminate\Console\Command;
use Throwable;

class MonitorOperations extends Command
{
    protected $signature = 'pfms:monitor';

    protected $description = 'Collect masked operational health metrics';

    public function handle(): int
    {
        try {
            $metrics = app(OperationsMonitor::class)->sample();
            $this->info($metrics['database_ok'] ? 'Operational health sample recorded.' : 'Database unavailable; local health sample recorded.');

            return $metrics['database_ok'] ? self::SUCCESS : self::FAILURE;
        } catch (Throwable) {
            $this->error('Operation failed. Review the masked operational status and configuration.');

            return self::FAILURE;
        }
    }
}
