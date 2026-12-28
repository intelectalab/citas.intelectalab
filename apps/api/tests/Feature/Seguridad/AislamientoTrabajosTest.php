<?php

use App\Support\Rls;
use App\Support\TenantJobs;
use App\Support\TenantKeys;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../Rls/helpers.php';

afterEach(function () {
    superRole();
    Rls::clear();
});

it('un trabajo en cola guarda la empresa al encolarse y la restaura antes de ejecutar', function () {
    $a = $this->company();
    $queue = Queue::connection('sync');
    $payload = fn () => json_decode((new ReflectionMethod($queue, 'createPayload'))->invoke($queue, 'App\\Jobs\\Prueba', 'default', []), true);

    Rls::tenant($a->tenant->id);
    $mine = $payload();
    Rls::platform();
    $platform = $payload();

    expect($mine[TenantJobs::PAYLOAD_KEY])->toBe($a->tenant->id)
        ->and($platform[TenantJobs::PAYLOAD_KEY])->toBeNull();

    $job = new SyncJob(app(), json_encode($mine), 'sync', 'default');
    event(new JobProcessing('sync', $job));
    expect(Rls::current())->toBe(['tenant' => $a->tenant->id, 'bypass' => false]);
    event(new JobProcessed('sync', $job));
    expect(Rls::current())->toBe(['tenant' => null, 'bypass' => true]);

    event(new JobProcessing('sync', $job));
    event(new JobExceptionOccurred('sync', $job, new RuntimeException('falla')));
    expect(Rls::current())->toBe(['tenant' => null, 'bypass' => true]);
});

it('un trabajo despachado en una solicitud corre con la empresa de esa solicitud', function () {
    $a = $this->company();
    Rls::tenant($a->tenant->id);
    dispatch(fn () => cache()->put('aislamiento-visto', Rls::current()));
    Rls::platform();

    expect(cache()->get('aislamiento-visto'))->toBe(['tenant' => $a->tenant->id, 'bypass' => false]);
});

it('lo que corre después de responder usa la empresa de la solicitud y no se salta la protección', function () {
    $a = $this->company();
    $b = $this->company();
    $this->customer($a->tenant, 'Ana');
    $this->customer($b->tenant, 'Beto');
    $seen = [];

    appRole();
    Rls::tenant($a->tenant->id);
    TenantJobs::afterResponse(function () use (&$seen) {
        $seen = ['rls' => Rls::current(), 'tenants' => DB::table('customers')->distinct()->pluck('tenant_id')->all()];
    });
    Rls::clear();

    app()->terminate();

    expect($seen['rls'])->toBe(['tenant' => $a->tenant->id, 'bypass' => false])
        ->and($seen['tenants'])->toBe([$a->tenant->id])
        ->and(Rls::current())->toBe(['tenant' => null, 'bypass' => false]);
});

it('las tareas programadas recorren las empresas con la empresa fijada', function () {
    $a = $this->company();
    $b = $this->company();
    $this->customer($a->tenant, 'Ana');
    $this->customer($b->tenant, 'Beto');
    $seen = [];

    appRole();
    Rls::platform();
    $count = TenantJobs::forEachTenant(\App\Models\Tenant::whereIn('id', [$a->tenant->id, $b->tenant->id])->get(), function ($tenant) use (&$seen) {
        $seen[$tenant->id] = [Rls::current()['bypass'], DB::table('customers')->distinct()->pluck('tenant_id')->all()];
    });

    expect($count)->toBe(2)
        ->and($seen[$a->tenant->id])->toBe([false, [$a->tenant->id]])
        ->and($seen[$b->tenant->id])->toBe([false, [$b->tenant->id]])
        ->and(Rls::current())->toBe(['tenant' => null, 'bypass' => true]);
});

it('los mensajes y webhooks que salen al responder no se saltan la protección', function () {
    $sources = [
        'Messaging' => file_get_contents(app_path('Support/Messaging.php')),
        'Webhooks'  => file_get_contents(app_path('Support/Webhooks.php')),
        'DataExports' => file_get_contents(app_path('Support/DataExports.php')),
        'ReportExports' => file_get_contents(app_path('Support/ReportExports.php')),
    ];

    foreach ($sources as $name => $source) {
        expect($source)->not->toContain('Rls::within($tenantId, true')
            ->and($source)->not->toContain('->afterResponse()');
    }
});

it('las claves de caché y de bloqueo de una empresa llevan su prefijo', function () {
    expect(TenantKeys::for('t-1', 'due-notices'))->toBe('tenant:t-1:due-notices')
        ->and(TenantKeys::for('t-1', 'appointment-store', 'u-1', 'k'))->toBe('tenant:t-1:appointment-store:u-1:k');

    $platformOnly = [
        'Http/Controllers/Api/ApiDocsController.php'    => 'Guarda la especificación de la API, igual para todos.',
        'Http/Controllers/Api/NotificationController.php' => 'Aviso de reclamos de la plataforma (solo cuentas sin empresa).',
        'Support/PlatformLook.php'                      => 'Apariencia de la plataforma, igual para todos.',
        'Support/Palette.php'                           => 'Colores de la plataforma y de los rubros, iguales para todas las empresas; los de cada empresa no pasan por aquí.',
        'Support/PlatformWhatsApp.php'                  => 'Plantillas del WhatsApp de la plataforma, no de una empresa.',
        'Support/Payments/NiubizClient.php'             => 'Token de la pasarela, cuya clave ya es la huella de las credenciales de cada comercio.',
        'Providers/AppServiceProvider.php'              => 'Límites por conexión o por cuenta; la reserva pública usa la dirección de la empresa.',
        'Support/TenantSites.php'                       => 'Guarda qué empresa vive en cada dirección (subdominio o dominio propio): es la guía pública de la plataforma, la clave ya es la dirección.',
        'Support/DemoBusinesses.php'                    => 'Bloqueo para abrir negocios de ejemplo de uno en uno; es de la plataforma y no guarda datos.',
        'Support/PlatformHome.php'                      => 'Inicio de la consola, solo para el equipo de la plataforma.',
        'Support/PlatformMargin.php'                    => 'Lista de la consola con los negocios a los que ofrecer campañas; solo la ve la plataforma.',
        'Support/Captcha.php'                          => 'Cuenta intentos fallidos por conexión en el ingreso y al recuperar la contraseña, antes de saber la empresa.',
        'Support/RlsAudit.php'                         => 'Evita repetir en la bitácora de la plataforma el mismo uso del acceso a todas las empresas; la clave ya lleva la persona y la ruta.',
        'Support/RucLookup.php'                        => 'Guarda los datos públicos de un RUC consultado en SUNAT y frena los avisos repetidos de falla de la integración de la plataforma; es igual para todas las empresas.',
    ];
    $missing = [];

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $relative = str_replace('\\', '/', substr($file->getPathname(), strlen(app_path()) + 1));
        $source = (string) file_get_contents($file->getPathname());

        if (!preg_match('/\b(Cache::(add|put|get|has|lock|remember|rememberForever|forever|increment|forget)|RateLimiter::(hit|tooManyAttempts|attempts|clear|availableIn))\s*\(/', $source)) {
            continue;
        }

        if (!isset($platformOnly[$relative]) && !str_contains($source, 'TenantKeys::for(')) {
            $missing[] = $relative;
        }
    }

    expect($missing)->toBe([]);
});
