<?php

namespace Tests;

use App\Mail\AccessMessage;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;

trait AccessFixtures
{
    private function account(string $role = 'administrator', array $attributes = []): User
    {
        $this->seed(RolePermissionSeeder::class);

        return User::factory()->create(array_merge([
            'role_id' => Role::where('name', $role)->value('id'), 'password' => 'Synthetic password 42',
        ], $attributes));
    }

    private function token(User $user): string
    {
        return $user->createToken('Synthetic test', ['access'], now()->addHours(8))->plainTextToken;
    }

    private function api(string $method, string $path, array $data = [], ?string $token = null): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->json($method, '/api/v1'.$path, $data, ['Authorization' => $token ? 'Bearer '.$token : '', 'Accept' => 'application/json']);
    }

    private function code(?string $email = null): string
    {
        $messages = Mail::sent(AccessMessage::class, fn ($mail) => $mail->messageTitle === 'PFMS verification code' && (! $email || $mail->hasTo($email)));
        $mail = $messages->last();
        $this->assertNotNull($mail, 'An OTP email must be sent.');
        preg_match('/code is ([0-9]{6})/', $mail->messageBody, $matches);

        return $matches[1];
    }

    private function loginChallenge(User $user, string $password = 'Synthetic password 42'): string
    {
        return $this->api('POST', '/auth/login', ['username' => $user->username, 'password' => $password])
            ->assertOk()->json('data.challenge_token');
    }
}
