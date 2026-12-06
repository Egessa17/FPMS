<?php

namespace App\Console\Commands;

use App\Services\BackupCipher;
use App\Services\BackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class CreateBackup extends Command
{
    protected $signature = 'pfms:backup {--initialize-key : Create the independent backup key only if missing}';

    protected $description = 'Create an encrypted database and private-artifact backup';

    public function handle(): int
    {
        try {
            if ($this->option('initialize-key')) {
                app(BackupCipher::class)->initialize();
            }
            $id = Cache::lock('operations.recovery', 3600)->block(1, fn () => app(BackupService::class)->create());
            $this->info('Encrypted backup completed: '.$id);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error('Operation failed. Review the masked operational status and configuration.');
            if (preg_match('/^Backup failed during [a-z_]+; no successful backup was recorded\.$/D', $exception->getMessage())) {
                $this->error($exception->getMessage());
            }
            $cause = $exception->getPrevious();
            if ($cause && preg_match('/^PostgreSQL recovery error: [a-z_]+\.$/D', $cause->getMessage())) {
                $this->error($cause->getMessage());
            }

            return self::FAILURE;
        }
    }
}
