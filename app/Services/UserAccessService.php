<?php

namespace App\Services;

use App\Exceptions\AccessException;
use App\Http\Resources\AccessUserResource;
use App\Jobs\SendAccessMail;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

final class UserAccessService
{
    public function __construct(private AuditLogger $audit, private AccessService $access) {}

    public function provision(?User $actor, string $name, string $role, ?string $username = null, ?string $temporaryPassword = null): array
    {
        return DB::transaction(function () use ($actor, $name, $role, $username, $temporaryPassword) {
            $username ??= 'pfms_'.strtolower(Str::random(12));
            $temporaryPassword ??= Str::random(24);
            $user = new User;
            $user->forceFill([
                'name' => $name, 'username' => $username, 'email' => null, 'password' => $temporaryPassword,
                'role_id' => Role::where('name', $role)->firstOrFail()->id,
                'must_change_password' => true, 'status' => 'active',
                'temporary_password_expires_at' => now()->addHours(config('access.temporary_password_hours')),
            ])->save();
            $this->audit->record($actor?->id, 'user.created', 'user', (string) $user->id, null,
                ['username' => $username, 'role' => $role, 'status' => 'active']);

            return ['user' => (new AccessUserResource($user->load('role')))->resolve(),
                'temporary_password' => $temporaryPassword,
                'temporary_password_expires_at' => $user->temporary_password_expires_at->toIso8601String()];
        }, 3);
    }

    public function regenerate(User $actor, int $userId, string $reason): array
    {
        return DB::transaction(function () use ($actor, $userId, $reason) {
            $user = $this->managedUser($actor, $userId);
            $temporaryPassword = Str::random(24);
            $this->access->revokeAccess($user);
            $user->password = $temporaryPassword;
            $user->must_change_password = true;
            $user->temporary_password_expires_at = now()->addHours(config('access.temporary_password_hours'));
            $user->login_failures = 0;
            $user->otp_failures = 0;
            $user->locked_until = null;
            $user->save();
            $this->audit->record($actor->id, 'password.regenerated', 'user', (string) $user->id,
                null, ['must_change_password' => true], $reason);

            return ['user' => (new AccessUserResource($user->load('role')))->resolve(),
                'temporary_password' => $temporaryPassword,
                'temporary_password_expires_at' => $user->temporary_password_expires_at->toIso8601String()];
        }, 3);
    }

    public function setStatus(User $actor, int $userId, string $status, string $reason): array
    {
        return DB::transaction(function () use ($actor, $userId, $status, $reason) {
            $user = $this->managedUser($actor, $userId);
            if ($user->id === $actor->id) {
                throw new AccessException('SELF_ACCESS_CHANGE', 'You cannot suspend or reactivate your own account.', 403);
            }
            if ($user->status === $status) {
                throw new AccessException('UNCHANGED_STATUS', 'The account already has this status.', 409);
            }
            $before = $user->status;
            $this->access->revokeAccess($user);
            $user->status = $status;
            $user->save();
            $this->audit->record($actor->id, 'user.'.$status, 'user', (string) $user->id,
                ['status' => $before], ['status' => $status], $reason);

            return ['user' => (new AccessUserResource($user->load('role')))->resolve()];
        }, 3);
    }

    public function requestEmailChange(User $actor, int $userId, string $email, string $reason): array
    {
        return DB::transaction(function () use ($actor, $userId, $email, $reason) {
            $user = $this->managedUser($actor, $userId);
            if (! $user->email || ! $user->email_verified_at) {
                throw new AccessException('VERIFIED_EMAIL_REQUIRED', 'Complete email verification before requesting an email change.', 409);
            }
            if ($user->email === $email) {
                throw new AccessException('UNCHANGED_EMAIL', 'Enter a different email address.', 422);
            }
            $this->access->reserveEmail($email, $user->id);
            if (DB::table('email_change_requests')->where('user_id', $user->id)->where('status', 'pending')->exists()) {
                throw new AccessException('PENDING_EMAIL_CHANGE', 'This account already has a pending email-change request.', 409);
            }
            $id = DB::table('email_change_requests')->insertGetId([
                'user_id' => $user->id, 'requested_by' => $actor->id,
                'old_email' => Crypt::encryptString($user->email), 'new_email' => Crypt::encryptString($email),
                'reason' => Crypt::encryptString($reason), 'credential_version' => $user->credential_version,
                'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'email_change.requested', 'email_change_request', (string) $id,
                ['email' => $user->email], ['email' => $email, 'status' => 'pending'], $reason);
            foreach (User::whereHas('role', fn ($query) => $query->where('name', 'director'))
                ->where('status', 'active')->whereNotNull('email_verified_at')->get() as $director) {
                SendAccessMail::dispatch($director->email, 'PFMS email change awaiting approval', 'Email-change request '.$id.' is awaiting a Director decision.');
            }

            return $this->emailRequestData(DB::table('email_change_requests')->find($id));
        }, 3);
    }

    public function decideEmailChange(User $actor, int $id, string $decision, string $reason): array
    {
        return DB::transaction(function () use ($actor, $id, $decision, $reason) {
            $candidate = DB::table('email_change_requests')->find($id);
            if (! $candidate) {
                abort(404);
            }
            $user = User::whereKey($candidate->user_id)->lockForUpdate()->firstOrFail();
            $change = DB::table('email_change_requests')->where('id', $id)->lockForUpdate()->first();
            if ($change->status !== 'pending') {
                throw new AccessException('ALREADY_DECIDED', 'This request already has a decision.', 409);
            }
            if ($change->requested_by === $actor->id || $change->user_id === $actor->id) {
                throw new AccessException('SELF_APPROVAL_FORBIDDEN', 'Another Director must decide this request.', 403);
            }
            if ($decision === 'approved') {
                if ($change->credential_version !== $user->credential_version || $user->status !== 'active'
                    || Crypt::decryptString($change->old_email) !== $user->email) {
                    throw new AccessException('STALE_EMAIL_CHANGE', 'The account changed. Reject this request and submit a new one.', 409);
                }
                $email = Crypt::decryptString($change->new_email);
                $this->access->reserveEmail($email, $user->id);
                $oldEmail = $user->email;
                $this->access->revokeAccess($user);
                $user->email = $email;
                $user->email_verified_at = null;
                $user->save();
                SendAccessMail::dispatch($oldEmail, 'PFMS email address changed',
                    'A Director approved changing the email address for your PFMS account. Contact your System Administrator if you did not request this.');
            }
            DB::table('email_change_requests')->where('id', $id)->update([
                'status' => $decision, 'decided_by' => $actor->id, 'decision_reason' => Crypt::encryptString($reason),
                'decided_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record($actor->id, 'email_change.'.$decision, 'email_change_request', (string) $id,
                ['status' => 'pending'], ['status' => $decision], $reason);

            return $this->emailRequestData(DB::table('email_change_requests')->find($id));
        }, 3);
    }

    public function emailRequestData(stdClass $row): array
    {
        return [
            'id' => $row->id, 'user_id' => $row->user_id, 'requested_by' => $row->requested_by,
            'old_email' => Crypt::decryptString($row->old_email), 'new_email' => Crypt::decryptString($row->new_email),
            'reason' => Crypt::decryptString($row->reason), 'status' => $row->status,
            'decided_by' => $row->decided_by, 'decided_at' => $row->decided_at,
            'decision_reason' => $row->decision_reason ? Crypt::decryptString($row->decision_reason) : null,
        ];
    }

    private function managedUser(User $actor, int $userId): User
    {
        $user = User::whereKey($userId)->lockForUpdate()->firstOrFail();
        if ($user->role?->name === 'system_administrator' && $user->id !== $actor->id) {
            throw new AccessException('FORBIDDEN', 'System Administrator accounts require server-side administration.', 403);
        }

        return $user;
    }
}
