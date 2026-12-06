<?php

use App\Exceptions\AccessException;
use App\Exceptions\SetupException;
use App\Exceptions\ShiftException;
use App\Http\Middleware\NoStoreAccessResponses;
use App\Http\Middleware\ObserveOperations;
use App\Http\Middleware\RequireActiveAccount;
use App\Http\Middleware\RequirePersistentArtifacts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', api: __DIR__.'/../routes/api.php', apiPrefix: 'api/v1', commands: __DIR__.'/../routes/console.php', health: '/up')
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(ObserveOperations::class);
        if (env('TRUST_RENDER_PROXY', false)) {
            $middleware->trustProxies(at: '*', headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT);
        }
        $middleware->alias(['account.active' => RequireActiveAccount::class]);
        $middleware->api(append: [NoStoreAccessResponses::class, RequirePersistentArtifacts::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->respond(fn (Response $response) => ObserveOperations::headers(request(), $response));
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
        $exceptions->report(function (Throwable $exception) {
            // Never log SQL, bindings, request bodies, credentials or financial figures.
            Log::error('Application exception', ['type' => get_class($exception)]);

            return false;
        });
        $exceptions->render(function (Throwable $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }
            if ($exception instanceof OverflowException || ($exception instanceof InvalidArgumentException && str_contains($exception->getMessage(), 'Money must'))) {
                return response()->json(['error' => ['code' => 'AMOUNT_OUT_OF_RANGE', 'message' => 'The calculated amount exceeds the supported money range.', 'details' => (object) []]], 422);
            }
            if ($exception instanceof AccessException || $exception instanceof SetupException || $exception instanceof ShiftException) {
                return response()->json(['error' => ['code' => $exception->errorCode,
                    'message' => $exception->getMessage(), 'details' => (object) []]], $exception->status)
                    ->header('Cache-Control', 'no-store');
            }
            $status = match (true) {
                $exception instanceof ValidationException => 422,
                $exception instanceof AuthenticationException => 401,
                $exception instanceof AuthorizationException => 403,
                $exception instanceof HttpExceptionInterface => $exception->getStatusCode(),
                default => 500,
            };
            $code = match ($status) {
                401 => 'UNAUTHENTICATED', 403 => 'FORBIDDEN', 404 => 'NOT_FOUND', 405 => 'METHOD_NOT_ALLOWED',
                422 => 'VALIDATION_FAILED', 429 => 'TOO_MANY_REQUESTS', default => 'INTERNAL_ERROR',
            };
            $message = match ($status) {
                401 => 'Authentication is required.', 403 => 'This action is not allowed.',
                404 => 'The requested resource was not found.', 405 => 'This method is not allowed.',
                422 => 'The submitted data is invalid.', 429 => 'Too many requests. Try again later.',
                default => 'An unexpected error occurred.',
            };
            $headers = $exception instanceof HttpExceptionInterface ? $exception->getHeaders() : [];

            return response()->json(['error' => ['code' => $code, 'message' => $message,
                'details' => $exception instanceof ValidationException ? $exception->errors() : (object) []]], $status, $headers);
        });
    })->create();
