<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
    }

    public function boot(): void
    {
        \App\Support\Webhooks::listen();
        foreach ([\App\Models\Service::class, \App\Models\Branch::class, \App\Models\Professional::class, \App\Models\ProfessionalSchedule::class, \App\Models\ServiceCategory::class, \App\Models\TenantSetting::class] as $model) {
            $model::saved(fn ($row) => \App\Support\Marketplace::touch($row->tenant_id));
            $model::deleted(fn ($row) => \App\Support\Marketplace::touch($row->tenant_id));
        }
        \App\Models\Tenant::saved(fn (\App\Models\Tenant $tenant) => \App\Support\Marketplace::touch($tenant->id));

        \Illuminate\Support\Facades\Mail::extend('mailapi', fn (array $config) => new \App\Support\Mail\ApiTransport($config));

        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, fn () => \App\Support\DemoBusinesses::current() ? false : null);
        \Illuminate\Support\Facades\Http::globalRequestMiddleware(function ($request) {
            if (\App\Support\DemoBusinesses::current()) {
                throw new \Illuminate\Http\Client\ConnectionException(\App\Support\DemoBusinesses::BLOCKED);
            }

            return $request;
        });

        \Laravel\Sanctum\Sanctum::authenticateAccessTokensUsing(fn ($token, bool $valid) => \App\Support\Sessions::check($token, $valid));

        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\ConnectionEstablished::class, fn ($event) => \App\Support\Rls::apply($event->connection));
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionRolledBack::class, fn ($event) => \App\Support\Rls::apply($event->connection));
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Console\Events\CommandStarting::class, fn ($event) => \App\Support\DatabaseOwner::useFor($event->command));
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Console\Events\CommandStarting::class, fn ($event) => \App\Support\Rls::commandStarted($event->command));
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Console\Events\CommandFinished::class, fn () => \App\Support\Rls::commandFinished());
        \App\Support\TenantJobs::register();
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Queue\Events\JobProcessing::class, fn ($event) => \App\Support\RlsAudit::job($event->job));
        \Illuminate\Support\Facades\Event::listen([\Illuminate\Queue\Events\JobProcessed::class, \Illuminate\Queue\Events\JobExceptionOccurred::class], fn () => \App\Support\RlsAudit::finish());

        $tooMany = fn (string $message) => fn () => response()->json(['message' => $message, 'code' => 'TOO_MANY_REQUESTS'], 429);

        RateLimiter::for('public-booking-read', fn (Request $request) => Limit::perMinute(90)
            ->by('read|' . \App\Support\VisitorIp::of($request))
            ->response($tooMany('Estás consultando muy seguido. Espera un minuto y vuelve a intentar.')));

        RateLimiter::for('public-booking-write', fn (Request $request) => Limit::perHour(10)
            ->by('write|' . $request->route('slug') . '|' . $request->ip())
            ->response($tooMany('Ya se hicieron varias reservas desde esta conexión. Espera una hora o comunícate con la empresa.')));

        RateLimiter::for('demo-panel', fn (Request $request) => Limit::perHour(max(1, (int) \App\Support\DemoBusinesses::settings()['per_hour']))
            ->by('demo-panel|' . \App\Support\VisitorIp::of($request))
            ->response($tooMany('Ya abriste varios paneles de ejemplo desde esta conexión. Espera una hora o crea tu cuenta gratis.')));

        RateLimiter::for('review-link', fn (Request $request) => Limit::perHour(5)
            ->by('review-link|' . \App\Support\VisitorIp::of($request))
            ->response($tooMany('Ya pediste varios enlaces desde esta conexión. Espera una hora y vuelve a intentar.')));

        RateLimiter::for('register-tenant', fn (Request $request) => array_filter([
            Limit::perMinute(max(1, (int) config('services.signup.per_minute_ip', 5)))
                ->by('signup-ip-minute|' . $request->ip())
                ->response($tooMany('Hiciste varios intentos de registro seguidos. Espera un minuto y vuelve a intentarlo.')),
            Limit::perHour(max(1, (int) config('services.signup.per_hour_ip', 20)))
                ->by('signup-ip-hour|' . $request->ip())
                ->response($tooMany('Se hicieron muchos registros desde esta conexión. Espera una hora o escríbenos para ayudarte.')),
            is_string($request->input('email')) && trim($request->input('email')) !== ''
                ? Limit::perHour(max(1, (int) config('services.signup.per_hour_email', 5)))
                    ->by('signup-email|' . mb_strtolower(trim($request->input('email'))))
                    ->response($tooMany('Hubo muchos intentos de registro con este correo. Espera una hora o escríbenos para ayudarte.'))
                : null,
        ]));

        RateLimiter::for('account', fn (Request $request) => Limit::perMinute(max(60, (int) config('security.rate.account_per_minute', 600)))
            ->by('account|' . ($request->user()?->getAuthIdentifier() ?? $request->ip()))
            ->response($tooMany('Se hicieron demasiadas solicitudes seguidas desde tu cuenta. Espera un minuto y vuelve a intentar.')));

        RateLimiter::for('portal', fn (Request $request) => [
            Limit::perMinute(max(30, (int) config('security.rate.portal_per_minute', 240)))
                ->by('portal|' . ($request->user()?->getAuthIdentifier() ?? $request->ip()))
                ->response($tooMany('Estás haciendo muchas consultas seguidas. Espera un minuto y vuelve a intentar.')),
            Limit::perMinute(max(60, (int) config('security.rate.portal_per_minute', 240) * 2))
                ->by('portal-ip|' . $request->ip())
                ->response($tooMany('Estás haciendo muchas consultas seguidas. Espera un minuto y vuelve a intentar.')),
        ]);

        RateLimiter::for('public-api-ip', fn (Request $request) => Limit::perMinute(max(60, (int) config('security.rate.public_api_ip_per_minute', 300)))
            ->by('public-api-ip|' . $request->ip())
            ->response($tooMany('Se hicieron demasiadas solicitudes desde esta conexión. Espera un minuto y vuelve a intentar.')));

        RateLimiter::for('password-forgot', fn (Request $request) => array_filter([
            Limit::perMinute(5)->by('forgot-ip|' . $request->ip())
                ->response($tooMany('Pediste varios enlaces seguidos. Espera un minuto y vuelve a intentar.')),
            is_string($request->input('email')) && trim($request->input('email')) !== ''
                ? Limit::perHour(max(1, (int) config('security.rate.forgot_per_hour_email', 5)))
                    ->by('forgot-email|' . hash('sha256', mb_strtolower(trim($request->input('email')))))
                    ->response($tooMany('Ya pediste varios enlaces para este correo. Espera una hora o revisa tu bandeja de entrada y la carpeta de spam.'))
                : null,
        ]));
    }
}
