<?php

namespace App\Services;

use App\Mail\AccessMessage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Throwable;

final class OperationsMonitor
{
    public function __construct(private OperationsService $operations) {}

    public function sample(): array
    {
        $start = hrtime(true);
        $database = true;
        try {
            DB::select('SELECT 1');
        } catch (Throwable) {
            $database = false;
        }
        try {
            $worker = Cache::get('operations.worker_heartbeat');
        } catch (Throwable) {
            $worker = null;
        }
        $uptime = is_readable('/proc/uptime') ? (int) explode(' ', file_get_contents('/proc/uptime'))[0] : null;
        $load = function_exists('sys_getloadavg') ? sys_getloadavg() : false;
        $metrics = ['database_ok' => $database, 'database_latency_ms' => (int) round((hrtime(true) - $start) / 1000000),
            'host_uptime_seconds' => $uptime, 'host_load_1m' => $load ? $load[0] : null, 'php_memory_peak_bytes' => memory_get_peak_usage(true),
            'disk_free_bytes' => disk_free_space(storage_path()), 'worker_heartbeat' => $worker, 'sampled_at' => now()->toIso8601String(),
            'backup_last_completed_at' => null, 'backup_last_verified_at' => null, 'queued_jobs' => null, 'failed_jobs' => null];
        if ($database) {
            $recipients = User::whereHas('role', fn ($query) => $query->where('name', 'system_administrator'))->where('status', 'active')->whereNotNull('email_verified_at')->whereNotNull('email')->get()->pluck('email')->all();
            Storage::disk('local')->put('operations/recipients.enc', Crypt::encryptString(json_encode(['expires_at' => now()->addHour()->timestamp, 'emails' => $recipients], JSON_THROW_ON_ERROR)));
            if (Storage::disk('local')->exists('operations/database-outage.json')) {
                $this->operations->incident('database_unavailable', 'critical');
                Storage::disk('local')->delete('operations/database-outage.json');
            }
            $metrics['queued_jobs'] = DB::table('jobs')->count();
            $metrics['failed_jobs'] = DB::table('failed_jobs')->count();
            $metrics['backup_last_completed_at'] = DB::table('backup_runs')->where('status', 'completed')->max('completed_at');
            $metrics['backup_last_verified_at'] = DB::table('backup_runs')->where('verification_status', 'passed')->max('verified_at');
            DB::table('health_samples')->insert(['metrics' => json_encode($metrics, JSON_THROW_ON_ERROR), 'created_at' => now()]);
            if (! $worker) {
                $this->operations->incident('worker_stale', 'warning');
            }
            if ($metrics['failed_jobs'] > 0) {
                $this->operations->incident('queue_failures', 'warning');
            }
            if (! $metrics['backup_last_completed_at'] || CarbonImmutable::parse($metrics['backup_last_completed_at'])->lt(now()->subHours(config('operations.backup_max_age_hours')))) {
                $this->operations->incident('backup_overdue', 'critical');
            }
            if ($metrics['disk_free_bytes'] !== false && $metrics['disk_free_bytes'] < 1073741824) {
                $this->operations->incident('disk_low', 'critical');
            }
        } else {
            $this->notifyDatabaseOutage();
        }
        Storage::disk('local')->put('operations/health.json', json_encode($metrics, JSON_THROW_ON_ERROR));
        try {
            Cache::put('operations.scheduler_heartbeat', now()->toIso8601String(), 180);
        } catch (Throwable) {
            Log::warning('Scheduler heartbeat storage unavailable.');
        }

        return $metrics;
    }

    private function notifyDatabaseOutage(): void
    {
        $disk = Storage::disk('local');
        $previous = $disk->exists('operations/database-outage.json') ? json_decode($disk->get('operations/database-outage.json'), true) : [];
        $lastAttempt = $previous['last_attempt'] ?? 0;
        $disk->put('operations/database-outage.json', json_encode(['detected_at' => $previous['detected_at'] ?? now()->timestamp, 'last_attempt' => $lastAttempt], JSON_THROW_ON_ERROR));
        if (! config('operations.alert_email') || $lastAttempt > now()->subMinutes(config('operations.alert_cooldown_minutes'))->timestamp || ! $disk->exists('operations/recipients.enc')) {
            return;
        }
        try {
            $recipients = json_decode(Crypt::decryptString($disk->get('operations/recipients.enc')), true, 512, JSON_THROW_ON_ERROR);
            if (($recipients['expires_at'] ?? 0) < now()->timestamp) {
                return;
            }
            $disk->put('operations/database-outage.json', json_encode(['detected_at' => $previous['detected_at'] ?? now()->timestamp, 'last_attempt' => now()->timestamp], JSON_THROW_ON_ERROR));
            foreach ($recipients['emails'] as $email) {
                Mail::to($email)->send(new AccessMessage('PFMS database outage', 'Database connectivity is unavailable. Check the database service and connection configuration. No financial data is included in this alert.'));
            }
        } catch (Throwable) {
            Log::warning('Database outage email unavailable.');
        }
    }

    public function configurationFindings(): array
    {
        $findings = [];
        $checks = [
            'debug_enabled' => config('app.debug'),
            'production_https_required' => app()->environment('production') && ! str_starts_with(config('app.url'), 'https://'),
            'backup_key_missing' => ! is_file(config('operations.backup_key_path')),
            'offsite_backup_not_configured' => ! config('operations.offsite_configured'),
            'local_mail_transport' => in_array(config('mail.default'), ['log', 'array'], true) || config('mail.mailers.smtp.host') === 'mailpit',
        ];
        foreach ($checks as $code => $failed) {
            if ($failed) {
                $findings[] = ['code' => $code, 'severity' => $code === 'debug_enabled' ? 'high' : 'warning'];
            }
        }

        return $findings;
    }

    public function scan(): array
    {
        $findings = $this->configurationFindings();
        $status = 'completed';
        $audit = new Process([PHP_BINARY, '/usr/local/bin/composer', 'audit', '--format=json', '--no-interaction'], base_path(), null, null, 120);
        try {
            $audit->run();
            $result = json_decode($audit->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($result['advisories'] ?? null)) {
                throw new \RuntimeException('Audit unavailable');
            }
            foreach ($result['advisories'] as $package => $advisories) {
                if (! preg_match('/^[a-z0-9_.-]+\/[a-z0-9_.-]+$/D', $package)) {
                    continue;
                }
                foreach ($advisories as $advisory) {
                    $id = $advisory['advisoryId'] ?? $advisory['cve'] ?? 'unidentified';
                    $findings[] = ['code' => 'dependency_advisory', 'package' => $package,
                        'advisory_id' => preg_match('/^[A-Za-z0-9_.-]{1,100}$/D', $id) ? $id : 'unidentified',
                        'severity' => in_array($advisory['severity'] ?? '', ['low', 'medium', 'high', 'critical'], true) ? $advisory['severity'] : 'unknown'];
                }
            }
        } catch (Throwable) {
            $status = 'incomplete';
            $findings[] = ['code' => 'dependency_audit_unavailable', 'severity' => 'warning'];
        }
        $outdated = new Process([PHP_BINARY, '/usr/local/bin/composer', 'outdated', '--direct', '--format=json', '--no-interaction'], base_path(), null, null, 120);
        try {
            $outdated->run();
            $result = json_decode($outdated->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            if (! $outdated->isSuccessful() || ! is_array($result['installed'] ?? null)) {
                throw new \RuntimeException('Version check unavailable');
            }
            foreach ($result['installed'] as $package) {
                if (preg_match('/^[a-z0-9_.-]+\/[a-z0-9_.-]+$/D', $package['name'] ?? '')) {
                    $findings[] = ['code' => 'dependency_update_available', 'package' => $package['name'], 'severity' => 'info'];
                }
            }
        } catch (Throwable) {
            $status = 'incomplete';
            $findings[] = ['code' => 'dependency_version_check_unavailable', 'severity' => 'warning'];
        }
        DB::table('security_scans')->insert(['status' => $status, 'findings' => json_encode($findings, JSON_THROW_ON_ERROR), 'created_at' => now()]);
        if ($status === 'incomplete') {
            $this->operations->incident('scan_unavailable', 'warning');
        }
        if (count($findings) > 0) {
            $this->operations->incident('vulnerability_findings', 'warning');
        }

        return ['status' => $status, 'findings' => $findings];
    }

    public function prune(): array
    {
        $cutoff = now()->subDays(config('operations.retention_days'));
        $counts = [];
        foreach (['operational_events', 'health_samples', 'security_scans'] as $table) {
            $counts[$table] = DB::table($table)->where('created_at', '<', $cutoff)->delete();
        }
        $counts['security_incidents'] = DB::table('security_incidents')->where('status', 'closed')->where('last_seen_at', '<', $cutoff)->delete();
        $counts['blocked_addresses'] = DB::table('blocked_addresses')->where('expires_at', '<', $cutoff)->delete();

        return $counts;
    }
}
