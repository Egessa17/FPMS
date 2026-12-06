<?php

namespace Tests\Feature;

use App\Mail\AccessMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AccessFixtures;
use Tests\TestCase;

class UserAccessTest extends TestCase
{
    use AccessFixtures, RefreshDatabase;

    #[DataProvider('financialRoles')]
    public function test_financial_roles_cannot_manage_users(string $role): void
    {
        $user = $this->account($role);
        $token = $this->token($user);
        $this->api('GET', '/users', [], $token)->assertForbidden();
        $this->api('POST', '/users', ['name' => 'Test', 'role' => 'director'], $token)->assertForbidden();
        $this->api('POST', '/users/'.$user->id.'/regenerate-password', ['reason' => 'Test'], $token)->assertForbidden();
        $this->api('POST', '/users/'.$user->id.'/suspend', ['reason' => 'Test'], $token)->assertForbidden();
        $this->api('POST', '/users/'.$user->id.'/reactivate', ['reason' => 'Test'], $token)->assertForbidden();
        $this->api('POST', '/users/'.$user->id.'/email-change-requests', ['email' => 'new@example.com', 'reason' => 'Test'], $token)->assertForbidden();
        $this->assertDatabaseCount('users', 1);
    }

    public static function financialRoles(): array
    {
        return [['administrator'], ['director']];
    }

    public function test_provisioning_validates_role_and_returns_secrets_only_once(): void
    {
        $admin = $this->account('system_administrator');
        $token = $this->token($admin);
        $this->api('POST', '/users', [], $token)->assertUnprocessable();
        $this->api('POST', '/users', ['name' => 'Test', 'role' => 'system_administrator'], $token)->assertUnprocessable();
        $created = $this->api('POST', '/users', ['name' => 'Synthetic Director', 'role' => 'director'], $token)->assertCreated();
        $id = $created->json('data.user.id');
        $this->api('GET', '/users/'.$id, [], $token)->assertOk()->assertJsonMissingPath('data.password')
            ->assertJsonMissingPath('data.temporary_password')->assertJsonMissingPath('data.credential_version');
        $this->api('GET', '/users', [], $token)->assertOk()->assertDontSee($created->json('data.temporary_password'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.created', 'actor_id' => $admin->id, 'subject_id' => (string) $id]);
    }

    public function test_suspension_and_regeneration_revoke_tokens_and_pending_challenges(): void
    {
        Mail::fake();
        $admin = $this->account('system_administrator');
        $user = $this->account();
        $adminToken = $this->token($admin);
        $userToken = $this->token($user);
        $challenge = $this->loginChallenge($user);
        $otp = $this->code();
        $this->api('POST', '/users/'.$user->id.'/suspend', ['reason' => 'Synthetic suspension'], $adminToken)->assertOk();
        $this->api('GET', '/auth/me', [], $userToken)->assertUnauthorized();
        $this->api('POST', '/auth/otp/verify', ['challenge_token' => $challenge, 'otp' => $otp])->assertForbidden();
        $this->api('POST', '/auth/login', ['username' => $user->username, 'password' => 'Synthetic password 42'])->assertForbidden();
        $this->api('POST', '/users/'.$user->id.'/reactivate', ['reason' => 'Synthetic reactivation'], $adminToken)->assertOk();
        $this->api('GET', '/auth/me', [], $userToken)->assertUnauthorized();
        $this->api('POST', '/auth/otp/verify', ['challenge_token' => $challenge, 'otp' => $otp])->assertUnauthorized();
        $userToken = $this->token($user->fresh());
        $challenge = $this->loginChallenge($user->fresh());
        $reset = $this->api('POST', '/users/'.$user->id.'/regenerate-password', ['reason' => 'Synthetic reset'], $adminToken)->assertOk();
        $this->api('GET', '/auth/me', [], $userToken)->assertUnauthorized();
        $this->api('POST', '/auth/otp/verify', ['challenge_token' => $challenge, 'otp' => $this->code()])->assertUnauthorized();
        $this->api('POST', '/auth/login', ['username' => $user->username, 'password' => 'Synthetic password 42'])->assertUnauthorized();
        $this->loginChallenge($user->fresh(), $reset->json('data.temporary_password'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'password.regenerated', 'actor_id' => $admin->id]);
        $this->assertCount(3, Mail::sent(AccessMessage::class, fn ($mail) => $mail->hasTo($user->email) && $mail->messageTitle === 'PFMS verification code'));
    }

    public function test_email_change_requires_director_then_new_email_verification(): void
    {
        Mail::fake();
        $admin = $this->account('system_administrator');
        $director = $this->account('director');
        $user = $this->account();
        $oldEmail = $user->email;
        $adminToken = $this->token($admin);
        $directorToken = $this->token($director);
        $userToken = $this->token($user);
        $created = $this->api('POST', '/users/'.$user->id.'/email-change-requests',
            ['email' => 'CHANGED@example.com', 'reason' => 'Synthetic request'], $adminToken)->assertCreated();
        $id = $created->json('data.id');
        $this->assertSame($oldEmail, $user->fresh()->email);
        $this->api('POST', '/email-change-requests/'.$id.'/decision', ['decision' => 'approved', 'reason' => 'Verified'], $adminToken)->assertForbidden();
        $this->api('POST', '/email-change-requests/'.$id.'/decision', ['decision' => 'approved', 'reason' => 'Verified'], $directorToken)
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $this->api('POST', '/email-change-requests/'.$id.'/decision', ['decision' => 'rejected', 'reason' => 'Late decision'], $directorToken)->assertConflict();
        $this->assertSame('changed@example.com', $user->fresh()->email);
        $this->assertNull($user->fresh()->email_verified_at);
        $this->api('GET', '/auth/me', [], $userToken)->assertUnauthorized();
        Mail::assertSent(AccessMessage::class, fn ($mail) => $mail->hasTo($oldEmail) && $mail->messageTitle === 'PFMS email address changed');
        $challenge = $this->loginChallenge($user->fresh());
        $this->api('POST', '/auth/otp/verify', ['challenge_token' => $challenge, 'otp' => $this->code('changed@example.com')])
            ->assertOk()->assertJsonPath('data.user.email_verified', true);
        $this->assertDatabaseHas('audit_logs', ['action' => 'email_change.approved', 'actor_id' => $director->id]);
        $this->assertStringNotContainsString('changed@example.com', DB::table('email_change_requests')->find($id)->new_email);
    }

    public function test_email_change_rejection_keeps_original_email_and_access(): void
    {
        Mail::fake();
        $admin = $this->account('system_administrator');
        $director = $this->account('director');
        $user = $this->account();
        $userToken = $this->token($user);
        $id = $this->api('POST', '/users/'.$user->id.'/email-change-requests', ['email' => 'rejected@example.com', 'reason' => 'Test'], $this->token($admin))
            ->assertCreated()->json('data.id');
        $this->api('POST', '/email-change-requests/'.$id.'/decision', ['decision' => 'rejected', 'reason' => 'Not verified'], $this->token($director))->assertOk();
        $this->assertSame($user->email, $user->fresh()->email);
        $this->api('GET', '/auth/me', [], $userToken)->assertOk();
        Mail::assertNotSent(AccessMessage::class, fn ($mail) => $mail->messageTitle === 'PFMS email address changed');
    }

    public function test_director_cannot_approve_their_own_email_change(): void
    {
        Mail::fake();
        $admin = $this->account('system_administrator');
        $director = $this->account('director');
        $id = $this->api('POST', '/users/'.$director->id.'/email-change-requests',
            ['email' => 'director-new@example.com', 'reason' => 'Test'], $this->token($admin))->assertCreated()->json('data.id');
        $this->api('POST', '/email-change-requests/'.$id.'/decision',
            ['decision' => 'approved', 'reason' => 'Test'], $this->token($director))->assertForbidden();
        $this->assertDatabaseHas('email_change_requests', ['id' => $id, 'status' => 'pending']);
        $this->assertCount(1, Mail::sent(AccessMessage::class, fn ($mail) => $mail->hasTo($director->email) && $mail->messageTitle === 'PFMS email change awaiting approval'));
    }

    public function test_duplicate_and_stale_email_requests_and_used_emails_are_rejected(): void
    {
        Mail::fake();
        $admin = $this->account('system_administrator');
        $director = $this->account('director');
        $user = $this->account();
        $token = $this->token($admin);
        $this->api('POST', '/users/'.$user->id.'/email-change-requests', ['email' => strtoupper($director->email), 'reason' => 'Test'], $token)
            ->assertUnprocessable()->assertJsonPath('error.code', 'EMAIL_UNAVAILABLE');
        $payload = ['email' => 'pending@example.com', 'reason' => 'Test'];
        $id = $this->api('POST', '/users/'.$user->id.'/email-change-requests', $payload, $token)->assertCreated()->json('data.id');
        $this->api('POST', '/users/'.$user->id.'/email-change-requests', $payload, $token)->assertConflict();
        $this->api('POST', '/users/'.$user->id.'/regenerate-password', ['reason' => 'Reset'], $token)->assertOk();
        $this->api('POST', '/email-change-requests/'.$id.'/decision', ['decision' => 'approved', 'reason' => 'Test'], $this->token($director))
            ->assertConflict()->assertJsonPath('error.code', 'STALE_EMAIL_CHANGE');
        $this->assertSame($user->email, $user->fresh()->email);
        Mail::assertSent(AccessMessage::class, 1);
    }

    public function test_account_list_and_sessions_expose_only_safe_metadata(): void
    {
        $admin = $this->account('system_administrator');
        $user = $this->account();
        $userToken = $this->token($user);
        $token = $this->token($admin);
        $this->api('GET', '/users/'.$user->id.'/sessions', [], $token)->assertOk()->assertDontSee($userToken)
            ->assertJsonMissingPath('data.0.token')->assertJsonStructure(['data' => [['id', 'last_used_at', 'expires_at']]]);
        $this->api('POST', '/users/'.$admin->id.'/suspend', ['reason' => 'Test'], $token)->assertForbidden();
        $this->api('GET', '/users')->assertUnauthorized();
        $this->api('GET', '/users/999999', [], $token)->assertNotFound();
        $this->api('GET', '/email-change-requests', [], $this->token($user))->assertForbidden();
    }

    public function test_all_new_tables_are_protected_and_no_password_or_otp_is_audited(): void
    {
        Mail::fake();
        $user = $this->account();
        $challenge = $this->loginChallenge($user);
        $otp = $this->code();
        $this->api('POST', '/auth/otp/verify', ['challenge_token' => $challenge, 'otp' => $otp])->assertOk();
        foreach (DB::table('audit_logs')->get() as $row) {
            foreach (['before', 'after', 'reason'] as $field) {
                if ($row->$field) {
                    $plain = Crypt::decryptString($row->$field);
                    $this->assertStringNotContainsString('Synthetic password 42', $plain);
                    $this->assertStringNotContainsString($otp, $plain);
                    $this->assertStringNotContainsString($challenge, $plain);
                }
            }
        }
        $this->assertSame([], DB::select("SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND NOT rowsecurity"));
        Mail::assertSent(AccessMessage::class, 1);
    }
}
