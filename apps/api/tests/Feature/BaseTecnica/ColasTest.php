<?php

use App\Jobs\ProcessMessagesJob;
use App\Jobs\ProcessWebhooksJob;
use App\Jobs\RunDataExportJob;
use App\Models\User;
use App\Support\Queues;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function colasAdmin(): User
{
    return User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Admin', 'last_name' => 'Colas', 'email' => 'colas.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
}

it('cada trabajo va a su propia cola y se reintenta con espera creciente', function () {
    $tenant = (string) Str::uuid();

    expect((new ProcessMessagesJob($tenant))->queue)->toBe('messages')
        ->and((new ProcessWebhooksJob($tenant))->queue)->toBe('webhooks')
        ->and((new RunDataExportJob((string) Str::uuid(), $tenant))->queue)->toBe('reports');

    $job = new ProcessMessagesJob($tenant);
    $backoff = $job->backoff();

    expect($job->tries)->toBe(5)->and($backoff)->toBe([30, 120, 600, 1800]);
    expect($backoff)->toEqual(collect($backoff)->sort()->values()->all());
});

it('sin colas supervisadas sigue trabajando al terminar la respuesta, como siempre', function () {
    config(['queue.supervised' => false, 'queue.default' => 'database']);

    Queues::run(new ProcessWebhooksJob((string) Str::uuid()), fn () => null);

    expect(DB::table('jobs')->count())->toBe(0);
});

it('con colas supervisadas encola el trabajo en su cola', function () {
    config(['queue.supervised' => true, 'queue.default' => 'database']);
    $co = $this->company();

    Queues::run(new ProcessWebhooksJob($co->tenant->id), fn () => throw new RuntimeException('no debía correr aquí'), $co->tenant->id);

    expect(DB::table('jobs')->where('queue', 'webhooks')->count())->toBe(1);
});

it('la consola muestra los trabajos fallidos y permite reintentarlos o quitarlos', function () {
    config(['queue.supervised' => true, 'queue.default' => 'database']);
    $admin = colasAdmin();
    $payload = json_encode(['uuid' => 'a', 'displayName' => ProcessMessagesJob::class, 'job' => 'Illuminate\Queue\CallQueuedHandler@call', 'data' => ['commandName' => ProcessMessagesJob::class, 'command' => serialize(new ProcessMessagesJob((string) Str::uuid()))], 'attempts' => 5]);

    foreach (['f-uno', 'f-dos'] as $uuid) {
        DB::table('failed_jobs')->insert(['uuid' => $uuid, 'connection' => 'database', 'queue' => 'messages', 'payload' => $payload, 'exception' => "RuntimeException: El proveedor no respondió\n#0 trace", 'failed_at' => now()]);
    }

    $data = $this->as($admin)->getJson('/api/admin/queues')->assertOk()->json();
    $messages = collect($data['queues'])->firstWhere('name', 'messages');

    expect($messages['failed'])->toBe(2)
        ->and($data['failed'][0]['job'])->toBe('Enviar mensajes pendientes')
        ->and($data['failed'][0]['error'])->toContain('El proveedor no respondió')->not->toContain('#0');

    $this->as($admin)->postJson('/api/admin/queues/f-uno/retry')->assertOk();
    expect(DB::table('failed_jobs')->where('uuid', 'f-uno')->exists())->toBeFalse()
        ->and(DB::table('jobs')->where('queue', 'messages')->count())->toBe(1);

    $this->as($admin)->deleteJson('/api/admin/queues/f-dos')->assertOk();
    expect(DB::table('failed_jobs')->count())->toBe(0);

    $this->as($admin)->deleteJson('/api/admin/queues/f-dos')->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
});

it('una empresa no puede ver la consola de colas', function () {
    $co = $this->company();

    $this->as($co->owner)->getJson('/api/admin/queues')->assertForbidden();
});
