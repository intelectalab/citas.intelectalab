<?php

use App\Jobs\ProcessMessagesJob;
use App\Models\BusinessType;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Support\Audit;
use App\Support\IntegrationStatus;
use App\Support\RuleCatalog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function revisionOchoAdmin(): User
{
    return User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Admin', 'last_name' => 'Revisión', 'email' => 'revision8.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
}

function revisionOchoCsv(string $content): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'rev8');
    file_put_contents($path, $content);

    return new UploadedFile($path, 'datos.csv', 'text/csv', null, true);
}

describe('revisión en pantalla de la octava tanda', function () {
    it('el estado de integraciones usa el nombre de la plataforma, no CitasPro360', function () {
        PlatformSetting::put(['product_name' => 'Citas Lima']);

        $texts = collect(IntegrationStatus::platform())->pluck('purpose')->implode(' ');

        expect($texts)->not->toContain('CitasPro360')
            ->and($texts)->toContain('Boleta o factura de Citas Lima')
            ->and($texts)->toContain('sitio de Citas Lima');
    });

    it('la hora de un trabajo fallido llega con su zona para que la pantalla la pase a hora de Lima', function () {
        $admin = revisionOchoAdmin();
        $payload = json_encode(['displayName' => ProcessMessagesJob::class, 'job' => 'Illuminate\Queue\CallQueuedHandler@call', 'data' => ['commandName' => ProcessMessagesJob::class]]);
        DB::table('failed_jobs')->insert(['uuid' => 'f-hora', 'connection' => 'database', 'queue' => 'messages', 'payload' => $payload, 'exception' => 'RuntimeException: prueba', 'failed_at' => '2026-12-01 14:38:00']);

        $failed = $this->as($admin)->getJson('/api/admin/queues')->assertOk()->json('failed.0.failed_at');

        expect($failed)->toBe('2026-12-01T14:38:00+00:00');
    });

    it('quitar y reintentar un trabajo quedan en la bitácora con palabras, no con la clave', function () {
        expect(Audit::ACTIONS['platform.job_discarded'][0])->toBe('Quitó un trabajo en segundo plano')
            ->and(Audit::ACTIONS['platform.job_retried'][0])->toBe('Reintentó un trabajo en segundo plano');

        $fields = (new ReflectionClassConstant(Audit::class, 'FIELDS'))->getValue();
        expect($fields['invited'])->toBe('Se le envió invitación');
    });

    it('cada versión de la plantilla dice qué parte cambió y la primera no lleva autor', function () {
        $admin = revisionOchoAdmin();
        $type = BusinessType::where('slug', 'barber')->first() ?? BusinessType::first();
        $vocabulary = is_array($type->vocabulary) ? $type->vocabulary : (json_decode((string) $type->vocabulary, true) ?: []);

        $this->as($admin)->getJson("/api/admin/business-types/{$type->id}/versions")->assertOk();
        $this->as($admin)->putJson("/api/admin/business-types/{$type->id}", ['vocabulary' => array_merge($vocabulary, ['pro' => 'Maestro barbero'])])->assertOk();

        $versions = $this->as($admin)->getJson("/api/admin/business-types/{$type->id}/versions")->assertOk()->json('versions');

        expect($versions)->toHaveCount(2)
            ->and($versions[0]['changes'])->toBe('Cambió: vocabulario')
            ->and($versions[0]['by'])->not->toBeNull()
            ->and($versions[1]['changes'])->toBeNull()
            ->and($versions[1]['by'])->toBeNull();
    });

    it('las reglas se nombran sin jerga y el cambio queda como «Regla del negocio» en la auditoría', function () {
        $labels = collect(RuleCatalog::RULES)->map(fn ($r) => $r['label'] . ' ' . ($r['desc'] ?? ''))->implode(' ');

        expect($labels)->not->toContain('no-show')
            ->and($labels)->not->toContain('«agenda.override»')
            ->and($labels)->not->toContain('«pos.discount_high»')
            ->and($labels)->not->toContain('check-in')
            ->and($labels)->not->toContain('online');

        $co = $this->company();
        $this->as($co->owner)->putJson('/api/settings/rules/booking.deposit_percent', ['value' => 40])->assertOk();

        $log = DB::table('audit_events')->where('tenant_id', $co->tenant->id)->where('action', 'settings.changed')->latest('created_at')->first();
        expect($log->entity_label)->toBe('Regla del negocio');
    });

    it('al traer servicios, una celda vacía dice qué falta y el resumen respeta el singular', function () {
        $co = $this->company();
        $this->as($co->owner);

        $preview = $this->postJson('/api/data-migration/services/preview', ['file' => revisionOchoCsv("Nombre,Duración (minutos),Precio\nSin precio,30,\nSin duración,,40\nMasaje,60,90\n")])->assertOk()->json();
        $errors = collect($preview['rows'])->pluck('errors')->flatten()->all();

        expect($errors)->toContain('Falta el precio.')
            ->and($errors)->toContain('Falta la duración.');

        $message = $this->postJson('/api/data-migration/services', ['file' => revisionOchoCsv("Nombre,Duración (minutos),Precio\nMasaje,60,90\nSin precio,30,\n"), 'mode' => 'skip'])->assertOk()->json('message');

        expect($message)->toBe('Listo: 1 registrado, 0 actualizados y 0 ya estaban. 1 fila no se migró: revisa el detalle.');
    });
});
