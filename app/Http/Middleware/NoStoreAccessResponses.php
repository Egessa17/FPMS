<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class NoStoreAccessResponses
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! $request->is('api/v1/health')) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
