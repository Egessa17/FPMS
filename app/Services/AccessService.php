<?php

namespace App\Services;

use App\Exceptions\AccessException;
use App\Http\Resources\AccessUserResource;
use App\Jobs\SendAccessMail;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use stdClass;

final class AccessService
{
    public function __construct(private AuditLogger $audit) {}

    public function login(string $username, string $password): array
    {
        return $this->transaction(function () use ($username, $password) {
            $user = User::where('username', $username)->lockForUpdate()->first();
            if (! $user) {
                Hash::check($password, Hash::make(Str::random(32)));
                $this->audit->record(null, 'login.failed', 'account');

                return $this->failure('INVALID_CREDENTIALS', 'The credentials could not be verified.', 401);
            }
            if ($error = $this->available($user)) {
                return $error;
            }
            if (! Hash::check($password, $user->password)) {
                $user->login_failures++;
                $this->audit->record($user->id, 'login.failed', 'user', (string) $user->id);
                if ($user->login_failures >= config('access.max_attempts')) {
                    $this->lock($user);
                }
                $user->save();

                return $this->failure('INVALID_CREDENTIALS', 'The credentials could not be verified.', 401);
            }
            if ($user->must_change_password && (! $user->temporary_password_expires_at || $user->temporary_password_expires_at->isPast())) {
                $this->audit->record($user->id, 'login.temporary_password_expired', 'user', (string) $user->id);

                return $this->failure('TEMPORARY_PASSWORD_EXPIRED', 'Ask the System Administrator to regenerate your temporary password.', 401);
            }
            $user->login_failures = 0;
            $user->save();
            if (DB::table('access_challenges')->where('user_id', $user->id)
                ->where('credential_version', $user->credential_version)
                ->where('sent_at', '>', now()->subSeconds(config('access.resend_seconds')))->exists()) {
                return $this->failure('RESEND_TOO_SOON', 'Wait 60 seconds before requesting another code.', 429);
            }
            $this->invalidateChallenges($user);
            $purpose = $user->must_change_password ? ($user->email ? 'reset' : 'setup') : 'login';
            $id = (string) Str::uuid();
            $secret = Str::random(64);
            DB::table('access_challenges')->insert([
                'id' => $id, 'user_id' => $user->id, 'secret_hash' => hash('sha256', $secret),
                'purpose' => $purpose, 'credential_version' => $user->credential_version,
                'expires_at' => now()->addMinutes(config('access.otp_minutes')), 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($purpose !== 'setup') {
                $this->sendOtp($user, DB::table('access_challenges')->find($id), $user->email);
            }
            $this->audit->record($user->id, 'login.challenge_created', 'user', (string) $user->id, null, ['purpose' => $purpose]);

            return ['challenge_token' => $id.'|'.$secret, 'next_step' => $purpose === 'setup' ? 'setup' : 'verify_otp',
                'expires_in_seconds' => config('access.otp_minutes') * 60];
        });
    }

    public function setup(string $token, string $email, string $password): array
    {
        return $this->withChallenge($token, function (User $user, stdClass $challenge) use ($email, $password) {
            if ($challenge->purpose !== 'setup' || $challenge->verified_at || $challenge->sent_at) {
                return $this->failure('INVALID_STEP', 'This challenge cannot accept setup details.', 409);
            }
            $this->validateNewPassword($user, $password);
            $this->reserveEmail($email, $user->id);
            DB::table('access_challenges')->where('id', $challenge->id)->update([
                'pending_email' => Crypt::encryptString($email), 'pending_password' => Hash::make($password), 'updated_at' => now(),
            ]);
            $this->sendOtp($user, $challenge, $email);
            $this->audit->record($user->id, 'account.setup_requested', 'user', (string) $user->id);

            return ['next_step' => 'verify_otp', 'expires_in_seconds' => config('access.otp_minutes') * 60];
        });
    }

    public function resend(string $token): array
    {
        return $this->withChallenge($token, function (User $user, stdClass $challenge) {
            if ($challenge->verified_at || ! $challenge->sent_at) {
                return $this->failure('INVALID_STEP', 'An OTP cannot be resent at this step.', 409);
            }
            if (Carbon::parse($challenge->sent_at)->addSeconds(config('access.resend_seconds'))->isFuture()) {
                return $this->failure('RESEND_TOO_SOON', 'Wait 60 seconds before requesting another code.', 429);
            }
            $email = $challenge->purpose === 'setup' ? Crypt::decryptString($challenge->pending_email) : $user->email;
            $this->sendOtp($user, $challenge, $email);

            return ['next_step' => 'verify_otp', 'expires_in_seconds' => config('access.otp_minutes') * 60];
        });
    }

    public function verify(string $token, string $otp): array
    {
        return $this->withChallenge($token, function (User $user, stdClass $challenge) use ($otp) {
            if (! $challenge->otp_hash || $challenge->verified_at) {
                return $this->failure('INVALID_STEP', 'This challenge is not awaiting an OTP.', 409);
            }
            if (! Hash::check($otp, $challenge->otp_hash)) {
                $user->otp_failures++;
                $this->audit->record($user->id, 'otp.failed', 'user', (string) $user->id);
                if ($user->otp_failures >= config('access.max_attempts')) {
                    $this->lock($user);
                }
                $user->save();

                return $this->failure('INVALID_OTP', 'The code could not be verified.', 422);
            }
            $user->otp_failures = 0;
            $user->save();
            $this->audit->record($user->id, 'otp.verified', 'user', (string) $user->id);
            if ($challenge->purpose === 'reset') {
                DB::table('access_challenges')->where('id', $challenge->id)->update([
                    'verified_at' => now(), 'otp_hash' => null, 'expires_at' => now()->addMinutes(config('access.otp_minutes')),
                    'updated_at' => now(),
                ]);

                return ['next_step' => 'set_new_password', 'expires_in_seconds' => config('access.otp_minutes') * 60];
            }
            if ($challenge->purpose === 'setup') {
                $email = Crypt::decryptString($challenge->pending_email);
                $this->reserveEmail($email, $user->id);
                $user->email = $email;
                $user->password = $challenge->pending_password;
                $user->must_change_password = false;
                $user->temporary_password_expires_at = null;
                $user->credential_version++;
                $this->audit->record($user->id, 'account.setup_completed', 'user', (string) $user->id,
                    ['email' => null], ['email' => $email]);
            }
            $user->email_verified_at ??= now();

            return $this->finishLogin($user);
        });
    }

    public function resetPassword(string $token, string $password): array
    {
        return $this->withChallenge($token, function (User $user, stdClass $challenge) use ($password) {
            if ($challenge->purpose !== 'reset' || ! $challenge->verified_at) {
                return $this->failure('OTP_REQUIRED', 'Verify the email code before choosing a new password.', 403);
            }
            $this->validateNewPassword($user, $password);
            $user->password = $password;
            $user->must_change_password = false;
            $user->temporary_password_expires_at = null;
            $user->email_verified_at ??= now();
            $user->credential_version++;
            $user->tokens()->delete();
            $this->audit->record($user->id, 'password.changed', 'user', (string) $user->id);

            return $this->finishLogin($user);
        });
    }

    public function logout(User $user): void
    {
        DB::transaction(function () use ($user) {
            $user->currentAccessToken()->delete();
            $this->audit->record($user->id, 'logout', 'user', (string) $user->id);
        });
    }

    public function invalidateChallenges(User $user): void
    {
        DB::table('access_challenges')->where('user_id', $user->id)->whereNull('consumed_at')->update([
            'consumed_at' => now(), 'otp_hash' => null, 'pending_password' => null, 'pending_email' => null, 'updated_at' => now(),
        ]);
    }

    public function revokeAccess(User $user): void
    {
        $user->tokens()->delete();
        DB::table('sessions')->where('user_id', $user->id)->delete();
        $this->invalidateChallenges($user);
        $user->credential_version++;
    }

    public function reserveEmail(string $email, int $exceptUser): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['email:'.$email]);
        if (User::whereRaw('lower(email) = ?', [$email])->where('id', '!=', $exceptUser)->exists()) {
            throw new AccessException('EMAIL_UNAVAILABLE', 'This email address is unavailable.', 422);
        }
    }

    private function validateNewPassword(User $user, string $password): void
    {
        if (strlen($password) > 72 || mb_strlen($password) < config('access.password_min')
            || strtolower($password) === strtolower($user->username) || Hash::check($password, $user->password)) {
            throw new AccessException('PASSWORD_NOT_ALLOWED', 'Choose a different password of at least 12 characters and no more than 72 bytes.', 422);
        }
    }

    private function finishLogin(User $user): array
    {
        $user->last_login_at = now();
        $user->login_failures = 0;
        $user->otp_failures = 0;
        $user->save();
        $this->invalidateChallenges($user);
        $expires = now()->addHours(config('access.token_hours'));
        $token = $user->createToken('PFMS login', ['access'], $expires);
        $this->audit->record($user->id, 'login.succeeded', 'user', (string) $user->id, null, ['token_id' => $token->accessToken->id]);

        return ['token' => $token->plainTextToken, 'token_type' => 'Bearer', 'expires_at' => $expires->toIso8601String(),
            'user' => (new AccessUserResource($user->load('role')))->resolve()];
    }

    private function available(User $user): ?AccessException
    {
        if ($user->status !== 'active') {
            $this->audit->record($user->id, 'login.suspended', 'user', (string) $user->id);

            return $this->failure('ACCOUNT_UNAVAILABLE', 'This account cannot sign in. Contact the System Administrator.', 403);
        }
        if ($user->locked_until?->isFuture()) {
            $this->audit->record($user->id, 'login.locked', 'user', (string) $user->id);

            return $this->failure('ACCOUNT_LOCKED', 'Too many attempts. Try again after the lockout period.', 429);
        }
        if ($user->locked_until) {
            $user->locked_until = null;
            $user->login_failures = 0;
            $user->otp_failures = 0;
            $user->save();
            $this->audit->record($user->id, 'account.lockout_expired', 'user', (string) $user->id);
        }

        return null;
    }

    private function lock(User $user): void
    {
        $user->locked_until = now()->addMinutes(config('access.lockout_minutes'));
        $this->invalidateChallenges($user);
        $this->audit->record($user->id, 'account.locked', 'user', (string) $user->id, null,
            ['locked_until' => $user->locked_until->toIso8601String()]);
        foreach (User::whereHas('role', fn ($query) => $query->where('name', 'system_administrator'))
            ->where('status', 'active')->whereNotNull('email_verified_at')->get() as $admin) {
            SendAccessMail::dispatch($admin->email, 'PFMS account lockout', 'Account '.$user->username.' was temporarily locked after repeated failed attempts.');
        }
    }

    private function sendOtp(User $user, stdClass $challenge, string $email): void
    {
        do {
            $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        } while ($challenge->otp_hash && Hash::check($otp, $challenge->otp_hash));
        DB::table('access_challenges')->where('id', $challenge->id)->update([
            'otp_hash' => Hash::make($otp), 'sent_at' => now(),
            'expires_at' => now()->addMinutes(config('access.otp_minutes')), 'updated_at' => now(),
        ]);
        SendAccessMail::dispatch($email, 'PFMS verification code', 'Your verification code is '.$otp.'. It expires in 10 minutes. Do not share it.');
        $this->audit->record($user->id, 'otp.sent', 'user', (string) $user->id);
    }

    private function withChallenge(string $token, callable $callback): array
    {
        return $this->transaction(function () use ($token, $callback) {
            $parts = explode('|', $token, 2);
            if (count($parts) !== 2 || ! Str::isUuid($parts[0])) {
                return $this->failure('INVALID_CHALLENGE', 'Sign in again to start a new verification.', 401);
            }
            $candidate = DB::table('access_challenges')->find($parts[0]);
            if (! $candidate || ! hash_equals($candidate->secret_hash, hash('sha256', $parts[1]))) {
                $this->audit->record(null, 'challenge.invalid', 'account');

                return $this->failure('INVALID_CHALLENGE', 'Sign in again to start a new verification.', 401);
            }
            $user = User::whereKey($candidate->user_id)->lockForUpdate()->firstOrFail();
            $challenge = DB::table('access_challenges')->where('id', $candidate->id)->lockForUpdate()->first();
            if ($error = $this->available($user)) {
                return $error;
            }
            if ($challenge->consumed_at || $challenge->credential_version !== $user->credential_version
                || Carbon::parse($challenge->expires_at)->isPast()
                || ($user->must_change_password && $user->temporary_password_expires_at?->isPast())) {
                $this->audit->record($user->id, 'challenge.rejected', 'user', (string) $user->id);

                return $this->failure('INVALID_CHALLENGE', 'This verification expired or was already used. Sign in again.', 401);
            }

            return $callback($user, $challenge);
        });
    }

    private function transaction(callable $callback): array
    {
        $result = DB::transaction($callback, 3);
        if ($result instanceof AccessException) {
            throw $result;
        }

        return $result;
    }

    private function failure(string $code, string $message, int $status): AccessException
    {
        return new AccessException($code, $message, $status);
    }
}
