<?php

namespace App\Services;

use App\Exceptions\AccessException;
use App\Jobs\SendAccessMail;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class OperationsService
{
    public const RESOLUTIONS = ['investigated', 'false_positive', 'account_secured', 'address_blocked', 'configuration_fixed', 'service_recovered', 'patch_applied'];

    public const USER_ACTIONS = ['user.created', 'user.suspended', 'user.reactivated', 'password.regenerated', 'password.changed', 'password.reset',
        'login.failed', 'login.succeeded', 'login.locked', 'login.suspended', 'account.locked', 'otp.failed', 'otp.sent', 'logout',
        'login.challenge_created', 'login.temporary_password_expired', 'challenge.invalid', 'challenge.rejected'];

    public function __construct(private AuditLogger $audit) {}

    public function ready(): bool
    {
        return Schema::hasTable('operational_events');
    }

    public function ipToken(string $ip): string
    {
        $binary = @inet_pton($ip);

        return hash_hmac('sha256', 'ip:'.($binary === false ? 'unknown' : bin2hex($binary)), config('app.key'));
    }

    public function maskIp(string $ip): string
    {
        $binary = @inet_pton($ip);
        if ($binary === false) {
            return 'unknown';
        }

        return strlen($binary) === 4 ? implode('.', array_slice(explode('.', inet_ntop($binary)), 0, 2)).'.x.x'
            : inet_ntop(substr($binary, 0, 6).str_repeat("\0", 10)).'/48';
    }

    public function blocked(string $ip): bool
    {
        return DB::table('blocked_addresses')->where('ip_token', $this->ipToken($ip))->whereNull('revoked_at')->where('expires_at', '>', now())->exists();
    }

    public function observe(Request $request, Response $response, int $milliseconds): void
    {
        if (! $request->is('api/*')) {
            return;
        }
        try {
            if (! $this->ready()) {
                return;
            }
            $status = $response->getStatusCode();
            $name = $request->route()?->getName();
            $route = is_string($name) && preg_match('/^[a-zA-Z0-9_.-]{1,160}$/D', $name) ? $name : 'api.unnamed';
            $code = match (true) {
                $status >= 500 => 'server_error',
                $status === 429 => 'rate_limited',
                $status === 403 => 'access_denied',
                str_starts_with($route, 'access.') && in_array($status, [401, 423], true) => 'authentication_failed',
                $status === 401 => 'unauthenticated',
                $status === 409 => 'version_or_state_conflict',
                $status === 422 => 'validation_rejected',
                default => 'request_completed',
            };
            $category = match ($code) {
                'server_error' => 'error',
                'authentication_failed','rate_limited','access_denied','unauthenticated' => 'security',
                default => 'activity',
            };
            $ip = $request->ip() ?? '';
            $token = $this->ipToken($ip);
            $method = in_array($request->method(), ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'], true) ? $request->method() : 'OTHER';
            $query = substr($request->getQueryString() ?? '', 0, 4096);
            $suspicious = preg_match('/(?:union\s+(?:all\s+)?select|<script\b|\.\.\/\.\.\/)/i', rawurldecode($query)) === 1;
            DB::table('operational_events')->insert(['category' => $category, 'code' => $code, 'actor_id' => $request->user()?->id,
                'ip_token' => $token, 'ip_masked' => $this->maskIp($ip), 'route' => $route, 'method' => $method,
                'http_status' => $status, 'duration_ms' => min(max($milliseconds, 0), 2147483647), 'created_at' => now()]);
            if ($suspicious) {
                $this->incident('suspicious_request', 'warning', $token);
            }
            if ($code === 'authentication_failed') {
                $count = DB::table('operational_events')->where('ip_token', $token)->where('code', $code)->where('created_at', '>=', now()->subMinutes(10))->count();
                if ($count >= config('operations.failed_login_threshold')) {
                    $this->incident('authentication_burst', 'warning', $token);
                }
            } elseif (in_array($code, ['rate_limited', 'access_denied', 'server_error'], true)) {
                $this->incident($code, $code === 'server_error' ? 'critical' : 'warning', $code === 'server_error' ? $route : $token);
            }
            if ($milliseconds >= config('operations.response_threshold_ms')) {
                $this->incident('slow_response', 'warning', $route);
            }
        } catch (Throwable) {
            Log::warning('Operational observation unavailable.');
        }
    }

    public function incident(string $code, string $severity, string $subject = 'system'): void
    {
        $allowed = ['suspicious_request', 'authentication_burst', 'rate_limited', 'access_denied', 'server_error', 'slow_response',
            'database_unavailable', 'worker_stale', 'queue_failures', 'client_error', 'backup_overdue', 'backup_failed', 'restore_failed', 'vulnerability_findings', 'scan_unavailable', 'disk_low'];
        if (! in_array($code, $allowed, true) || ! in_array($severity, ['warning', 'critical'], true)) {
            throw new \InvalidArgumentException('Unsupported operational alert.');
        }
        DB::transaction(function () use ($code, $severity, $subject) {
            DB::select('SELECT pg_advisory_xact_lock(7420197)');
            $fingerprint = hash('sha256', $code.':'.$subject);
            $incident = DB::table('security_incidents')->where('fingerprint', $fingerprint)->lockForUpdate()->first();
            $notify = ! $incident || $incident->notified_at === null || CarbonImmutable::parse($incident->notified_at)->lte(now()->subMinutes(config('operations.alert_cooldown_minutes')));
            $values = ['code' => $code, 'severity' => $severity, 'status' => 'open', 'last_seen_at' => now(), 'closed_at' => null, 'closed_by' => null, 'resolution_code' => null,
                'occurrences' => ($incident?->occurrences ?? 0) + 1, 'version' => ($incident?->version ?? 0) + 1];
            if ($notify) {
                $values['notified_at'] = now();
            }
            if ($incident) {
                DB::table('security_incidents')->where('id', $incident->id)->update($values);
                $id = $incident->id;
            } else {
                $id = DB::table('security_incidents')->insertGetId($values + ['fingerprint' => $fingerprint, 'first_seen_at' => now()]);
            }
            if ($notify && config('operations.alert_email')) {
                foreach (User::whereHas('role', fn ($q) => $q->where('name', 'system_administrator'))->where('status', 'active')->whereNotNull('email_verified_at')->whereNotNull('email')->get() as $admin) {
                    SendAccessMail::dispatch($admin->email, 'PFMS security / operations alert', 'Incident #'.$id.': '.$code.' ('.$severity.'). Sign in to the technical dashboard to investigate.')->afterCommit();
                }
            }
        }, 3);
    }

    public function closeIncident(int $actor, int $id, array $data): object
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            DB::select('SELECT pg_advisory_xact_lock(7420197)');
            $row = DB::table('security_incidents')->where('id', $id)->lockForUpdate()->firstOrFail();
            CorrectionService::version($row->version, $data['version']);
            if ($row->status !== 'open') {
                throw new AccessException('INCIDENT_CLOSED', 'This incident is already closed.', 409);
            }
            DB::table('security_incidents')->where('id', $id)->update(['status' => 'closed', 'version' => $row->version + 1, 'closed_at' => now(),
                'closed_by' => $actor, 'resolution_code' => $data['resolution_code']]);
            $this->audit->record($actor, 'incident.closed', 'security_incident', (string) $id, null, ['resolution_code' => $data['resolution_code']], $data['reason']);

            return DB::table('security_incidents')->find($id);
        }, 3);
    }

    public function block(int $actor, array $data, string $callerIp): object
    {
        if (hash_equals($this->ipToken($data['ip']), $this->ipToken($callerIp))) {
            throw new AccessException('SELF_IP_BLOCK', 'You cannot block your current address.', 422);
        }

        return DB::transaction(function () use ($actor, $data) {
            $id = DB::table('blocked_addresses')->insertGetId(['ip_token' => $this->ipToken($data['ip']), 'ip_masked' => $this->maskIp($data['ip']),
                'created_by' => $actor, 'created_at' => now(), 'expires_at' => now()->addHours($data['hours'])]);
            $this->audit->record($actor, 'security.ip_blocked', 'blocked_address', (string) $id, null, ['hours' => $data['hours']], $data['reason']);

            return DB::table('blocked_addresses')->select(['id', 'ip_masked', 'expires_at', 'revoked_at'])->find($id);
        });
    }

    public function unblock(int $actor, int $id, string $reason): void
    {
        DB::transaction(function () use ($actor, $id, $reason) {
            $row = DB::table('blocked_addresses')->where('id', $id)->lockForUpdate()->firstOrFail();
            if ($row->revoked_at !== null) {
                return;
            }
            DB::table('blocked_addresses')->where('id', $id)->update(['revoked_at' => now(), 'revoked_by' => $actor]);
            $this->audit->record($actor, 'security.ip_unblocked', 'blocked_address', (string) $id, null, null, $reason);
        });
    }

    public function logs(string $type, string $from, string $to): Builder
    {
        if ($type === 'user') {
            return DB::table('audit_logs')->select(['id', 'actor_id', 'action as code', 'occurred_at as created_at'])
                ->whereIn('action', self::USER_ACTIONS)->whereBetween('occurred_at', [$from, $to])
                ->where('occurred_at', '>=', now()->subDays(config('operations.retention_days')));
        }

        return DB::table('operational_events')->select(['id', 'actor_id', 'category', 'code', 'ip_masked', 'route', 'method', 'http_status', 'duration_ms', 'created_at'])
            ->when($type === 'security', fn ($q) => $q->where('category', 'security'))
            ->when($type === 'error', fn ($q) => $q->where('category', 'error'))
            ->whereBetween('created_at', [$from, $to])->where('created_at', '>=', now()->subDays(config('operations.retention_days')));
    }

    public function safeRow(object $row): array
    {
        $data = (array) $row;
        if (array_key_exists('actor_id', $data)) {
            $data['account_ref'] = $data['actor_id'] === null ? null : substr(hash_hmac('sha256', 'account:'.$data['actor_id'], config('app.key')), 0, 16);
            unset($data['actor_id']);
        }
        unset($data['fingerprint'],$data['ip_token']);

        return $data;
    }
}
