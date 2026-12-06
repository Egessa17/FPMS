<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AccessRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['username', 'email'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => strtolower(trim($this->input($field)))]);
            }
        }
    }

    public function rules(): array
    {
        $challenge = ['required', 'string', 'max:160'];
        $password = ['required', 'string', 'min:'.config('access.password_min'), 'max:72', 'confirmed'];

        return match ($this->route()->getName()) {
            'access.login' => ['username' => ['required', 'string', 'max:80'], 'password' => ['required', 'string', 'max:200']],
            'access.setup' => ['challenge_token' => $challenge, 'email' => ['required', 'email:rfc', 'max:254'], 'password' => $password],
            'access.verify' => ['challenge_token' => $challenge, 'otp' => ['required', 'string', 'regex:/^[0-9]{6}$/D']],
            'access.resend' => ['challenge_token' => $challenge],
            'access.reset' => ['challenge_token' => $challenge, 'password' => $password],
            'users.store' => ['name' => ['required', 'string', 'max:120'], 'role' => ['required', Rule::in(['administrator', 'director'])]],
            'users.regenerate', 'users.suspend', 'users.reactivate' => ['reason' => ['required', 'string', 'max:1000']],
            'users.email.request' => ['email' => ['required', 'email:rfc', 'max:254'], 'reason' => ['required', 'string', 'max:1000']],
            'users.email.decide' => ['decision' => ['required', Rule::in(['approved', 'rejected'])], 'reason' => ['required', 'string', 'max:1000']],
            default => [],
        };
    }
}
