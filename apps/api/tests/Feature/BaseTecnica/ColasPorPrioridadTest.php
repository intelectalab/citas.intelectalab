<?php

use App\Jobs\DeliverInvoiceJob;
use App\Jobs\DeliverPlanInvoiceJob;
use App\Jobs\ProcessWebhooksJob;
use App\Jobs\RetryPaymentWebhookJob;
use App\Support\Queues;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

function redisDePrueba(): bool
{
    config([
        'database.redis.client'          => 'predis',
        'database.redis.default.host'    => env('REDIS_TEST_HOST', '127.0.0.1'),
        'database.redis.default.port'    => (int) env('REDIS_TEST_PORT', 6380),
        'database.redis.default.password' => null,
        'database.redis.default.database' => 7,
        'database.redis.options.prefix'  => 'citas_prueba_' . Str::lower(Str::random(6)) . ':',
    ]);
    app('redis')->purge();

    try {
        app('redis')->connection()->ping();

        return true;
    } catch (\Throwable) {
        return false;
    }
}

it('facturación y pagos van a la cola de prioridad alta, y todos los trabajadores la atienden primero o aparte', function () {
    $id = (string) Str::uuid();

    expect((new DeliverInvoiceJob($id, $id))->queue)->toBe(Queues::HIGH)
        ->and((new DeliverPlanInvoiceJob($id))->queue)->toBe(Queues::HIGH)
        ->and((new RetryPaymentWebhookJob($id))->queue)->toBe(Queues::HIGH)
        ->and(array_key_first(Queues::NAMES))->toBe(Queues::HIGH)
        ->and(Queues::WORKERS['alta'])->toBe([Queues::HIGH])
        ->and(Queues::WORKERS['general'][0])->toBe(Queues::HIGH);

    $all = collect(Queues::WORKERS)->flatten()->unique()->sort()->values()->all();
    expect($all)->toBe(collect(array_keys(Queues::NAMES))->sort()->values()->all());

    $conf = base_path('../../deploy/supervisor/citas-colas.conf');

    if (is_file($conf)) {
        $text = (string) file_get_contents($conf);

        foreach (Queues::WORKERS as $worker => $queues) {
            expect($text)->toContain("[program:citas-cola-{$worker}]")
                ->and($text)->toContain('queue:work redis --queue=' . implode(',', $queues) . ' ');
        }
    }
});

it('con trabajadores encendidos el comprobante y el reintento de un pago se encolan en la alta; sin ellos se hacen al momento', function () {
    Queue::fake();
    $ran = 0;

    config(['queue.supervised' => false]);
    Queues::onHigh(new RetryPaymentWebhookJob((string) Str::uuid()), function () use (&$ran) {
        $ran++;
    });
    expect($ran)->toBe(1);
    Queue::assertNothingPushed();

    config(['queue.supervised' => true, 'queue.default' => 'redis']);
    Queues::onHigh(new DeliverInvoiceJob((string) Str::uuid(), (string) Str::uuid()), function () use (&$ran) {
        $ran++;
    });
    expect($ran)->toBe(1);
    Queue::assertPushedOn(Queues::HIGH, DeliverInvoiceJob::class);
});

it('un aviso de pago fallido se reintenta desde la cola alta cuando hay trabajadores', function () {
    Queue::fake();
    config(['queue.supervised' => true, 'queue.default' => 'redis']);

    $id = (string) Str::uuid();
    DB::table('payment_webhooks')->insert([
        'id' => $id, 'tenant_id' => null, 'owner_key' => 'platform', 'provider' => 'mercadopago', 'event_key' => 'prueba-' . $id,
        'status' => 'failed', 'attempts' => 1, 'payload' => '{}', 'query' => '{}', 'headers' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);

    Artisan::call('integrations:watch');

    Queue::assertPushedOn(Queues::HIGH, RetryPaymentWebhookJob::class, fn ($job) => $job->webhookId === $id);
});

it('la consola de trabajos lee las colas de Redis', function () {
    if (!redisDePrueba()) {
        $this->markTestSkipped('No hay Redis de prueba en 127.0.0.1:6380.');
    }

    config(['queue.default' => 'redis', 'queue.supervised' => true]);

    try {
        Queue::connection('redis')->pushOn(Queues::HIGH, new DeliverInvoiceJob((string) Str::uuid(), (string) Str::uuid()));
        Queue::connection('redis')->pushOn(Queues::HIGH, new DeliverInvoiceJob((string) Str::uuid(), (string) Str::uuid()));
        Queue::connection('redis')->pushOn('webhooks', new ProcessWebhooksJob((string) Str::uuid()));

        $overview = Queues::overview();
        $byName = collect($overview['queues'])->keyBy('name');

        expect($overview['reachable'])->toBeTrue()
            ->and($overview['connection'])->toBe('redis')
            ->and($byName[Queues::HIGH]['pending'])->toBe(2)
            ->and($byName[Queues::HIGH]['label'])->toBe('Comprobantes y pagos')
            ->and($byName[Queues::HIGH]['oldest'])->not->toBeNull()
            ->and($byName['webhooks']['pending'])->toBe(1)
            ->and($byName['reports']['pending'])->toBe(0);

        expect(Artisan::call('colas:revisar'))->toBe(0)
            ->and(Artisan::output())->toContain('Comprobantes y pagos (high): 2 en espera');
    } finally {
        foreach (array_keys(Queues::NAMES) as $name) {
            Queue::connection('redis')->clear($name);
        }
    }
});

it('si Redis no responde la consola lo dice y sigue mostrando los fallidos', function () {
    config([
        'queue.default' => 'redis',
        'database.redis.client' => 'predis',
        'database.redis.default.host' => '127.0.0.1',
        'database.redis.default.port' => 1,
        'database.redis.default.max_retries' => 0,
        'database.redis.default.timeout' => 0.2,
    ]);
    app('redis')->purge();

    $overview = Queues::overview();

    expect($overview['reachable'])->toBeFalse()
        ->and(collect($overview['queues'])->sum('pending'))->toBe(0)
        ->and($overview)->toHaveKey('failed');
});
