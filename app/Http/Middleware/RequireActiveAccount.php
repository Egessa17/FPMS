<?php

namespace App\Http\Middleware;

use App\Exceptions\AccessException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireActiveAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || $user->status !== 'active' || $user->must_change_password || ! $user->email_verified_at
            || ! $user->currentAccessToken() || ! $user->tokenCan('access')) {
            throw new AccessException('UNAUTHENTICATED', 'A completed login is required.', 401);
        }

        return $next($request);
    }
}
