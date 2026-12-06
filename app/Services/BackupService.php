<?php

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;
use ZipArchive;

final class BackupService
{
    public function __construct(private BackupCipher $cipher, private OperationsService $operations, private AuditLogger $audit) {}

    private function environment(array $connection): array
    {
        return ['PGHOST' => $connection['host'], 'PGPORT' => (string) $connection['port'], 'PGDATABASE' => $connection['database'],
            'PGUSER' => $connection['username'], 'PGPASSWORD' => $connection['password'], 'PGSSLMODE' => $connection['sslmode'],
            'PGCONNECT_TIMEOUT' => '10', 'PGOPTIONS' => '-c timezone=UTC'];
    }

    private function execute(array $arguments, array $connection): void
    {
        $process = new Process($arguments, base_path(), $this->environment($connection), null, 1800);
        $process->run();
        if (! $process->isSuccessful()) {
            $error = strtolower($process->getErrorOutput());
            $category = match (true) {
                str_contains($error, 'server version') => 'client_version_mismatch',
                str_contains($error, 'snapshot') => 'snapshot_unavailable',
                str_contains($error, 'permission denied') => 'permission_denied',
                str_contains($error, 'timeout') || str_contains($error, 'timed out') => 'timeout',
                str_contains($error, 'connection') || str_contains($error, 'resolve') || str_contains($error, 'ssl error') || str_contains($error, 'eof') => 'connection_failed',
                default => 'archive_command_failed',
            };
            throw new RuntimeException('PostgreSQL recovery error: '.$category.'.');
        }
    }

    private function work(string $id): string
    {
        $path = Storage::disk('backups')->path('.work-'.$id);
        if (! mkdir($path, 0700, true)) {
            throw new RuntimeException('Cannot create private recovery workspace.');
        }

        return $path;
    }

    private function clean(string $work): void
    {
        foreach (glob($work.'/*') ?: [] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($work);
    }

    private function inventory(Connection $connection): array
    {
        $connection->statement("SET TIME ZONE 'UTC'");
        $tables = $connection->select("SELECT tablename FROM pg_tables WHERE schemaname='public' ORDER BY tablename");
        $inventory = [];
        foreach ($tables as $table) {
            $name = $table->tablename;
            if (! preg_match('/^[a-z_][a-z0-9_]*$/D', $name)) {
                throw new RuntimeException('Unsupported backup table identifier.');
            }
            $row = $connection->selectOne('SELECT count(*) AS rows, md5(COALESCE(string_agg(md5(row_to_json(t)::text),\'\' ORDER BY md5(row_to_json(t)::text)),\'\')) AS digest FROM public."'.$name.'" t');
            $inventory[$name] = ['rows' => (int) $row->rows, 'digest' => $row->digest];
        }

        return $inventory;
    }

    public function create(): string
    {
        $this->cipher->key();
        $id = (string) Str::uuid();
        $work = $this->work($id);
        $encrypted = Storage::disk('backups')->path($id.'.pfms');
        DB::table('backup_runs')->insert(['id' => $id, 'status' => 'running', 'created_at' => now()]);
        $stage = 'snapshot';
        try {
            DB::transaction(function () use ($work, &$stage) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
                $snapshot = DB::selectOne('SELECT pg_export_snapshot() AS snapshot')->snapshot;
                $manifest = ['format' => 1, 'created_at' => now()->toIso8601String(), 'tables' => $this->inventory(DB::connection()), 'files' => []];
                $stage = 'database_archive';
                $this->execute(['pg_dump', '--format=custom', '--schema=public', '--no-owner', '--no-acl', '--snapshot='.$snapshot, '--file='.$work.'/database.dump'], config('database.connections.pgsql'));
                $manifest['database_sha256'] = hash_file('sha256', $work.'/database.dump');
                $stage = 'private_artifacts';
                $zip = new ZipArchive;
                if ($zip->open($work.'/bundle.zip', ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                    throw new RuntimeException('Cannot create backup bundle.');
                }
                try {
                    $zip->addFile($work.'/database.dump', 'database.dump');
                    $zip->addFromString('recovery.json', json_encode(['app_key' => config('app.key'), 'cipher' => config('app.cipher'),
                        'composer_lock_sha256' => hash_file('sha256', base_path('composer.lock'))], JSON_THROW_ON_ERROR));
                    foreach (['invoice_attachments' => 'invoices', 'report_exports' => 'reports'] as $table => $disk) {
                        foreach (DB::table($table)->orderBy('id')->get(['path', 'sha256']) as $file) {
                            if (! preg_match('/^[a-f0-9-]{36}\.enc$/D', $file->path)) {
                                throw new RuntimeException('Unsafe artifact path in backup source.');
                            }
                            $source = Storage::disk($disk)->path($file->path);
                            if (! is_file($source)) {
                                throw new RuntimeException('A referenced private artifact is missing.');
                            }
                            $entry = $disk.'/'.$file->path;
                            $manifest['files'][$entry] = ['cipher_sha256' => hash_file('sha256', $source), 'plain_sha256' => $file->sha256];
                            $zip->addFile($source, $entry);
                        }
                    }
                    $zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
                } finally {
                    if (! $zip->close()) {
                        throw new RuntimeException('Cannot finalize backup bundle.');
                    }
                }
            });
            $stage = 'encryption';
            $this->cipher->encrypt($work.'/bundle.zip', $encrypted);
            $stage = 'completion_record';
            DB::transaction(function () use ($id, $encrypted) {
                DB::table('backup_runs')->where('id', $id)->update(['status' => 'completed', 'path' => $id.'.pfms',
                    'sha256' => hash_file('sha256', $encrypted), 'byte_size' => filesize($encrypted), 'completed_at' => now()]);
                $this->audit->record(null, 'backup.completed', 'backup_run', $id, null, ['status' => 'completed']);
            });

            return $id;
        } catch (Throwable $exception) {
            if (is_file($encrypted)) {
                unlink($encrypted);
            }
            try {
                DB::table('backup_runs')->where('id', $id)->update(['status' => 'failed']);
                $this->operations->incident('backup_failed', 'critical');
            } catch (Throwable) {
            }
            throw new RuntimeException('Backup failed during '.$stage.'; no successful backup was recorded.', 0, $exception);
        } finally {
            $this->clean($work);
        }
    }

    private function restoreConnection(): Connection
    {
        $target = config('operations.restore');
        $allowedHost = app()->environment('testing') ? 'restore-test-db' : 'restore-db';
        if ($target['host'] !== $allowedHost || $target['database'] !== 'pfms_restore' || $target['username'] !== 'pfms_restore'
            || $target['host'] === config('database.connections.pgsql.host') || empty($target['password'])) {
            throw new RuntimeException('Restore verification is restricted to the isolated recovery database.');
        }
        config(['database.connections.backup_restore' => $target + ['charset' => 'utf8', 'prefix' => '', 'search_path' => 'public']]);
        DB::purge('backup_restore');
        $connection = DB::connection('backup_restore');
        if ($connection->selectOne('SELECT current_database() AS name')->name !== 'pfms_restore') {
            throw new RuntimeException('Unexpected recovery database.');
        }

        return $connection;
    }

    public function verify(string $id): void
    {
        if (! Str::isUuid($id)) {
            throw new RuntimeException('Select a valid backup identifier.');
        }
        $row = DB::table('backup_runs')->where('id', $id)->where('status', 'completed')->whereNull('expired_at')->firstOrFail();
        $work = null;
        try {
            if ($row->path !== $id.'.pfms') {
                throw new RuntimeException('Unsafe backup artifact path.');
            }
            $encrypted = Storage::disk('backups')->path($row->path);
            if (! is_file($encrypted) || ! hash_equals($row->sha256, hash_file('sha256', $encrypted))) {
                throw new RuntimeException('Backup integrity check failed.');
            }
            $target = $this->restoreConnection();
            $work = $this->work((string) Str::uuid());
            $this->cipher->decrypt($encrypted, $work.'/bundle.zip');
            $zip = new ZipArchive;
            if ($zip->open($work.'/bundle.zip') !== true) {
                throw new RuntimeException('Invalid recovery bundle.');
            }
            try {
                $manifest = json_decode($zip->getFromName('manifest.json'), true, 512, JSON_THROW_ON_ERROR);
                $recovery = json_decode($zip->getFromName('recovery.json'), true, 512, JSON_THROW_ON_ERROR);
                if (($manifest['format'] ?? null) !== 1) {
                    throw new RuntimeException('Unsupported recovery manifest.');
                }
                $dump = $zip->getStream('database.dump');
                if (! $dump) {
                    throw new RuntimeException('Database archive missing.');
                }
                $destination = fopen($work.'/database.dump', 'xb');
                stream_copy_to_stream($dump, $destination);
                fclose($dump);
                fclose($destination);
                if (! hash_equals($manifest['database_sha256'], hash_file('sha256', $work.'/database.dump'))) {
                    throw new RuntimeException('Database archive integrity failed.');
                }
                $key = str_starts_with($recovery['app_key'], 'base64:') ? base64_decode(substr($recovery['app_key'], 7), true) : $recovery['app_key'];
                $encrypter = new Encrypter($key, $recovery['cipher']);
                foreach ($manifest['files'] as $entry => $hashes) {
                    if (! preg_match('/^(invoices|reports)\/[a-f0-9-]{36}\.enc$/D', $entry)) {
                        throw new RuntimeException('Unsafe private artifact in bundle.');
                    }
                    $bytes = $zip->getFromName($entry);
                    if ($bytes === false || ! hash_equals($hashes['cipher_sha256'], hash('sha256', $bytes))
                        || ! hash_equals($hashes['plain_sha256'], hash('sha256', $encrypter->decryptString($bytes)))) {
                        throw new RuntimeException('Private artifact recovery failed.');
                    }
                }
            } finally {
                $zip->close();
            }
            $target->statement('DROP SCHEMA public CASCADE');
            $target->statement('CREATE SCHEMA public');
            $this->execute(['pg_restore', '--clean', '--if-exists', '--no-owner', '--no-acl', '--exit-on-error', '--dbname=pfms_restore', $work.'/database.dump'], config('operations.restore'));
            if ($this->inventory($target) !== $manifest['tables']) {
                throw new RuntimeException('Restored database content does not match the snapshot.');
            }
            $unprotected = $target->select("SELECT tablename FROM pg_tables WHERE schemaname='public' AND NOT rowsecurity");
            if ($unprotected !== []) {
                throw new RuntimeException('Restored table protection is missing.');
            }
            if (! $target->selectOne("SELECT 1 FROM pg_trigger WHERE tgname='audit_logs_immutable' AND tgenabled='O'")) {
                throw new RuntimeException('Restored audit protection is missing.');
            }
            $sample = $target->table('audit_logs')->whereNotNull('after')->value('after');
            if ($sample !== null) {
                $encrypter->decryptString($sample);
            }
            DB::transaction(function () use ($id) {
                DB::table('backup_runs')->where('id', $id)->update(['verification_status' => 'passed', 'verified_at' => now()]);
                $this->audit->record(null, 'backup.restore_verified', 'backup_run', $id, null, ['status' => 'passed', 'target' => 'isolated']);
            });
        } catch (Throwable $exception) {
            DB::table('backup_runs')->where('id', $id)->update(['verification_status' => 'failed', 'verified_at' => now()]);
            $this->operations->incident('restore_failed', 'critical');
            throw new RuntimeException('Isolated restore verification failed.', 0, $exception);
        } finally {
            DB::disconnect('backup_restore');
            if ($work !== null) {
                $this->clean($work);
            }
        }
    }

    public function prune(): int
    {
        $keep = DB::table('backup_runs')->where('status', 'completed')->whereNull('expired_at')->orderByDesc('completed_at')->value('id');
        $count = 0;
        foreach (DB::table('backup_runs')->where('status', 'completed')->whereNull('expired_at')->where('id', '!=', $keep)
            ->where('completed_at', '<', now()->subDays(config('operations.backup_retention_days')))->get() as $row) {
            if ($row->path !== $row->id.'.pfms' || ! Str::isUuid($row->id)) {
                throw new RuntimeException('Unsafe retention target.');
            }
            Storage::disk('backups')->delete($row->path);
            DB::table('backup_runs')->where('id', $row->id)->update(['expired_at' => now()]);
            $count++;
        }

        return $count;
    }
}
