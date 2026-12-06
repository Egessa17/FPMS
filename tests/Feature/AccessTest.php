<?php

namespace Tests\Feature;

use App\Jobs\SendAccessMail;
use App\Mail\AccessMessage;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\AccessFixtures;
use Tests\TestCase;

class AccessTest extends TestCase
{
    use AccessFixtures, RefreshDatabase;

    public function test_first_login_commits_password_and_email_only_after_otp(): void
    {
        Mail::fake();
        $admin = $this->account('system_administrator');
        $created = $this->api('POST', '/users', ['name' => 'Synthetic User', 'role' => 'administrator', 'status' => 'suspended'], $this->token($admin))
            ->assertCreated()->assertJsonPath('data.user.status', 'active');
        $user = User::find($created->json('data.user.id'));
        $temporary = $created->json('data.temporary_password');
        $challenge = $this->loginChallenge($user, $temporary);
        $this->api('GET', '/auth/me', [], $challenge)->assertUnauthorized();
        $this->api('POST', '/auth/setup', ['challenge_token' => $challenge, 'email' => 'synthetic@example.com',
            'password' => 'Permanent password 42', 'password_confirmation' => 'Permanent password 42'])->assertOk();
        $this->assertNull($user->fresh()->email);
        $this->assertTrue(Hash::check($temporary, $user->fresh()->password));
        $response = $this->api('POST', '/auth/otp/verify', ['challenge_token' => $challenge, 'otp' => $this->code()])
            ->assertOk()->assertJsonPath('data.user.email_verified', true);
        $this->assertTrue(Hash::check('Permanent password 42', $user->fresh()->password));
        $this->assertFalse($user->fresh()->must_change_password);
        $this->api('GET', '/auth/me', [], $response->json('data.token'))->assertOk();
        $this->api('POST', '/auth/otp/verify', ['challenge_token' => $challenge, 'otp' => $this->code()])->assertUnauthorized();
        Mail::assertSent(AccessMessage::class, 1);
    }

    public function test_normal_login_requires_otp_and_tokens_expire_or_logout(): void
    {
        Mail::fake();
        $this->freezeTime();
        $user = $this->account();
        $challenge = $this->loginChallenge($user);
        $this->api('GET', '/auth/me')->assertUnauthorized();
        $response = $this->api('POST', '/auth/otp/verify', ['challenge_token' => $challenge, 'otp' => $this->code()])->assertOk();
        $token = $response->json('data.token');
        $this->api('GET', '/auth/me', [], $token)->assertOk();
        $this->travel(8)->hours();
        $this->travel(1)->seconds();
        $this->api('GET', '/auth/me', [], $token)->assertUnauthorized();
        $challenge = $this->loginChallenge($user);
        $token = $this->api('POST', '/auth/otp/verify', ['challenge_token' => $challenge, 'otp' => $this->code()])->json('data.token');
        $this->api('POST', '/auth/logout', [], $token)->assertOk();
        $this->api('GET', '/auth/me', [], $token)->assertUnauthorized();
        $this->assertDatabaseHas('audit_logs', ['action' => 'logout', 'actor_id' => $user->id]);
        Mail::assertSent(AccessMessage::class, 2);
    }

    public function test_wrong_password_lockout_is_audited_and_expires(): void
    {
        Mail::fake();
        $this->freezeTime();
        $admin = $this->account('system_administrator');
        $user = $this->account();
        for ($i = 0; $i < 5; $i++) {
            $this->api('POST', '/auth/login', ['username' => $user->username, 'password' => 'wrong'])->assertUnauthorized();
        }
        $this->assertSame(5, $user->fresh()->login_failures);
        $this->api('POST', '/auth/login', ['username' => $user->username, 'password' => 'Synthetic password 42'])
            ->assertStatus(429)->assertJsonPath('error.code', 'ACCOUNT_LOCKED');
        $this->assertDatabaseHas('audit_logs', ['action' => 'account.locked', 'actor_id' => $user->id]);
        Mail::assertSent(AccessMessage::class, fn ($mail) => $mail->hasTo($admin->email) && $mail->messageTitle === 'PFMS account lockout');
        $this->travel(16)->minutes();
        $this->loginChallenge($user);
        $this->assertSame(0, $user->fresh()->login_failures);
    }

    public function test_wrong_otp_attempts_survive_new_challenges_and_lock_the_account(): void
    {
        Mail::fake();
        $this->freezeTime();
        $user = $this->account();
        for ($i = 0; $i < 5; $i++) {
            $this->travel(61)->seconds();
            $challenge = $this->loginChallenge($user);
            $wrong = $this->code() === '000000' ? '111111' : '000000';
            $this->api('POST', '/auth/otp/verify', ['challenge_token' => $challenge, 'otp' => $wrong])
                ->assertUnprocessable()->assertJsonPath('error.code', 'INVALID_OTP');
        }
        $this->assertSame(5, $user->fresh()->otp_failures);
        $this->api('POST', '/auth/otp/verify', ['challenge_token' => $challenge, 'otp' => $this->code()])->assertStatus(429);
        Mail::assertSent(AccessMessage::class, 5);
    }

    public function test_expired_otp_and_temporary_password_are_rejected(): void
    {
        Mail::fake();
        $this->freezeTime();
        $user = $this->account();
        $challenge = $this->loginChallenge($user);
        $otp = $this->code();
        $this->travel(11)->minutes();
        $this->api('POST', '/auth/otp/verify', ['challenge_token' => $challenge, 'otp' => $otp])->assertUnauthorized();
        $user->forceFill(['must_change_password' => true, 'temporary_password_expires_at' => now()->subSecond()])->save();
        $this->api('POST', '/auth/login', ['username' => $user->username, 'password' => 'Synthetic password 42'])
            ->assertUnauthorized()->assertJsonPath('error.code', 'TEMPORARY_PASSWORD_EXPIRED');
        Mail::assertSent(AccessMessage::class, 1);
    }

    public function test_resend_waits_one_minute_and_invalidates_previous_code(): void
    {
        Mail::fake();
        $this->freezeTime();
        $user = $this->account();
        $challenge = $this->loginChallenge($user);
        $oldCode = $this->code();
        $this->api('POST', '/auth/login', ['username' => $user->username, 'password' => 'Synthetic password 42'])
            ->assertStatus(429)->assertJsonPath('error.code', 'RESEND_TOO_SOON');
        $this->api('POST', '/auth/otp/resend', ['challenge_token' => $challenge])->assertStatus(429);
        $this->travel(61)->seconds();
        $this->api('POST', '/auth/otp/resend', ['challenge_token' => $challenge])->assertOk();
        $this->api('POST', '/auth/otp/verify', ['challenge_token' => $challenge, 'otp' => $oldCode])->assertUnprocessable();
        $this->api('POST', '/auth/otp/verify', ['challenge_token' => $challenge, 'otp' => $this->code()])->assertOk();
        Mail::assertSent(AccessMessage::class, 2);
    }

    public function test_password_reset_requires_otp_then_new_password_and_cannot_be_replayed(): void
    {
        Mail::fake();
        $user = $this->account('administrator', ['must_change_password' => true, 'temporary_password_expires_at' => now()->addDay()]);
        $challenge = $this->loginChallenge($user);
        $payload = ['challenge_token' => $challenge, 'password' => 'New synthetic password', 'password_confirmation' => 'New synthetic password'];
        $this->api('POST', '/auth/password/reset', $payload)->assertForbidden();
        $this->api('POST', '/auth/otp/verify', ['challenge_token' => $challenge, 'otp' => $this->code()])
            ->assertOk()->assertJsonPath('data.next_step', 'set_new_password')->assertJsonMissingPath('data.token');
        $this->api('POST', '/auth/password/reset', $payload)->assertOk()->assertJsonStructure(['data' => ['token']]);
        $this->assertTrue(Hash::check('New synthetic password', $user->fresh()->password));
        $this->api('POST', '/auth/password/reset', $payload)->assertUnauthorized();
        Mail::assertSent(AccessMessage::class, 1);
    }

    public function test_setup_rejects_short_mismatched_reused_and_username_passwords(): void
    {
        Mail::fake();
        $user = $this->account('administrator', ['email' => null, 'email_verified_at' => null,
            'must_change_password' => true, 'temporary_password_expires_at' => now()->addDay()]);
        $challenge = $this->loginChallenge($user);
        foreach (['short', 'Synthetic password 42', $user->username] as $password) {
            $this->api('POST', '/auth/setup', ['challenge_token' => $challenge, 'email' => 'setup@example.com',
                'password' => $password, 'password_confirmation' => $password])->assertUnprocessable();
        }
        $this->api('POST', '/auth/setup', ['challenge_token' => $challenge, 'email' => 'setup@example.com',
            'password' => 'Valid synthetic password', 'password_confirmation' => 'different'])->assertUnprocessable();
        $this->assertNull($user->fresh()->email);
        Mail::assertNothingSent();
    }

    public function test_missing_invalid_inputs_and_tampered_challenges_are_rejected(): void
    {
        Mail::fake();
        $this->api('POST', '/auth/login')->assertUnprocessable()->assertJsonValidationErrors(['username', 'password'], 'error.details');
        $this->api('POST', '/auth/otp/verify', ['challenge_token' => 'bad', 'otp' => '123456'])->assertUnauthorized();
        $user = $this->account();
        $challenge = $this->loginChallenge($user);
        $this->api('POST', '/auth/otp/verify', ['challenge_token' => $challenge.'tampered', 'otp' => $this->code()])->assertUnauthorized();
        $this->api('POST', '/auth/otp/verify', ['challenge_token' => $challenge, 'otp' => '123'])->assertUnprocessable();
        Mail::assertSent(AccessMessage::class, 1);
    }

    public function test_access_mail_jobs_are_encrypted_in_the_database_queue(): void
    {
        config(['queue.default' => 'database']);
        DB::transaction(fn () => SendAccessMail::dispatch('synthetic@example.com', 'Synthetic test', 'Synthetic secret 654321'));
        $payload = DB::table('jobs')->value('payload');
        $this->assertNotNull($payload);
        $this->assertStringNotContainsString('654321', $payload);
        $this->assertStringNotContainsString('synthetic@example.com', $payload);
    }

    public function test_bootstrap_is_one_time_and_does_not_display_the_password(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $this->artisan('pfms:bootstrap-admin', ['username' => 'syntheticadmin'])
            ->expectsQuestion('Temporary password (will not be displayed)', 'Synthetic temporary 42')
            ->expectsOutput('System Administrator created. Complete first-login setup before the temporary password expires.')->assertSuccessful();
        $this->artisan('pfms:bootstrap-admin', ['username' => 'anotheradmin'])->assertFailed();
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('users', ['username' => 'syntheticadmin', 'must_change_password' => true, 'email' => null]);
    }
}
