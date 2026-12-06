<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequirePersistentArtifacts
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('hosting.artifacts_enabled') && $request->routeIs('invoices.attach', 'invoices.download', 'reports.export', 'reports.download', 'payroll.payslip', 'operations.pdf')) {
            return response()->json(['error' => ['code' => 'DEMO_FILES_DISABLED', 'message' => 'Uploads and file exports are deferred on this hosted demo. Use the on-screen records and reports.', 'details' => (object) []]], 503);
        }

        return $next($request);
    }
}
