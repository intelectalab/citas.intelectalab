<?php

namespace App\Support;

use App\Models\Tenant;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SlotHolds
{
    public const LABEL = 'Horario apartado en línea';

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('slot_holds');
    }

    public static function minutes(Tenant $tenant): int
    {
        return max(0, min(30, (int) RuleCatalog::value($tenant, 'booking.hold_minutes')));
    }

    public static function ignored(): ?string
    {
        $token = app()->bound('request') ? request()->input('hold_token') : null;

        return is_string($token) && $token !== '' && strlen($token) <= 64 ? $token : null;
    }

    public static function busy(string $tenantId, string $professionalId, CarbonInterface $from, CarbonInterface $to, ?string $owner = null): Collection
    {
        if (!self::ready()) {
            return collect();
        }

        return DB::table('slot_holds')
            ->where('tenant_id', $tenantId)
            ->where('professional_id', $professionalId)
            ->where('held_until', '>', now())
            ->when(self::ignored(), fn ($q, $token) => $q->where('token', '!=', $token))
            ->when($owner, fn ($q, $id) => $q->where(fn ($q) => $q->whereNull('customer_id')->orWhere('customer_id', '!=', $id)))
            ->where('starts_at', '<', $to->toIso8601String())
            ->where('ends_at', '>', $from->toIso8601String())
            ->get(['starts_at', 'ends_at']);
    }

    public static function place(Tenant $tenant, string $branchId, string $serviceId, string $professionalId, Carbon $start, Carbon $end, ?string $customerId, ?string $previous): array
    {
        $minutes = self::minutes($tenant);

        if ($previous) {
            self::release($tenant->id, $previous);
        }

        $token = Str::random(40);
        $until = now()->addMinutes($minutes);

        DB::table('slot_holds')->insert([
            'id'              => (string) Str::uuid(),
            'tenant_id'       => $tenant->id,
            'branch_id'       => $branchId,
            'service_id'      => $serviceId,
            'professional_id' => $professionalId,
            'customer_id'     => $customerId,
            'token'           => $token,
            'starts_at'       => $start->copy()->utc(),
            'ends_at'         => $end->copy()->utc(),
            'held_until'      => $until,
            'created_at'      => now(),
        ]);

        return ['token' => $token, 'held_until' => $until->toIso8601String(), 'minutes' => $minutes];
    }

    public static function release(string $tenantId, ?string $token): void
    {
        if (!$token || !self::ready()) {
            return;
        }

        DB::table('slot_holds')->where('tenant_id', $tenantId)->where('token', $token)->delete();
    }

    public static function prune(): int
    {
        if (!self::ready()) {
            return 0;
        }

        return Rls::bypass(fn () => DB::table('slot_holds')->where('held_until', '<', now()->subHour())->delete());
    }
}
