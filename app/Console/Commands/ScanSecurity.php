<?php

namespace App\Console\Commands;

use App\Services\OperationsMonitor;
use Illuminate\Console\Command;
use Throwable;

class ScanSecurity extends Command
{
    protected $signature = 'pfms:security-scan';

    protected $description = 'Record dependency advisories and configuration findings';

    public function handle(): int
    {
        try {
            $result = app(OperationsMonitor::class)->scan();
            $this->info('Security scan '.$result['status'].': '.count($result['findings']).' findings.');

            return $result['status'] === 'completed' ? self::SUCCESS : self::FAILURE;
        } catch (Throwable) {
            $this->error('Operation failed. Review the masked operational status and configuration.');

            return self::FAILURE;
        }
    }
}
