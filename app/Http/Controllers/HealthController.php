<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

final class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        try {
            DB::select('select 1');

            return response()->json(['data' => ['status' => 'ok', 'database' => 'connected']]);
        } catch (Throwable) {
            return response()->json(['error' => [
                'code' => 'DATABASE_UNAVAILABLE',
                'message' => 'Database connectivity check failed.',
                'details' => (object) [],
            ]], 503);
        }
    }
}
