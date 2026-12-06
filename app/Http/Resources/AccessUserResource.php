<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AccessUserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'name' => $this->name, 'username' => $this->username,
            'email' => $this->email, 'email_verified' => $this->email_verified_at !== null,
            'role' => $this->role?->name, 'status' => $this->status,
            'must_change_password' => $this->must_change_password,
            'failed_login_attempts' => $this->login_failures,
            'failed_otp_attempts' => $this->otp_failures,
            'locked_until' => $this->locked_until?->toIso8601String(),
            'last_login_at' => $this->last_login_at?->toIso8601String(),
        ];
    }
}
