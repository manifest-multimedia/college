<?php

use App\Http\Middleware\CheckElectionIpBlacklist;
use App\Http\Middleware\EnsureStudentIsActive;
use App\Http\Middleware\OfflineApiAuth;
use App\Http\Middleware\SyncUserRoles;
use App\Providers\CommunicationServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withProviders([
        CommunicationServiceProvider::class,
    ])
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->web(append: [
            SyncUserRoles::class,
            \App\Http\Middleware\EnsurePasswordIsChanged::class,
        ]);

        // Register Spatie middleware aliases
        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            'auth.offline.api' => OfflineApiAuth::class,
            'election.ip.blacklist' => CheckElectionIpBlacklist::class,
            'student.active' => EnsureStudentIsActive::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (\App\Exceptions\ExamUnavailable $exception, \Illuminate\Http\Request $request) {
            $headers = ['Cache-Control' => 'no-store, private'];
            if ($request->expectsJson()) {
                return response()->json(['message' => $exception->getMessage()], 409, $headers);
            }
            return response()->view('errors.exam-unavailable', [], 409, $headers);
        });
        $exceptions->report(function (\Throwable $exception) {
            if ($exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                && $exception->getStatusCode() < 500) {
                return;
            }
            app(\App\Services\Support\IncidentReporter::class)->report($exception);
        });
        $exceptions->dontFlash(['password', 'password_confirmation', 'current_password', 'api_key']);
    })->create();
