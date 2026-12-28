<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('subscriptions:expire', function () {
    $trials = DB::table('subscriptions')
        ->where('status', \App\Enums\SubscriptionStatus::Trialing->value)
        ->whereRaw('coalesce(trial_ends_at, ends_at) is not null')
        ->whereRaw('not (' . \App\Support\Subscriptions::graceSql('coalesce(trial_ends_at, ends_at)') . ')')
        ->update(['status' => \App\Enums\SubscriptionStatus::Expired->value, 'updated_at' => now()]);

    $pastDue = DB::table('subscriptions')
        ->where('status', \App\Enums\SubscriptionStatus::Active->value)
        ->whereNotNull('ends_at')
        ->whereRaw('not (' . \App\Support\Subscriptions::graceSql() . ')')
        ->update(['status' => \App\Enums\SubscriptionStatus::PastDue->value, 'updated_at' => now()]);

    $this->info("Pruebas que pasaron a solo lectura: {$trials}. Suscripciones que pasaron a solo lectura: {$pastDue}.");
})->purpose('Marca en solo lectura las suscripciones que pasaron el plazo para pagar');

Schedule::command('subscriptions:expire')->hourly();

Artisan::command('billing:dunning', function () {
    $bajas = \App\Support\Cancellations::runDue();
    \App\Support\Addons::retire();
    \App\Support\Addons::expireDue();
    \App\Support\Courtesies::warn();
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

Artisan::command('marketplace:proyectar {empresa? : id o nombre corto de una empresa}', function () {
    $empresa = (string) $this->argument('empresa');
    $ids = $empresa !== ''
        ? DB::table('tenants')->where(\Illuminate\Support\Str::isUuid($empresa) ? 'id' : 'slug', $empresa)->pluck('id')->all()
        : DB::table('tenant_settings')->whereRaw("(marketplace->>'published')::boolean IS TRUE")->pluck('tenant_id')
            ->merge(DB::table('marketplace_listings')->pluck('tenant_ref'))->unique()->values()->all();

    foreach ($ids as $id) {
        \App\Support\Marketplace::project($id);
    }
    $this->info('Fichas del marketplace revisadas: ' . count($ids) . '.');
})->purpose('Vuelve a copiar al marketplace las fichas de las empresas publicadas y quita las que ya no deben verse');

Schedule::command('marketplace:proyectar')->dailyAt('03:40')->withoutOverlapping();

Artisan::command('billing:sync', function () {
    $links = \App\Support\PaymentLinks::checkPending();
    $plans = \App\Support\PlanBilling::syncAll();
    $this->info("Links de pago revisados con la pasarela: {$links}. Planes revisados: {$plans}.");
})->purpose('Consulta a Mercado Pago los pagos en línea y los cobros de planes que no hayan avisado');

Schedule::command('billing:sync')->everyFifteenMinutes()->withoutOverlapping();

Artisan::command('invoices:retry', function () {
    $done = \App\Support\Invoicing::retryPending(200);
    $copies = \App\Support\InvoiceFiles::sweep();
    $this->info("Comprobantes reenviados o consultados: {$done['sent']}. Bajas consultadas: {$done['voids']}. Archivos guardados: {$copies}.");
})->purpose('Vuelve a enviar al proveedor de facturación los comprobantes pendientes, consulta las bajas en proceso y guarda la copia de sus archivos');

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

Artisan::command('reports:send', function () {
    $done = \App\Support\ReportSchedules::runDue();
    $this->info("Reportes enviados por correo: {$done['sent']}. Con error: {$done['failed']}. Detenidos: {$done['stopped']}.");
})->purpose('Prepara y envía por correo los reportes programados que ya tocan');

Schedule::command('reports:send')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('platform-reports:send', function () {
    $done = \App\Support\PlatformSavedReports::runDue();
    $this->info("Reportes de la consola enviados: {$done['sent']}. Con error: {$done['failed']}. Detenidos: {$done['stopped']}.");
})->purpose('Envía por correo los reportes de la consola que ya tocan');

Schedule::command('platform-reports:send')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('messages:send', function () {
    \App\Support\TenantJobs::forEachTenant(\App\Models\Tenant::where('status', 'active')->whereNotIn('id', \App\Support\Backups\Restorer::pausedTenants())->with('settings')->get(), fn ($tenant) => \App\Support\Messaging::generate($tenant, true));

    $campaigns = \App\Support\Campaigns::dispatchDue();
    $automations = \App\Support\Automations::runDue();
    $surveys = \App\Support\Surveys::sendDue();
    $done = \App\Support\Messaging::process(null, 200);
    \App\Support\MessageCharges::sweep();
    $this->info("Campañas que salieron: {$campaigns}. Automatizaciones: {$automations}. Encuestas: {$surveys}. Enviados: {$done['sent']}. Con error: {$done['failed']}. No enviados: {$done['not_sent']}.");
})->purpose('Arma los recordatorios y envía los mensajes pendientes o programados');

Schedule::command('messages:send')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('gift-cards:deliver', function () {
    $sent = \App\Support\OnlineGiftCards::deliverDue();
    $this->info("Gift cards entregadas: {$sent}.");
})->purpose('Envía por correo las gift cards compradas en línea cuya fecha de entrega llegó');

Schedule::command('gift-cards:deliver')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('automations:steps', function () {
    $done = \App\Support\Flows\FlowEngine::runDue();
    $winners = \App\Support\Campaigns::decideWinners();
    $this->info("Personas que entraron: {$done['entered']}. Pasos hechos: {$done['steps']}. Pruebas A/B decididas: {$winners}.");
})->purpose('Avanza las automatizaciones por pasos y termina las pruebas A/B de campañas');

Schedule::command('automations:steps')->everyMinute()->withoutOverlapping(10);

Artisan::command('platform:growth', function () {
    $campaigns = \App\Support\PlatformGrowth\PlatformCampaigns::runDue();
    $flows = \App\Support\PlatformGrowth\PlatformFlows::runDue();
    $sent = \App\Support\PlatformGrowth\Sender::process();
    $this->info("Campañas de la plataforma que salieron: {$campaigns}. Entraron a automatizaciones: {$flows['entered']}. Pasos: {$flows['steps']}. Mensajes revisados: {$sent}.");
})->purpose('Envía las campañas de la plataforma y avanza sus automatizaciones');

Schedule::command('platform:growth')->everyMinute()->withoutOverlapping(10);

Artisan::command('webhooks:send', function () {
    $done = \App\Support\Webhooks::process(null, 300);
    $this->info("Avisos entregados: {$done['sent']}. Con error (se reintentan con más espera): {$done['failed']}.");
})->purpose('Envía los avisos de webhooks pendientes y reintenta los que fallaron, con una espera cada vez mayor');

Schedule::command('webhooks:send')->everyMinute()->withoutOverlapping();

Artisan::command('appointments:confirmations', function () {
    $count = \App\Support\TenantJobs::forEachTenant(\App\Models\Tenant::where('status', 'active')->whereNotIn('id', \App\Support\Backups\Restorer::pausedTenants())->with('settings')->get(), function ($tenant) {
        \App\Support\Confirmations::process($tenant);
        \App\Support\Notifier::upcomingAbsences($tenant);
    });

    $this->info("Empresas revisadas: {$count}.");
})->purpose('Revisa las citas sin confirmar (avisa o libera según la regla) y las ausencias próximas');

Schedule::command('appointments:confirmations')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('waitlist:advance', function () {
    \App\Support\SlotHolds::prune();

    $count = \App\Support\TenantJobs::forEachTenant(\App\Models\Tenant::where('status', 'active')->whereNotIn('id', \App\Support\Backups\Restorer::pausedTenants())->with('settings')->get(), function ($tenant) {
        \App\Support\Waitlist::advance($tenant);
    });

    $this->info("Empresas revisadas: {$count}.");
})->purpose('Pasa la oferta de la lista de espera a la siguiente persona cuando la anterior no respondió a tiempo, y borra los horarios apartados que vencieron');

Schedule::command('waitlist:advance')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('customers:stages', function () {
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

Artisan::command('notifications:prune', function () {
    $deleted = \App\Support\Notifier::prune();
    $this->info("Avisos antiguos borrados: {$deleted}.");
})->purpose('Borra los avisos de la campana leídos hace más de 90 días y los no leídos de más de 180 días');

Schedule::command('notifications:prune')->dailyAt('03:50')->withoutOverlapping();

Artisan::command('platform-inbox:prune', function () {
    $this->info('Conversaciones de venta borradas: ' . \App\Support\PlatformInbox\Conversations::prune() . '.');
})->purpose('Borra las conversaciones de venta sin mensajes desde hace más meses que los elegidos en la consola');

Schedule::command('platform-inbox:prune')->dailyAt('04:20')->withoutOverlapping();

Artisan::command('crm:tareas', function () {
    $this->info('Avisos enviados: ' . \App\Support\LeadTasks::remind() . '.');
})->purpose('Avisa a cada responsable sus tareas de interesados vencidas y de hoy');

Schedule::command('crm:tareas')->dailyAt('08:00')->timezone('America/Lima')->withoutOverlapping();

Artisan::command('crm:demostraciones', function () {
    $this->info('Avisos enviados: ' . \App\Support\DemoRequests::escalate() . '.');
})->purpose('Avisa a los administradores si nadie atendió un pedido de demostración');

Schedule::command('crm:demostraciones')->everyTenMinutes()->withoutOverlapping();

Artisan::command('exchange-rates:fetch', function () {
    if (!\App\Support\ExchangeRates::provider()) {
        $this->warn('No hay un proveedor del tipo de cambio conectado: cada empresa lo escribe a mano en Configuración → Moneda.');

        return;
    }

    $saved = 0;
    \App\Support\TenantJobs::forEachTenant(\App\Models\Tenant::where('status', 'active')->get(), function ($tenant) use (&$saved) {
        $saved += \App\Support\ExchangeRates::fetch($tenant);
    });

    $this->info("Tipos de cambio guardados: {$saved}.");
})->purpose('Trae el tipo de cambio del día de cada moneda para cada empresa, si hay un proveedor conectado');

Schedule::command('exchange-rates:fetch')->dailyAt('09:05')->timezone('America/Lima')->withoutOverlapping();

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

Artisan::command('plataforma:clave {--revisar : Solo avisa si alguna cuenta sigue con la contraseña de prueba}', function () {
    $pending = \App\Support\PlatformPassword::pending();

    if (!$pending) {
        $this->info('Las cuentas de la plataforma ya tienen su propia contraseña.');

        return 0;
    }

    if ($this->option('revisar')) {
        $this->warn("{$pending} cuenta(s) de la plataforma siguen con la contraseña de prueba. Cámbiala con: php artisan plataforma:clave");

        return 1;
    }

    try {
        $changed = \App\Support\PlatformPassword::ensure($this, true);
    } catch (\RuntimeException $e) {
        $this->error($e->getMessage());

        return 1;
    }

    $this->info("Listo: se cambió la contraseña de {$changed} cuenta(s) de la plataforma.");

    return 0;
})->purpose('Cambia la contraseña de prueba de las cuentas de la plataforma (la toma de PLATFORM_ADMIN_PASSWORD o la pide)');

Artisan::command('seguridad:sin-codigo', function () {
    \App\Models\PlatformSetting::put(['mfa_platform' => false]);
    \App\Support\PlatformLook::forget();
    $users = \App\Models\User::whereNull('tenant_id')->get()->filter(fn ($user) => $user->isPlatformUser());
    $unlocked = 0;

    foreach ($users as $user) {
        if ($user->locked_until || $user->failed_logins || $user->mfa_mode === 'required') {
            $user->forceFill(['failed_logins' => 0, 'locked_until' => null, 'mfa_mode' => $user->mfa_mode === 'required' ? null : $user->mfa_mode])->saveQuietly();
            $unlocked++;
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
        \App\Support\Queues::onHigh(new \App\Jobs\RetryPaymentWebhookJob($row->id), fn () => \App\Support\GatewayWebhooks::retry($row, fn (\Illuminate\Http\Request $req) => app(\App\Http\Controllers\Api\PaymentController::class)->processWebhook($req, $row->provider, $row->owner_key)));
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

Artisan::command('tenants:backup', function () {
    $hechos = 0;
    $saltados = 0;
    $fallidos = 0;

    $tenants = \App\Support\Rls::bypass(fn () => \App\Models\Tenant::where('status', 'active')->whereNull('deleted_at')->orderBy('created_at')->get());

    foreach ($tenants as $tenant) {
        try {
            \App\Support\Backups\TenantBackups::sweep($tenant);
            $backup = \App\Support\Backups\TenantBackups::request($tenant, null, \App\Models\Backup::AUTO, false);
            \App\Support\Rls::asTenant($tenant->id, fn () => \App\Support\Backups\TenantBackups::execute($backup->id));
            $hechos++;
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $saltados++;
        } catch (\Throwable $e) {
            report($e);
            $fallidos++;
        }

        try {
            \App\Support\Backups\TenantBackups::prune($tenant);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    $plataforma = 'hecho';

    try {
        \App\Support\Backups\PlatformBackups::sweep();
        $backup = \App\Support\Backups\PlatformBackups::request(null, \App\Models\Backup::AUTO, false);
        \App\Support\Backups\PlatformBackups::execute($backup->id);

        if (\App\Support\Rls::bypass(fn () => \App\Models\Backup::find($backup->id)?->status) !== \App\Models\Backup::READY) {
            $plataforma = 'con error';
        }

        \App\Support\Backups\PlatformBackups::prune();
    } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
        $plataforma = 'saltado porque ya había uno en curso';
    } catch (\Throwable $e) {
        report($e);
        $plataforma = 'con error';
    }

    $copia = 'apagada';
    $avisoClave = \App\Support\Backups\OffsiteCopy::keyWarning();

    if ($avisoClave) {
        $this->warn($avisoClave);
    }

    try {
        if (\App\Support\Backups\OffsiteCopy::enabled()) {
            $subida = \App\Support\Backups\OffsiteCopy::pushPending();
            $copia = "{$subida['uploaded']} subidas, {$subida['failed']} con error";
            \App\Support\Backups\OffsiteCopy::prune();
        }
    } catch (\Throwable $e) {
        report($e);
        $copia = 'con error';
    }
    $this->info("Respaldos automáticos hechos: {$hechos}. Empresas saltadas porque ya tenían un respaldo en curso: {$saltados}. Con error: {$fallidos}. Respaldo de la plataforma: {$plataforma}. Copia fuera del servidor: {$copia}.");
})->purpose('Hace el respaldo automático de cada empresa activa y de la plataforma, y borra los que pasan del límite');

Artisan::command('backups:restore-from-copy {--list : Muestra las copias que hay fuera del servidor} {--id= : Número de la copia que se va a restaurar} {--key= : Clave de la aplicación (APP_KEY) con la que se hizo la copia, si este servidor tiene otra} {--force : No pide confirmación} {--bucket= : Bucket del almacenamiento, si este servidor todavía no tiene las claves (o BACKUPS_S3_BUCKET)} {--region= : Región del almacenamiento (o BACKUPS_S3_REGION)} {--endpoint= : Dirección del almacenamiento si no es Amazon (o BACKUPS_S3_ENDPOINT)} {--path-style : El almacenamiento usa rutas tipo MinIO (o BACKUPS_S3_PATH_STYLE=true)} {--access-key= : Clave de acceso del almacenamiento (o BACKUPS_S3_KEY)} {--secret-key= : Clave secreta del almacenamiento (o BACKUPS_S3_SECRET)}', function () {
    try {
        $guardadas = \App\Support\Backups\OffsiteCopy::ensure([
            'bucket'     => $this->option('bucket'),
            'region'     => $this->option('region'),
            'endpoint'   => $this->option('endpoint'),
            'path_style' => $this->option('path-style') ? 'true' : null,
            'key'        => $this->option('access-key'),
            'secret'     => $this->option('secret-key'),
        ]);
    } catch (\RuntimeException $e) {
        $this->error($e->getMessage());

        return 1;
    }

    if ($guardadas) {
        $this->info($guardadas);
    }

    if (!\App\Support\Backups\OffsiteCopy::enabled()) {
        $this->error(\App\Support\Backups\OffsiteCopy::locked() ? \App\Support\Backups\OffsiteCopy::LOCKED : \App\Support\Backups\OffsiteCopy::OFF . ' O pásalas aquí con --bucket, --access-key y --secret-key (o con las variables BACKUPS_S3_BUCKET, BACKUPS_S3_KEY y BACKUPS_S3_SECRET).');

        return 1;
    }

    $aviso = \App\Support\Backups\OffsiteCopy::keyWarning();

    if ($aviso) {
        $this->warn($aviso);
    }

    try {
        if ($this->option('list')) {
            $copias = \App\Support\Backups\OffsiteCopy::entries();

            if (!$copias) {
                $this->info('No hay copias fuera del servidor todavía.');

                return 0;
            }

            $this->table(['Fecha', 'De', 'Número', 'Tamaño', 'Archivos', 'Se abre con'], array_map(fn ($c) => [
                \Illuminate\Support\Carbon::parse($c['created_at'])->timezone('America/Lima')->format('d/m/Y H:i'),
                $c['scope'] === 'platform' ? 'Plataforma' : ($c['tenant_name'] ?? $c['tenant_id']),
                $c['id'],
                \App\Support\Backups\TenantBackups::size((int) ($c['size_bytes'] ?? 0)),
                empty($c['encrypted']) ? 'sin cifrar (copia antigua)' : 'cifrados',
                match (true) {
                    empty($c['key_id'])                                          => 'sin dato',
                    $c['key_id'] === \App\Support\Backups\Vault::keyId()          => 'la clave de hoy',
                    \App\Support\Backups\Vault::opens($c['key_id']) === true      => 'la clave anterior (APP_PREVIOUS_KEYS)',
                    default                                                        => 'otra clave: pásala con --key',
                },
            ], $copias));

            return 0;
        }

        $id = trim((string) $this->option('id'));

        if ($id === '') {
            $this->error('Pasa --list para ver las copias o --id=NÚMERO para restaurar una.');

            return 1;
        }

        $entry = \App\Support\Backups\OffsiteCopy::find($id);

        if (!$entry) {
            $this->error('No hay ninguna copia con ese número. Usa --list para verlas.');

            return 1;
        }

        $platform = $entry['scope'] === 'platform';
        $name = $platform ? 'la plataforma' : 'la empresa «' . ($entry['tenant_name'] ?? $entry['tenant_id']) . '»';

        if (!$platform && !\App\Support\Rls::bypass(fn () => \Illuminate\Support\Facades\DB::table('tenants')->where('id', $entry['tenant_id'])->whereNull('deleted_at')->exists())) {
            $this->error("La empresa «" . ($entry['tenant_name'] ?? $entry['tenant_id']) . "» no existe en este servidor con el mismo identificador. No se hizo ningún cambio: esta copia solo sirve para una empresa que sigue existiendo aquí. Si se perdió el servidor entero, primero hay que recuperar la copia completa de la base de datos; restaurar la plataforma no vuelve a crear empresas.");

            return 1;
        }

        $fecha = \Illuminate\Support\Carbon::parse($entry['created_at'])->timezone('America/Lima')->format('d/m/Y H:i');
        $this->line("Se va a restaurar {$name} como estaba el {$fecha}. Se perderá lo que se hizo después. Antes se guardará un respaldo de cómo está ahora.");

        if (!$this->option('force') && !$this->confirm('¿Restaurar esta copia?', false)) {
            $this->warn('No se cambió nada.');

            return 1;
        }

        $actor = \App\Support\Backups\OffsiteCopy::actor();

        if (!$actor) {
            $this->error('No hay ningún superadmin en este servidor para firmar la restauración.');

            return 1;
        }

        $backup = \App\Support\Backups\OffsiteCopy::bring($entry, $this->option('key') ?: null);
        $result = \App\Support\Backups\Restorer::restoreFor($backup->id, $actor->id);

        if (!$result || !empty($result['error'])) {
            $this->error('No se pudo restaurar: ' . ($result['error'] ?? 'la restauración no empezó.'));

            return 1;
        }

        $this->info("Listo: se restauró {$name} como estaba el {$fecha}.");

        return 0;
    } catch (\Throwable $e) {
        $this->error($e instanceof \RuntimeException ? $e->getMessage() : 'No se pudo leer la copia: ' . $e->getMessage());

        return 1;
    }
})->purpose('Baja una copia de respaldo guardada fuera del servidor y la restaura en una empresa o plataforma que ya existe en este servidor (para un técnico)');

Schedule::command('tenants:backup')->dailyAt('03:30')->timezone('America/Lima')->withoutOverlapping();

Artisan::command('pitr:aviso {mensaje}', function () {
    $to = (string) \App\Models\PlatformSetting::value('support_email');

    if ($to === '') {
        $this->error('No hay correo de soporte en la consola de la plataforma: no se envió el aviso.');

        return 1;
    }

    $body = '<p>Hola:</p><p>' . e($this->argument('mensaje')) . '</p>'
        . '<p>Mientras se arregla, siguen los respaldos de cada empresa de todas las noches, pero no se puede volver la base completa a un minuto exacto.</p>';

    if (!\App\Support\PlatformMail::trySend($to, 'Aviso: falla la copia continua de la base', $body)) {
        $this->error('No se pudo enviar el aviso: revisar el correo de la plataforma en la consola.');

        return 1;
    }

    $this->info('Aviso enviado a ' . \App\Support\PlatformMail::mask($to) . '.');

    return 0;
})->purpose('Avisa por correo al soporte de la plataforma que la copia continua de la base (PITR) está fallando');

Artisan::command('pitr:s3-env {--dias=14 : Días hacia atrás que se guardan}', function () {
    $config = \App\Support\Backups\OffsiteCopy::config();

    if (!$config) {
        $this->error(\App\Support\Backups\OffsiteCopy::OFF);

        return 1;
    }

    $region = $config['region'] ?: 'us-east-1';
    $endpoint = preg_replace('#^https?://#', '', rtrim((string) $config['endpoint'], '/')) ?: "s3.{$region}.amazonaws.com";

    foreach ([
        'PGBACKREST_REPO2_TYPE'                => 's3',
        'PGBACKREST_REPO2_PATH'                => '/pitr',
        'PGBACKREST_REPO2_S3_BUCKET'           => $config['bucket'],
        'PGBACKREST_REPO2_S3_ENDPOINT'         => $endpoint,
        'PGBACKREST_REPO2_S3_REGION'           => $region,
        'PGBACKREST_REPO2_S3_KEY'              => $config['key'],
        'PGBACKREST_REPO2_S3_KEY_SECRET'       => $config['secret'],
        'PGBACKREST_REPO2_S3_URI_STYLE'        => $config['path_style'] ? 'path' : 'host',
        'PGBACKREST_REPO2_CIPHER_TYPE'         => 'aes-256-cbc',
        'PGBACKREST_REPO2_RETENTION_FULL_TYPE' => 'time',
        'PGBACKREST_REPO2_RETENTION_FULL'      => (string) max(1, (int) $this->option('dias')),
    ] as $name => $value) {
        $this->line("{$name}={$value}");
    }

    return 0;
})->purpose('Escribe la configuración de la copia continua fuera del servidor con las claves del almacenamiento de Respaldos (para instalar.sh)');

Artisan::command('memberships:resume', function () {
    $resumed = 0;
    \App\Support\TenantJobs::forEachTenant(\App\Models\Tenant::where('status', 'active')->with('settings')->get(), function ($tenant) use (&$resumed) {
        $resumed += \App\Support\Memberships::resumeDue($tenant);
    });

    $this->info("Membresías reactivadas: {$resumed}.");
})->purpose('Reactiva las membresías pausadas cuya fecha de regreso ya llegó');

Schedule::command('memberships:resume')->hourlyAt(12)->withoutOverlapping();

Artisan::command('db:aislamiento', function () {
    $check = \App\Support\DatabaseOwner::check();
    $yes = fn (bool $value) => $value ? 'sí' : 'no';

    $this->line("Rol con que entra la aplicación: {$check['role']}");
    $this->line('Es superusuario: ' . $yes($check['superuser']));
    $this->line('Puede saltarse la protección por empresa (BYPASSRLS): ' . $yes($check['bypass_rls']));
    $this->line("Tablas, vistas o secuencias de las que es dueño: {$check['owned_tables']}");
    $this->line('Puede apagar la protección de una tabla: ' . $yes(!$check['disable_rls']));
    $this->line('Puede borrar una regla de protección: ' . $yes(!$check['drop_policy']));
    $this->line('Rol para las migraciones: ' . ($check['owner_for_migrations'] ?? 'el mismo de la aplicación (falta DB_MIGRATE_USERNAME)'));

    if (!\App\Support\DatabaseOwner::safe($check)) {
        $this->error('La aplicación entra con un rol que puede cambiar o saltarse la protección por empresa.');

        return 1;
    }

    $this->info('Bien: la aplicación no puede cambiar ni saltarse la protección por empresa.');

    return 0;
})->purpose('Revisa que la aplicación entre a la base con un rol que no puede apagar la protección por empresa');

Artisan::command('colas:revisar', function () {
    $this->line('Conexión de colas: ' . config('queue.default') . (\App\Support\Queues::supervised() ? ' (con trabajadores aparte)' : ' (sin trabajadores aparte: se hacen al terminar cada acción)'));

    try {
        $pending = \App\Support\Queues::pending();
    } catch (\Throwable $e) {
        $this->error('No se pudo leer la cola: ' . $e->getMessage());

        return 1;
    }

    foreach (\App\Support\Queues::NAMES as $name => $label) {
        $this->line("{$label} ({$name}): " . (int) ($pending[$name]['total'] ?? 0) . ' en espera');
    }

    foreach (\App\Support\Queues::WORKERS as $worker => $queues) {
        $this->line("Trabajador citas-cola-{$worker}: atiende " . implode(', ', $queues));
    }

    return 0;
})->purpose('Muestra la conexión de colas y cuántos trabajos esperan en cada una');

Artisan::command('wallet:release', function () {
    $this->info('Mensajes soltados: ' . \App\Support\MessageWallet::releaseStale());
})->purpose('Devuelve al saldo lo apartado hace más de 72 horas que no llegó a enviarse');

Schedule::command('wallet:release')->hourlyAt(17)->withoutOverlapping();

Artisan::command('wallet:check', function () {
    $wrong = \App\Support\MessageWallet::mismatches();

    if (!$wrong) {
        $this->info('Los saldos cuadran con sus movimientos y con lo apartado.');

        return 0;
    }

    foreach ($wrong as $row) {
        $this->error("{$row['tenant']}: saldo {$row['balance']} y movimientos {$row['moves']}; apartado {$row['reserved']} y mensajes abiertos {$row['open_charges']}");
    }

    report(new \RuntimeException('El saldo para correos no cuadra en ' . count($wrong) . ' empresa(s): ' . implode(', ', array_column($wrong, 'tenant_id'))));

    return 1;
})->purpose('Compara el saldo de cada empresa con sus movimientos; avisa y no corrige');

Schedule::command('wallet:check')->dailyAt('04:40')->withoutOverlapping();

Artisan::command('wallet:topup', function () {
    $this->info('Recargas automáticas hechas: ' . \App\Support\WalletTopups::autoTopup());
})->purpose('Recarga con la tarjeta guardada a quien encendió la recarga automática y bajó de su límite');

Schedule::command('wallet:topup')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('wallet:shadow {--desde=} {--hasta=} {--proveedor=}', function () {
    $zone = 'America/Lima';
    $to = $this->option('hasta') ? \Illuminate\Support\Carbon::parse($this->option('hasta'), $zone)->addDay()->startOfDay() : now($zone);
    $from = $this->option('desde') ? \Illuminate\Support\Carbon::parse($this->option('desde'), $zone)->startOfDay() : $to->copy()->subDays(14)->startOfDay();
    $report = \App\Support\MessageCharges::shadowReport($from->copy()->utc(), $to->copy()->utc());

    $this->line("Del {$from->format('d/m/Y')} al {$to->format('d/m/Y H:i')}");
    $this->line("Correos con cargo: {$report['charges']} (por cobrar {$report['paid']}, incluidos {$report['included']}, avisos sin costo {$report['free']}).");
    $this->line("Correos que salieron por la plataforma: {$report['sent']}.");
    $this->line("Costo de los correos con tarifa: {$report['cost']}. Se habría cobrado: {$report['price']}.");

    if (is_numeric($provider = $this->option('proveedor')) && (float) $provider > 0) {
        $gap = abs($report['charges'] - (float) $provider) / (float) $provider * 100;
        $this->line('Diferencia con el proveedor: ' . number_format($gap, 2) . ' %. ' . ($gap < 1 ? 'Está dentro del 1 %.' : 'Pasa del 1 %: revísala antes de encender el saldo.'));

        return $gap < 1 ? 0 : 1;
    }

    return 0;
})->purpose('Resume los cargos de correo del modo sombra para compararlos con el proveedor; --proveedor es la cantidad que informa Elastic Email');

Artisan::command('wallet:reconcile', function () {
    $result = \App\Support\WalletTopups::reconcile();
    $this->line("Mes {$result['month']}: {$result['emails']} correos de campaña con un costo de " . \App\Support\MessageWallet::money($result['cost']) . '. Compáralo con la factura de tu proveedor de correo.');

    if ($result['missing']) {
        $this->error('Recargas pagadas que no llegaron al saldo: ' . implode(', ', $result['missing']));
        report(new \RuntimeException('Hay recargas pagadas que no llegaron al saldo: ' . implode(', ', $result['missing'])));

        return 1;
    }

    $this->info('Todas las recargas pagadas están en el saldo.');

    return 0;
})->purpose('Resume el costo de los correos del mes anterior y revisa que cada recarga pagada esté en el saldo');

Schedule::command('wallet:reconcile')->monthlyOn(2, '05:10')->withoutOverlapping();

Artisan::command('digest:weekly', function () {
    $this->info('Resúmenes de la semana enviados: ' . \App\Support\WeeklyDigest::run());
})->purpose('Los lunes por la mañana envía el resumen de la semana a quien lo encendió');

Schedule::command('digest:weekly')->hourlyAt(5)->withoutOverlapping();

Artisan::command('demo:negocios {--rubro=} {--limpiar} {--borrar}', function () {
    if ($this->option('borrar')) {
        $this->info('Negocios de ejemplo borrados: ' . \App\Support\DemoBusinesses::removeAll());

        return 0;
    }

    if ($this->option('limpiar')) {
        $this->info('Paneles vencidos borrados: ' . \App\Support\DemoBusinesses::cleanup());

        return 0;
    }

    if (!\App\Support\DemoBusinesses::settings()['page']) {
        $this->info('Los negocios de ejemplo están apagados.');

        return 0;
    }

    $this->info('Negocios de ejemplo renovados: ' . implode(', ', \App\Support\DemoBusinesses::rebuild($this->option('rubro') ?: null)));

    return 0;
})->purpose('Renueva los negocios de ejemplo de /demostracion; --limpiar borra los paneles vencidos y --borrar quita todos');

Schedule::command('demo:negocios')->dailyAt('03:50')->withoutOverlapping();
Schedule::command('demo:negocios --limpiar')->everyFiveMinutes()->withoutOverlapping();
