<?php

namespace App\Support;

use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

final class TenantJobs
{
    public const PAYLOAD_KEY = 'tenant_id';

    private static array $stack = [];

    public static function register(): void
    {
        Queue::createPayloadUsing(fn () => [self::PAYLOAD_KEY => self::currentTenant()]);
        Event::listen(JobProcessing::class, fn (JobProcessing $event) => self::restore($event->job->payload()));
        Event::listen([JobProcessed::class, JobExceptionOccurred::class], fn () => self::release());
    }

    public static function afterResponse(callable $callback, ?string $tenantId = null): void
    {
        if (GatewayRefunds::rehearsing() || DemoBusinesses::rehearsing()) {
            return;
        }

        $tenantId ??= self::currentTenant();
        app()->terminating(fn () => Rls::asTenant($tenantId, $callback));
    }

    public static function forEachTenant(iterable $tenants, callable $callback): int
    {
        $count = 0;

        foreach ($tenants as $tenant) {
            $tenantId = is_object($tenant) ? (string) ($tenant->tenant_id ?? $tenant->id) : (string) $tenant;
            Rls::asTenant($tenantId, fn () => $callback($tenant));
            $count++;
        }

        return $count;
    }

    public static function currentTenant(): ?string
    {
        ['tenant' => $tenant, 'bypass' => $bypass] = Rls::current();

        return $bypass ? null : $tenant;
    }

    private static function restore(array $payload): void
    {
        $tenantId = $payload[self::PAYLOAD_KEY] ?? null;
        self::$stack[] = Rls::current();

        if (is_string($tenantId) && Str::isUuid($tenantId)) {
            Rls::tenant($tenantId);
        }
    }

    private static function release(): void
    {
        $previous = array_pop(self::$stack);

        if ($previous !== null) {
            Rls::restore($previous);
        }
    }
}
