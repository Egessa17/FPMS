<?php

namespace App\Http\Middleware;

use App\Services\OperationsService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class ObserveOperations
{
    public function __construct(private OperationsService $operations) {}

    public static function headers(Request $request, Response $response): Response
    {
        if ($request->is('api/*')) {
            $response->headers->set('X-Content-Type-Options', 'nosniff');
            $response->headers->set('X-Frame-Options', 'DENY');
            $response->headers->set('Referrer-Policy', 'no-referrer');
            $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
            if (! $response->headers->has('Content-Security-Policy')) {
                $response->headers->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; base-uri 'none'");
            }
            $response->headers->set('Cache-Control', 'no-store, private');
            if ($request->isSecure()) {
                $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
            }
        }

        return $response;
    }

    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set('operations_started', hrtime(true));
        $blocked = false;
        if ($request->is('api/*')) {
            try {
                $blocked = $this->operations->ready() && $this->operations->blocked($request->ip() ?? '');
            } catch (Throwable) {
            }
        }
        $response = $blocked ? response()->json(['error' => ['code' => 'ADDRESS_BLOCKED', 'message' => 'Access from this address is temporarily restricted.', 'details' => (object) []]], 403) : $next($request);

        return self::headers($request, $response);
    }

    public function terminate(Request $request, Response $response): void
    {
        $start = $request->attributes->get('operations_started', hrtime(true));
        $this->operations->observe($request, $response, (int) round((hrtime(true) - $start) / 1000000));
    }
}
