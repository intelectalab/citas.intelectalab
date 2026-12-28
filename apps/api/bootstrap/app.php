<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(\App\Http\Middleware\AllowTenantSiteOrigins::class);
        $middleware->prepend(\App\Http\Middleware\AssignRequestId::class);
        $middleware->alias([
            'staff' => \App\Http\Middleware\EnsureStaffAccount::class,
            'customer' => \App\Http\Middleware\EnsureCustomerAccount::class,
            'module' => \App\Http\Middleware\EnsureModuleEnabled::class,
            'saas' => \App\Http\Middleware\EnsurePlatformStaff::class,
            'perm' => \App\Http\Middleware\EnsurePermission::class,
            'plan' => \App\Http\Middleware\EnsurePlanPaid::class,
            'gift-guess' => \App\Http\Middleware\LimitGiftCardGuesses::class,
            'idempotent' => \App\Http\Middleware\Idempotency::class,
        ]);
        $middleware->prependToGroup('api', \App\Http\Middleware\SetTenantContext::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\EnsureTenantRecords::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\EnsureDemoSafe::class);
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->context(fn () => array_filter(['request_id' => \App\Support\ApiErrors::requestId()]));
        $exceptions->shouldRenderJsonWhen(fn ($request) => $request->is('api/*') || $request->expectsJson());
        $exceptions->map(fn (\Illuminate\Database\QueryException $e) => \App\Support\RouteIds::notFound($e) ?? $e);
        $exceptions->render(fn (\Illuminate\Auth\AuthenticationException $e, $request) => \App\Support\Sessions::response($request));
        $exceptions->render(function (\Illuminate\Database\QueryException $e) {
            if (str_contains($e->getMessage(), 'appointments_no_overlap')) {
                return response()->json(['message' => 'Ese horario se acaba de ocupar: otra persona agendó a ese profesional a la misma hora. Elige otro horario.', 'code' => 'SLOT_TAKEN'], 409);
            }

            if (str_contains($e->getMessage(), 'appointments_buffer_overlap')) {
                return response()->json(['message' => 'Ese horario choca con el tiempo de preparación o limpieza de otra cita del mismo profesional. Elige otro horario.', 'code' => 'SLOT_TAKEN'], 409);
            }

            return null;
        });
        $exceptions->reportable(fn (\Throwable $e) => \App\Support\ErrorLogs::capture($e));
        $exceptions->respond(fn ($response) => \App\Support\ErrorMessages::apply($response));
    })->create();
