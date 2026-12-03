<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('subscriptions:expire', function () {
    $trials = DB::table('subscriptions')
        ->where('status', 'trialing')
        ->whereRaw('coalesce(trial_ends_at, ends_at) is not null')
        ->whereRaw('not (' . \App\Support\Subscriptions::graceSql('coalesce(trial_ends_at, ends_at)') . ')')
        ->update(['status' => 'expired', 'updated_at' => now()]);

    $pastDue = DB::table('subscriptions')
        ->where('status', 'active')
        ->whereNotNull('ends_at')
        ->whereRaw('not (' . \App\Support\Subscriptions::graceSql() . ')')
        ->update(['status' => 'past_due', 'updated_at' => now()]);

    $this->info("Pruebas que pasaron a solo lectura: {$trials}. Suscripciones que pasaron a solo lectura: {$pastDue}.");
})->purpose('Marca en solo lectura las suscripciones que pasaron el plazo para pagar');

Schedule::command('subscriptions:expire')->hourly();

Artisan::command('billing:dunning', function () {
    $bajas = \App\Support\Cancellations::runDue();
    \App\Support\Addons::expireDue();
    $done = \App\Support\Dunning::run();
    $cuadre = \App\Support\SaasEvents::reconcile();
    $this->info("Bajas pedidas que terminaron: {$bajas}. Planes vencidos revisados: {$done['revisadas']}. Cobros intentados: {$done['cobros']}. Avisos: {$done['avisos']}. Cancelados: {$done['canceladas']}. Ingresos mensuales corregidos: {$cuadre}.");
})->purpose('Cobra los planes vencidos con la tarjeta guardada, avisa a las empresas y cancela las que pasaron el plazo');

Schedule::command('billing:dunning')->hourly()->withoutOverlapping();

Artisan::command('tenants:retention', function () {
    $borradas = \App\Support\TenantDeletion::runDue();
    $this->info("Empresas borradas desde la consola que cumplieron su plazo: {$borradas}.");

    if (!\App\Support\DataRetention::config()['enabled']) {
        $this->info('El borrado de datos de empresas dadas de baja está apagado (se enciende en la consola, Cobros).');

        return;
    }

    $done = \App\Support\DataRetention::run();
    $this->info("Empresas avisadas: {$done['avisos']}. Empresas con datos borrados: {$done['borradas']}.");
})->purpose('Avisa y, pasado el plazo, borra los datos personales de las empresas dadas de baja (si está encendido)');

Schedule::command('tenants:retention')->dailyAt('04:20')->withoutOverlapping();

Artisan::command('billing:sync', function () {
    $links = \App\Support\PaymentLinks::checkPending();
    $plans = \App\Support\PlanBilling::syncAll();
    $this->info("Links de pago revisados con la pasarela: {$links}. Planes revisados: {$plans}.");
})->purpose('Consulta a Mercado Pago los pagos en línea y los cobros de planes que no hayan avisado');

Schedule::command('billing:sync')->everyFifteenMinutes()->withoutOverlapping();

Artisan::command('invoices:retry', function () {
    $done = \App\Support\Invoicing::retryPending(200);
    $this->info("Comprobantes reenviados o consultados: {$done['sent']}. Bajas consultadas: {$done['voids']}.");
})->purpose('Vuelve a enviar al proveedor de facturación los comprobantes pendientes y consulta las bajas en proceso');

Schedule::command('invoices:retry')->everyTenMinutes()->withoutOverlapping();

Artisan::command('billing:documents', function () {
    $sent = \App\Support\PlanInvoices::retryPending(200);
    $this->info("Boletas y facturas del plan reenviadas o consultadas: {$sent}.");
})->purpose('Vuelve a enviar a SUNAT las boletas y facturas de los planes que quedaron pendientes');

Schedule::command('billing:documents')->everyTenMinutes()->withoutOverlapping();

Artisan::command('exports:run', function () {
    $done = \App\Support\DataExports::runPending();
    $this->info("Archivos de datos preparados: {$done['run']}. Archivos vencidos borrados: {$done['removed']}.");
})->purpose('Prepara los archivos con todos los datos que quedaron en cola y borra los que vencieron');

Schedule::command('exports:run')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('messages:send', function () {
    if (!\App\Support\Messaging::ready()) {
        $this->warn(\App\Support\Messaging::NOT_READY);

        return;
    }

    \App\Support\TenantJobs::forEachTenant(\App\Models\Tenant::where('status', 'active')->with('settings')->get(), fn ($tenant) => \App\Support\Messaging::generate($tenant, true));

    $campaigns = \App\Support\Campaigns::dispatchDue();
    $automations = \App\Support\Automations::runDue();
    $surveys = \App\Support\Surveys::sendDue();
    $done = \App\Support\Messaging::process(null, 200);
    $this->info("Campañas que salieron: {$campaigns}. Automatizaciones: {$automations}. Encuestas: {$surveys}. Enviados: {$done['sent']}. Con error: {$done['failed']}. No enviados: {$done['not_sent']}.");
})->purpose('Arma los recordatorios y envía los mensajes pendientes o programados');

Schedule::command('messages:send')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('webhooks:send', function () {
    if (!\App\Support\ApiKeys::ready()) {
        $this->warn(\App\Support\ApiKeys::NOT_READY);

        return;
    }

    $done = \App\Support\Webhooks::process(null, 300);
    $this->info("Avisos entregados: {$done['sent']}. Con error (se reintentan con más espera): {$done['failed']}.");
})->purpose('Envía los avisos de webhooks pendientes y reintenta los que fallaron, con una espera cada vez mayor');

Schedule::command('webhooks:send')->everyMinute()->withoutOverlapping();

Artisan::command('appointments:confirmations', function () {
    $count = \App\Support\TenantJobs::forEachTenant(\App\Models\Tenant::where('status', 'active')->with('settings')->get(), function ($tenant) {
        \App\Support\Confirmations::process($tenant);
        \App\Support\Notifier::upcomingAbsences($tenant);
    });

    $this->info("Empresas revisadas: {$count}.");
})->purpose('Revisa las citas sin confirmar (avisa o libera según la regla) y las ausencias próximas');

Schedule::command('appointments:confirmations')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('customers:stages', function () {
    if (!\App\Support\CustomerStages::automatic()) {
        $this->warn('Falta actualizar la base de datos: ejecuta php artisan migrate.');

        return;
    }

    $moved = 0;
    \App\Support\TenantJobs::forEachTenant(\App\Models\Tenant::where('status', 'active')->with('settings')->get(), function ($tenant) use (&$moved) {
        $moved += \App\Support\CustomerStages::refresh($tenant);
    });

    $this->info("Clientes que cambiaron de columna: {$moved}.");
})->purpose('Ubica a cada cliente en la columna del tablero que corresponde a su historia');

Schedule::command('customers:stages')->dailyAt('03:10')->withoutOverlapping();

Artisan::command('notifications:due', function () {
    $count = \App\Support\TenantJobs::forEachTenant(\App\Models\Tenant::where('status', 'active')->with(['settings', 'activeSubscription.plan'])->get(), fn ($tenant) => \App\Support\DueNotices::run($tenant, true));

    $this->info("Empresas revisadas: {$count}.");
})->purpose('Avisa controles por vencer, fichas en borrador, tope del plan y suscripción por vencer');

Schedule::command('notifications:due')->hourlyAt(7)->withoutOverlapping();

Artisan::command('sessions:prune', function () {
    $deleted = \App\Support\Sessions::prune();
    $this->info("Sesiones vencidas borradas: {$deleted}.");
})->purpose('Borra las sesiones (tokens de ingreso) que ya vencieron');

Schedule::command('sessions:prune')->dailyAt('03:40')->withoutOverlapping();

Artisan::command('db:demo {--agregar : Solo suma los ejemplos nuevos, sin borrar nada} {--force : No pregunta antes de borrar}', function () {
    if (app()->isProduction()) {
        $this->error('Los datos de muestra no se cargan en producción.');

        return 1;
    }

    if ($this->option('agregar')) {
        $this->call('migrate', ['--force' => true]);
        $this->call('db:seed', ['--class' => \Database\Seeders\DemoExtrasSeeder::class, '--force' => true]);
        $this->info('Listo: se sumaron los ejemplos nuevos. No se borró nada de lo que ya tenías.');

        return 0;
    }

    $database = config('database.connections.' . config('database.default') . '.database');
    $this->newLine();
    $this->warn("Esto BORRA toda la base \"{$database}\" y la vuelve a crear desde cero.");
    $this->line('Se pierde todo lo que hayas creado o cambiado a mano: empresas, clientes, citas, ventas, cajas, mensajes y configuración.');
    $this->line('Queda solo con los datos de muestra.');
    $this->newLine();
    $this->line('Si solo quieres los ejemplos nuevos sin borrar nada, cancela y usa: php artisan db:demo --agregar');
    $this->newLine();

    if (!$this->option('force') && !$this->confirm('¿Borrar todo y volver a crear la base?', false)) {
        $this->info('No se borró nada.');

        return 1;
    }

    $this->call('migrate:fresh', ['--force' => true, '--seed' => true]);
    $this->info('Base lista con los datos de muestra.');
})->purpose('Vuelve a crear la base local con los datos de muestra (migrate:fresh --seed, borra todo), o con --agregar solo suma los ejemplos nuevos');

Artisan::command('seguridad:sin-codigo', function () {
    \App\Models\PlatformSetting::put(['mfa_platform' => false]);
    \App\Support\PlatformLook::forget();
    $users = \App\Models\User::whereNull('tenant_id')->get()->filter(fn ($user) => $user->isPlatformUser());
    $unlocked = 0;

    if (\App\Support\AccountSecurity::ready()) {
        foreach ($users as $user) {
            if ($user->locked_until || $user->failed_logins || $user->mfa_mode === 'required') {
                $user->forceFill(['failed_logins' => 0, 'locked_until' => null, 'mfa_mode' => $user->mfa_mode === 'required' ? null : $user->mfa_mode])->saveQuietly();
                $unlocked++;
            }
        }
    }

    \App\Support\Audit::log(request(), 'platform.codes_off', [
        'before' => [],
        'after'  => ['mfa_platform' => false],
    ]);

    $this->info("Listo: las cuentas de la plataforma ya entran sin código. Cuentas desbloqueadas o sin código obligatorio: {$unlocked}.");
    $this->line('Las empresas quedan como estaban. Vuelve a encender el código en la consola cuando el correo funcione.');
})->purpose('Emergencia: apaga el código al entrar de las cuentas de la plataforma (superadmin y soporte) y las desbloquea');

Artisan::command('integrations:watch', function () {
    $avisos = 0;

    foreach (\App\Support\GatewayWebhooks::due() as $row) {
        \App\Support\GatewayWebhooks::retry($row, fn (\Illuminate\Http\Request $req) => app(\App\Http\Controllers\Api\PaymentController::class)->processWebhook($req, $row->provider, $row->owner_key));
        $avisos++;
    }

    $confirmados = \App\Support\PaymentLinks::checkConfirming();
    $pasadas = \App\Support\Assistant::sweep();
    $this->info("Avisos de pasarelas reintentados: {$avisos}. Pagos por confirmar revisados: {$confirmados}. Conversaciones de WhatsApp pasadas a una persona por tiempo: {$pasadas}.");
})->purpose('Reintenta los avisos de Culqi, Mercado Pago e Izipay que fallaron y pasa a una persona las conversaciones que nadie respondió a tiempo');

Schedule::command('integrations:watch')->everyMinute()->withoutOverlapping();

Artisan::command('billing:card-expiry', function () {
    $done = \App\Support\CardExpiry::run();
    $this->info("Empresas avisadas por tarjeta del plan por vencer o vencida: {$done['avisos']}.");
})->purpose('Avisa a las empresas cuya tarjeta del plan vence en los próximos 30 días o ya venció');

Schedule::command('billing:card-expiry')->dailyAt('09:10')->withoutOverlapping();
