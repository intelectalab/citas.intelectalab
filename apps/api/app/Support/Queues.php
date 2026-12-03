<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class Queues
{
    public const NAMES = [
        'default'  => 'General',
        'messages' => 'Mensajes y avisos',
        'invoices' => 'Comprobantes',
        'webhooks' => 'Avisos a otros sistemas',
        'reports'  => 'Reportes y exportaciones',
    ];

    public const BACKOFF = [30, 120, 600, 1800];

    public static function supervised(): bool
    {
        return (bool) config('queue.supervised') && config('queue.default') !== 'sync';
    }

    public static function run(object $job, callable $fallback, ?string $tenantId = null): void
    {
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

    public static function overview(): array
    {
        $pending = DB::table('jobs')->selectRaw('queue, count(*) AS total, sum(CASE WHEN attempts > 0 THEN 1 ELSE 0 END) AS retrying, min(created_at) AS oldest')->groupBy('queue')->get()->keyBy('queue');
        $failed = DB::table('failed_jobs')->selectRaw('queue, count(*) AS total')->groupBy('queue')->pluck('total', 'queue');

        $queues = collect(self::NAMES)->map(fn ($label, $name) => [
            'name'     => $name,
            'label'    => $label,
            'pending'  => (int) ($pending[$name]->total ?? 0),
            'retrying' => (int) ($pending[$name]->retrying ?? 0),
            'oldest'   => isset($pending[$name]) && $pending[$name]->oldest ? date(DATE_ATOM, (int) $pending[$name]->oldest) : null,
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

        return ['supervised' => self::supervised(), 'connection' => config('queue.default'), 'queues' => $queues, 'failed' => $items];
    }

    public static function jobName(string $payload): string
    {
        $data = json_decode($payload, true);
        $class = (string) ($data['displayName'] ?? 'Trabajo');

        return [
            \App\Jobs\ProcessMessagesJob::class => 'Enviar mensajes pendientes',
            \App\Jobs\ProcessWebhooksJob::class => 'Enviar avisos a otros sistemas',
            \App\Jobs\RunDataExportJob::class   => 'Preparar una exportación',
        ][$class] ?? class_basename($class);
    }
}
