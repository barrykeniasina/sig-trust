<?php

use App\Http\Middleware\AuthenticateTerminal;
use App\Http\Middleware\CorrelationId;
use App\Http\Middleware\RequireRole;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'attendance/api',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'kiosk' => AuthenticateTerminal::class,
            'role' => RequireRole::class,
            'perm' => \App\Http\Middleware\RequirePermission::class,
            'in_scope' => \App\Http\Middleware\EmployeeInScope::class,
        ]);
        $middleware->append(CorrelationId::class);
        // After the session is open, before any permission check.
        $middleware->web(append: [\App\Http\Middleware\ViewAs::class]);
        // JSON API: never redirect unauthenticated requests.
        $middleware->redirectGuestsTo(fn () => null);
        // The gateway terminates TLS and speaks FastCGI directly (HTTPS=on).
        $middleware->trustProxies(at: []);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => true);
        // Stable error codes without internals (plan section 9).
        $exceptions->render(function (\Illuminate\Database\Eloquent\ModelNotFoundException|\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e) {
            return response()->json(['error' => 'NOT_FOUND'], 404);
        });
        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            if ($e->getStatusCode() === 419) {
                return response()->json(['error' => 'CSRF_TOKEN_INVALID'], 419);
            }
        });
    })->create();
