<?php

namespace App\Support;

use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class Queues
{
    public const HIGH = 'high';

    public const NAMES = [
        self::HIGH => 'Comprobantes y pagos',
        'default'  => 'General',
        'messages' => 'Mensajes y avisos',
        'webhooks' => 'Avisos a otros sistemas',
        'reports'  => 'Reportes y exportaciones',
    ];

    public const WORKERS = [
        'alta'     => [self::HIGH],
        'mensajes' => ['messages', self::HIGH],
        'general'  => [self::HIGH, 'default', 'webhooks', 'reports'],
    ];

    public const BACKOFF = [30, 120, 600, 1800];

    public static function supervised(): bool
    {
        return (bool) config('queue.supervised') && config('queue.default') !== 'sync';
    }

    public static function run(object $job, callable $fallback, ?string $tenantId = null): void
    {
        if (GatewayRefunds::rehearsing()) {
            return;
        }

        if (self::supervised()) {
            dispatch($job);

            return;
        }

        TenantJobs::afterResponse($fallback, $tenantId);
    }

    public static function ready(): bool
    {
        try {
            return Schema::hasTable('jobs') && Schema::hasTable('failed_jobs');
        } catch (\Throwable) {
            return false;
        }
    }

    public static function onHigh(object $job, callable $fallback): void
    {
        if (self::supervised()) {
            dispatch($job->onQueue(self::HIGH));

            return;
        }

        $fallback();
    }

    public static function pending(): array
    {
        $queue = Queue::connection();

        if ($queue instanceof RedisQueue) {
            return collect(self::NAMES)->map(function ($label, $name) use ($queue) {
                $oldest = $queue->creationTimeOfOldestPendingJob($name);

                return [
                    'total'    => (int) $queue->size($name),
                    'retrying' => (int) $queue->delayedSize($name),
                    'oldest'   => $oldest ? (int) $oldest : null,
                ];
            })->all();
        }

        return DB::table('jobs')->selectRaw('queue, count(*) AS total, sum(CASE WHEN attempts > 0 THEN 1 ELSE 0 END) AS retrying, min(created_at) AS oldest')->groupBy('queue')->get()
            ->mapWithKeys(fn ($row) => [$row->queue => ['total' => (int) $row->total, 'retrying' => (int) $row->retrying, 'oldest' => $row->oldest ? (int) $row->oldest : null]])->all();
    }

    public static function overview(): array
    {
        try {
            $pending = self::pending();
            $reachable = true;
        } catch (\Throwable $e) {
            report($e);
            $pending = [];
            $reachable = false;
        }

        $failed = DB::table('failed_jobs')->selectRaw('queue, count(*) AS total')->groupBy('queue')->pluck('total', 'queue');

        $queues = collect(self::NAMES)->map(fn ($label, $name) => [
            'name'     => $name,
            'label'    => $label,
            'pending'  => (int) ($pending[$name]['total'] ?? 0),
            'retrying' => (int) ($pending[$name]['retrying'] ?? 0),
            'oldest'   => !empty($pending[$name]['oldest']) ? date(DATE_ATOM, (int) $pending[$name]['oldest']) : null,
            'failed'   => (int) ($failed[$name] ?? 0),
        ])->values()->all();

        $items = DB::table('failed_jobs')->orderByDesc('failed_at')->limit(200)->get(['uuid', 'queue', 'payload', 'exception', 'failed_at'])
            ->map(fn ($row) => [
                'id'        => $row->uuid,
                'queue'     => $row->queue,
                'label'     => self::NAMES[$row->queue] ?? $row->queue,
                'job'       => self::jobName((string) $row->payload),
                'error'     => Str::limit(PersonalData::mask(strtok((string) $row->exception, "\n") ?: ''), 300),
                'failed_at' => $row->failed_at ? \Illuminate\Support\Carbon::parse($row->failed_at, 'UTC')->toIso8601String() : null,
            ])->all();

        return ['supervised' => self::supervised(), 'connection' => config('queue.default'), 'reachable' => $reachable, 'queues' => $queues, 'failed' => $items];
    }

    public static function jobName(string $payload): string
    {
        $data = json_decode($payload, true);
        $class = (string) ($data['displayName'] ?? 'Trabajo');

        return [
            \App\Jobs\ProcessMessagesJob::class => 'Enviar mensajes pendientes',
            \App\Jobs\TestAutomationJob::class => 'Enviar la prueba de una automatización',
            \App\Jobs\ProcessWebhooksJob::class => 'Enviar avisos a otros sistemas',
            \App\Jobs\RunDataExportJob::class   => 'Preparar una exportación',
            \App\Jobs\DeliverInvoiceJob::class  => 'Enviar un comprobante al proveedor de facturación',
            \App\Jobs\StoreInvoiceFilesJob::class => 'Guardar la copia de un comprobante',
            \App\Jobs\DeliverPlanInvoiceJob::class => 'Enviar a SUNAT el comprobante de un plan',
            \App\Jobs\RetryPaymentWebhookJob::class => 'Reintentar un aviso de pago de la pasarela',
        ][$class] ?? class_basename($class);
    }
}
