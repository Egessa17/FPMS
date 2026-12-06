<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\UserAccessService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BootstrapSystemAdministrator extends Command
{
    protected $signature = 'pfms:bootstrap-admin {username} {--name=System Administrator}';

    protected $description = 'Create the first System Administrator once, using a hidden temporary password prompt';

    public function handle(UserAccessService $access): int
    {
        $username = strtolower(trim($this->argument('username')));
        if (! preg_match('/^[a-z0-9_]{3,80}$/D', $username)) {
            $this->error('Use 3-80 lowercase letters, digits, or underscores.');

            return self::FAILURE;
        }
        if (User::whereHas('role', fn ($query) => $query->where('name', 'system_administrator'))->exists()) {
            $this->error('The initial System Administrator already exists.');

            return self::FAILURE;
        }
        $password = $this->secret('Temporary password (will not be displayed)');
        if (! is_string($password) || strlen($password) < 8 || strlen($password) > 72) {
            $this->error('The temporary password must contain 8-72 bytes.');

            return self::FAILURE;
        }
        $created = DB::transaction(function () use ($access, $username, $password) {
            DB::select('SELECT pg_advisory_xact_lock(7420191)');
            if (User::whereHas('role', fn ($query) => $query->where('name', 'system_administrator'))->exists()) {
                return false;
            }
            $access->provision(null, $this->option('name'), 'system_administrator', $username, $password);

            return true;
        });
        if (! $created) {
            $this->error('The initial System Administrator already exists.');

            return self::FAILURE;
        }
        $this->info('System Administrator created. Complete first-login setup before the temporary password expires.');

        return self::SUCCESS;
    }
}
