<?php

use App\Http\Middleware\JwtMiddleware;
use App\Http\Middleware\LogRequestMiddleware;
use App\Http\Middleware\RoleMiddleware;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            $routeFiles = glob(base_path('routes/api/*.php'));
            foreach ($routeFiles as $file) {
                \Illuminate\Support\Facades\Route::middleware('api')
                    ->prefix('api/v1')
                    ->group($file);
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'jwt.auth'   => JwtMiddleware::class,
            'role'       => RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'log.request' => LogRequestMiddleware::class,
        ]);

        $middleware->api(prepend: [
            LogRequestMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->renderable(function (\Illuminate\Validation\ValidationException $e, $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors'  => $e->errors(),
                    'code'    => 422,
                ], 422);
            }
        });

        $exceptions->renderable(function (\Illuminate\Auth\AuthenticationException $e, $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthenticated',
                    'code'    => 401,
                ], 401);
            }
        });

        $exceptions->renderable(function (\Illuminate\Database\Eloquent\ModelNotFoundException $e, $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                $model = class_basename($e->getModel());
                return response()->json([
                    'success' => false,
                    'message' => "{$model} not found",
                    'code'    => 404,
                ], 404);
            }
        });

        $exceptions->renderable(function (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e, $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Route not found',
                    'code'    => 404,
                ], 404);
            }
        });

        $exceptions->renderable(function (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException $e, $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden',
                    'code'    => 403,
                ], 403);
            }
        });

        $exceptions->renderable(function (\Spatie\Permission\Exceptions\UnauthorizedException $e, $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success'              => false,
                    'message'              => "Vous n'avez pas la permission nécessaire pour effectuer cette action.",
                    'required_permissions' => $e->getRequiredPermissions(),
                    'code'                 => 403,
                ], 403);
            }
        });

        $exceptions->renderable(function (\Tymon\JWTAuth\Exceptions\TokenExpiredException $e, $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Token has expired',
                    'code'    => 401,
                ], 401);
            }
        });

        $exceptions->renderable(function (\Tymon\JWTAuth\Exceptions\TokenInvalidException $e, $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Token is invalid',
                    'code'    => 401,
                ], 401);
            }
        });

        $exceptions->renderable(function (\Tymon\JWTAuth\Exceptions\JWTException $e, $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Token is absent or malformed',
                    'code'    => 401,
                ], 401);
            }
        });

        // Any other HTTP exception (abort(422), 429 from the rate limiter…)
        // keeps its own status and headers (Retry-After) instead of a 500.
        $exceptions->renderable(function (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e, $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                $status = $e->getStatusCode();
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage() ?: (\Symfony\Component\HttpFoundation\Response::$statusTexts[$status] ?? 'Error'),
                    'code'    => $status,
                ], $status, $e->getHeaders());
            }
        });

        // Catch-all: any exception not matched above (e.g. a misconfigured
        // guard, a missing relation, a third-party package error) must still
        // surface a specific, identifiable message instead of Laravel's
        // generic "Server Error" — that string alone gives no way to find
        // the actual bug. File/line/trace are added only when app.debug is on.
        $exceptions->renderable(function (\Throwable $e, $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                $payload = [
                    'success'   => false,
                    'message'   => $e->getMessage() ?: class_basename($e),
                    'exception' => class_basename($e),
                    'code'      => 500,
                ];
                if (config('app.debug')) {
                    $payload['file']  = $e->getFile() . ':' . $e->getLine();
                    $payload['trace'] = collect($e->getTrace())->take(8)->toArray();
                }
                return response()->json($payload, 500);
            }
        });
    })->create();
