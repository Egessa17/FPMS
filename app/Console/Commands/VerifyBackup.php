<?php

namespace App\Console\Commands;

use App\Services\BackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class VerifyBackup extends Command
{
    protected $signature = 'pfms:backup-verify {backup? : Backup UUID} {--latest : Verify the newest completed backup}';

    protected $description = 'Restore and verify a backup only in the isolated recovery database';

    public function handle(): int
    {
        try {
            $id = $this->option('latest') ? DB::table('backup_runs')->where('status', 'completed')->whereNull('expired_at')->orderByDesc('completed_at')->value('id') : $this->argument('backup');
            if (! $id) {
                $this->error('Select an existing backup identifier or --latest.');

                return self::FAILURE;
            }
            Cache::lock('operations.recovery', 3600)->block(1, fn () => app(BackupService::class)->verify($id));
            $this->info('Isolated database and private-artifact restore verified: '.$id);

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Operation failed. Review the masked operational status and configuration.');

            return self::FAILURE;
        }
    }
}
