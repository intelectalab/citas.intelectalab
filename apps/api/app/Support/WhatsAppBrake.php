<?php

namespace App\Support;

use App\Models\PlatformSetting;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class WhatsAppBrake
{
    public const SETTING = 'whatsapp_brake';

    public const DEFAULT = 5000;

    public const MAX = 1000000;

    public static function general(): int
    {
        $value = (array) PlatformSetting::value(self::SETTING);

        return self::clean($value['limit'] ?? null) ?? self::DEFAULT;
    }

    public static function exceptions(): array
    {
        $value = (array) PlatformSetting::value(self::SETTING);

        return array_filter(array_map(fn ($limit) => self::clean($limit), (array) ($value['tenants'] ?? [])));
    }

    public static function limit(string $tenantId): int
    {
        return self::exceptions()[$tenantId] ?? self::general();
    }

    public static function saveGeneral(int $limit): void
    {
        self::save(fn (array $value) => ['limit' => $limit] + $value);
    }

    public static function saveFor(string $tenantId, ?int $limit): void
    {
        self::save(function (array $value) use ($tenantId, $limit) {
            $tenants = (array) ($value['tenants'] ?? []);
            unset($tenants[$tenantId]);

            return ['tenants' => $limit === null ? $tenants : $tenants + [$tenantId => $limit]] + $value;
        });
    }

    private static function save(callable $change): void
    {
        DB::transaction(function () use ($change) {
            DB::selectOne('SELECT pg_advisory_xact_lock(hashtext(?))', [self::SETTING]);
            $stored = DB::table('platform_settings')->where('key', self::SETTING)->value('value');
            PlatformSetting::put([self::SETTING => $change((array) json_decode((string) $stored, true))]);
        });
    }

    public static function usedToday(Tenant $tenant): int
    {
        return DB::table('messages')->where('tenant_id', $tenant->id)->where('channel', 'whatsapp')->whereIn('status', MessageQuota::SENT)
            ->where('sent_at', '>=', Carbon::now($tenant->zone())->startOfDay()->toIso8601String())
            ->count();
    }

    public static function reached(Tenant $tenant): bool
    {
        return self::usedToday($tenant) >= self::limit($tenant->id);
    }

    public static function holdUntil(object $message): ?Carbon
    {
        if ($message->channel !== 'whatsapp' || !Promotions::is($message) || !($tenant = Tenant::find($message->tenant_id))) {
            return null;
        }

        return Rls::asTenant($tenant->id, function () use ($tenant) {
            if (!self::reached($tenant)) {
                return null;
            }

            self::warn($tenant);

            return self::tomorrow($tenant);
        });
    }

    private static function tomorrow(Tenant $tenant): Carbon
    {
        $day = Carbon::now($tenant->zone())->addDay()->startOfDay();

        return Promotions::nextOpening($tenant, $day) ?? $day->utc();
    }

    public static function stopReason(Tenant $tenant): string
    {
        return 'No enviado por WhatsApp: hoy ya salieron ' . self::number(self::limit($tenant->id)) . ' mensajes y el envío se detuvo hasta mañana para cuidar tu gasto en Meta.';
    }

    public static function campaignNote(Tenant $tenant, int $needed): ?string
    {
        $left = max(0, self::limit($tenant->id) - self::usedToday($tenant));

        if ($needed <= $left) {
            return null;
        }

        return 'Son muchos mensajes para un solo día: ' . ($left > 0 ? 'hoy pueden salir hasta ' . self::number($left) . ' por WhatsApp y el resto sale desde mañana.' : 'hoy ya no salen más promociones por WhatsApp y esta sale desde mañana.');
    }

    public static function warn(Tenant $tenant): void
    {
        $limit = self::number(self::limit($tenant->id));
        $day = Carbon::now($tenant->zone())->format('Y-m-d');
        $title = 'Se detuvo el envío por WhatsApp por hoy';

        foreach (Notifier::adminIds($tenant->id) as $userId) {
            Notifier::send($tenant->id, $userId, 'whatsapp.brake', $title, "Hoy ya salieron {$limit} mensajes. Las promociones siguen mañana y los avisos de citas salen por correo. Revisa si alguna campaña o automatización está enviando de más.", '/messages', 'settings', null, "whatsapp.brake:{$day}");
        }

        foreach (Complaints::platformAdminIds() as $userId) {
            Notifier::platform($userId, 'whatsapp.brake', "{$tenant->name}: se detuvo el envío por WhatsApp", "Hoy ya envió {$limit} mensajes. Si los necesita de verdad, puedes subirle el número en Mensajería.", '/admin/tenants/' . $tenant->id, 'tenant', $tenant->id, "whatsapp.brake:{$tenant->id}:{$day}");
        }
    }

    public static function present(): array
    {
        $exceptions = self::exceptions();

        return Rls::bypass(fn () => [
            'limit'      => self::general(),
            'default'    => self::DEFAULT,
            'max'        => self::MAX,
            'exceptions' => Tenant::whereIn('id', array_keys($exceptions))->orderBy('name')->get()
                ->map(fn (Tenant $tenant) => ['id' => $tenant->id, 'name' => $tenant->name, 'limit' => $exceptions[$tenant->id], 'used_today' => self::usedToday($tenant)])->values()->all(),
            'tenants'    => DB::table('tenants')->where('is_demo', false)->whereNull('deleted_at')->orderBy('name')->get(['id', 'name'])->all(),
        ]);
    }

    private static function clean(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? min(self::MAX, (int) $value) : null;
    }

    private static function number(int $value): string
    {
        return $value >= 10000 ? number_format($value, 0, '', ' ') : (string) $value;
    }
}
