<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MessageRates
{
    public const CHANNELS = ['whatsapp' => 'WhatsApp', 'email' => 'Correo'];

    public const LABELS = [
        'whatsapp' => [
            'marketing'      => 'WhatsApp de promoción',
            'utility'        => 'WhatsApp de aviso',
            'service'        => 'WhatsApp de respuesta',
            'authentication' => 'WhatsApp de código',
        ],
        'email' => ['marketing' => 'Correo de campaña'],
    ];

    public const COUNTRY = 'PE';

    public const CURRENCY = 'PEN';

    public const NOTICE_DAYS = 7;

    public static function current(string $channel, string $category, string $country = self::COUNTRY, ?Carbon $at = null): ?object
    {
        return DB::table('platform_message_rates')
            ->where('channel', $channel)->where('category', $category)->where('country', $country)->where('currency', self::CURRENCY)
            ->where('valid_from', '<=', $at ?? now())
            ->orderByDesc('valid_from')->orderByDesc('created_at')
            ->first();
    }

    public static function currentAll(): Collection
    {
        return collect(self::LABELS)
            ->flatMap(fn ($categories, $channel) => array_map(fn ($category) => self::current($channel, $category), array_keys($categories)))
            ->filter()->values();
    }

    public static function history(int $limit = 60): Collection
    {
        return DB::table('platform_message_rates')->orderByDesc('valid_from')->orderByDesc('created_at')->limit($limit)->get();
    }

    public static function net(string $price): string
    {
        return bcdiv($price, bcadd('1', bcdiv((string) PlanInvoices::TAX_RATE, '100', 4), 4), 6);
    }

    public static function margin(string $price, string $cost): string
    {
        return bcsub(self::net($price), $cost, 6);
    }

    public static function save(array $values, ?string $userId = null): object
    {
        $channel = $values['channel'];
        $category = $values['category'];

        if (!isset(self::LABELS[$channel][$category])) {
            throw ValidationException::withMessages(['category' => 'Ese tipo de mensaje no tiene tarifa.']);
        }

        $cost = bcadd((string) $values['cost'], '0', 6);
        $price = $channel === 'whatsapp' ? '0.0000' : bcadd((string) $values['price'], '0', 4);
        $from = !empty($values['valid_from']) ? Carbon::parse($values['valid_from']) : now();

        if ($from->lt(now()->subMinute())) {
            throw ValidationException::withMessages(['valid_from' => 'La tarifa no puede empezar en una fecha que ya pasó.']);
        }

        if ($channel === 'email' && bccomp($price, '0', 4) <= 0) {
            throw ValidationException::withMessages(['price' => 'Escribe cuánto cobras por cada correo.']);
        }

        if ($channel === 'email' && bccomp(self::margin($price, $cost), '0', 6) < 0 && empty($values['accept_loss'])) {
            throw ValidationException::withMessages(['price' => 'Con ese precio pierdes dinero en cada correo: sin el IGV queda por debajo de lo que te cuesta. Súbelo o confirma que quieres guardarlo así.']);
        }

        $before = self::current($channel, $category);
        $raise = $channel === 'email' && $before && bccomp($price, (string) $before->price, 4) > 0;
        $paying = $raise ? Rls::bypass(fn () => DB::table('message_wallets')->where('balance', '>', 0)->pluck('tenant_id')) : collect();

        if ($paying->isNotEmpty() && $from->lt(now()->addDays(self::NOTICE_DAYS)->subHour())) {
            throw ValidationException::withMessages(['valid_from' => 'Una subida se avisa ' . self::NOTICE_DAYS . ' días antes a los negocios que ya tienen saldo. Elige una fecha desde el ' . now('America/Lima')->addDays(self::NOTICE_DAYS)->locale('es')->isoFormat('D [de] MMMM') . '.']);
        }

        $rate = DB::transaction(function () use ($channel, $category, $cost, $price, $from, $values, $userId) {
            DB::select("select pg_advisory_xact_lock(hashtext('platform_message_rates'))");

            $last = DB::table('platform_message_rates')->where('channel', $channel)->where('category', $category)
                ->where('country', self::COUNTRY)->where('currency', self::CURRENCY)->where('valid_from', $from)->exists();

            return DB::table('platform_message_rates')->where('id', DB::table('platform_message_rates')->insertGetId([
                'channel'    => $channel,
                'category'   => $category,
                'cost'       => $cost,
                'price'      => $price,
                'valid_from' => $last ? $from->copy()->addSecond() : $from,
                'note'       => isset($values['note']) ? mb_substr(trim((string) $values['note']), 0, 200) : null,
                'created_by' => $userId,
            ]))->first();
        });

        foreach ($paying as $tenantId) {
            $day = Carbon::parse($rate->valid_from)->setTimezone('America/Lima')->locale('es')->isoFormat('D [de] MMMM');
            MessageWallet::tell($tenantId, 'wallet.price', 'Cambia el precio de los correos de campaña', "Desde el {$day} cada correo de campaña costará " . self::text((string) $rate->price) . ' en vez de ' . self::text((string) $before->price) . '. Lo que ya programaste conserva su precio.', "wallet-price:{$rate->id}");
        }

        return $rate;
    }

    public static function text(string $price): string
    {
        [$whole, $decimals] = explode('.', bcadd($price, '0', 4));

        return Currency::present(self::CURRENCY)['symbol'] . " {$whole}." . str_pad(rtrim($decimals, '0'), 2, '0');
    }

    public static function present(object $rate): array
    {
        $email = $rate->channel === 'email';

        return [
            'id'         => $rate->id,
            'channel'    => $rate->channel,
            'category'   => $rate->category,
            'label'      => self::LABELS[$rate->channel][$rate->category] ?? $rate->category,
            'currency'   => $rate->currency,
            'cost'       => (string) $rate->cost,
            'price'      => (string) $rate->price,
            'margin_net' => $email ? self::margin((string) $rate->price, (string) $rate->cost) : null,
            'valid_from' => Carbon::parse($rate->valid_from)->toIso8601String(),
            'scheduled'  => Carbon::parse($rate->valid_from)->isFuture(),
            'note'       => $rate->note,
        ];
    }
}
