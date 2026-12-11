<?php

namespace App\Support;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ExchangeRates
{
    public const PROVIDERS = [
        'sunat'            => ['name' => 'SUNAT (apis.net.pe)', 'url' => 'https://api.apis.net.pe/v2/sunat/tipo-cambio'],
        'exchangerate_api' => ['name' => 'ExchangeRate-API', 'url' => 'https://v6.exchangerate-api.com/v6'],
    ];

    private static ?bool $ready = null;

    private static array $memo = [];

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('exchange_rates');
    }

    public static function provider(): ?string
    {
        $provider = (string) config('services.exchange_rates.provider');

        return isset(self::PROVIDERS[$provider]) && config('services.exchange_rates.key') ? $provider : null;
    }

    public static function providerName(): ?string
    {
        $provider = self::provider();

        return $provider ? self::PROVIDERS[$provider]['name'] : null;
    }

    public static function foreignFor(Tenant $tenant): array
    {
        $base = Currency::of($tenant);

        return Currency::all()->filter(fn ($c) => (bool) $c->is_active && $c->code !== $base)->pluck('code')->values()->all();
    }

    public static function today(Tenant $tenant): string
    {
        return now($tenant->zone())->toDateString();
    }

    public static function latest(string $tenantId, string $currency, ?string $base = null, ?string $onOrBefore = null): ?object
    {
        if (!self::ready()) {
            return null;
        }

        return DB::table('exchange_rates')->where('tenant_id', $tenantId)->where('currency', $currency)
            ->when($base, fn ($q) => $q->where('base_currency', $base))
            ->when($onOrBefore, fn ($q) => $q->where('rate_date', '<=', $onOrBefore))
            ->orderByDesc('rate_date')->orderByRaw("CASE WHEN source = 'manual' THEN 0 ELSE 1 END")->orderByDesc('updated_at')
            ->first();
    }

    public static function between(string $tenantId, string $base, string $from, string $to): ?float
    {
        if ($from === $to) {
            return 1.0;
        }

        if ($to === $base && ($row = self::latest($tenantId, $from, $base))) {
            return (float) $row->rate;
        }

        if ($from === $base && ($row = self::latest($tenantId, $to, $base)) && (float) $row->rate > 0) {
            return 1 / (float) $row->rate;
        }

        return null;
    }

    public static function save(Tenant $tenant, string $currency, float $rate, string $date, string $source, ?User $user = null): object
    {
        $base = Currency::of($tenant);
        $existing = DB::table('exchange_rates')->where('tenant_id', $tenant->id)->where('currency', $currency)->where('base_currency', $base)
            ->where('rate_date', $date)->where('source', $source)->first();

        $values = [
            'rate'       => round($rate, 6),
            'created_by' => $user?->id,
            'updated_at' => now(),
        ];

        if ($existing) {
            DB::table('exchange_rates')->where('id', $existing->id)->update($values);

            return DB::table('exchange_rates')->where('id', $existing->id)->first();
        }

        $id = (string) Str::uuid();
        DB::table('exchange_rates')->insert($values + [
            'id'            => $id,
            'tenant_id'     => $tenant->id,
            'base_currency' => $base,
            'currency'      => $currency,
            'rate_date'     => $date,
            'source'        => $source,
            'created_at'    => now(),
        ]);

        return DB::table('exchange_rates')->where('id', $id)->first();
    }

    public static function quote(string $base, string $currency, string $date): ?float
    {
        $provider = self::provider();

        if (!$provider) {
            return null;
        }

        $key = "{$provider}:{$base}:{$currency}:{$date}";

        if (array_key_exists($key, self::$memo)) {
            return self::$memo[$key];
        }

        $url = rtrim((string) (config('services.exchange_rates.url') ?: self::PROVIDERS[$provider]['url']), '/');
        $token = (string) config('services.exchange_rates.key');
        $rate = null;

        try {
            if ($provider === 'sunat') {
                if ($base === 'PEN' && $currency === 'USD') {
                    $response = Http::timeout(10)->withToken($token)->acceptJson()->get($url, ['date' => $date]);
                    $value = (float) ($response->json('precioVenta') ?? $response->json('venta') ?? 0);
                    $rate = $response->successful() && $value > 0 ? $value : null;
                }
            } else {
                $listKey = "{$provider}:{$base}:list:{$date}";
                $list = self::$memo[$listKey] ?? null;

                if ($list === null) {
                    $response = Http::timeout(10)->acceptJson()->get("{$url}/{$token}/latest/{$base}");
                    $list = $response->successful() ? (array) ($response->json('conversion_rates') ?? []) : [];
                    self::$memo[$listKey] = $list;
                }

                $value = (float) ($list[$currency] ?? 0);
                $rate = $value > 0 ? 1 / $value : null;
            }
        } catch (\Throwable $e) {
            report($e);
            $rate = null;
        }

        IntegrationLog::write(null, 'exchange_rates', $provider, 'fetch', $rate !== null, $rate !== null
            ? "Tipo de cambio {$currency} → {$base} del {$date}: {$rate}."
            : "No se pudo traer el tipo de cambio {$currency} → {$base} del {$date}.");

        return self::$memo[$key] = $rate;
    }

    public static function fetch(Tenant $tenant): int
    {
        if (!self::ready() || !self::provider()) {
            return 0;
        }

        $base = Currency::of($tenant);
        $date = self::today($tenant);
        $saved = 0;

        foreach (self::foreignFor($tenant) as $currency) {
            $rate = self::quote($base, $currency, $date);

            if ($rate !== null) {
                self::save($tenant, $currency, $rate, $date, self::provider());
                $saved++;
            }
        }

        return $saved;
    }

    public static function forget(): void
    {
        self::$memo = [];
        self::$ready = null;
    }

    public static function present(Tenant $tenant): array
    {
        $base = Currency::of($tenant);
        $today = self::today($tenant);
        $current = [];

        foreach (self::foreignFor($tenant) as $code) {
            $row = self::latest($tenant->id, $code, $base);
            $current[] = [
                'currency' => Currency::present($code),
                'rate'     => $row ? (float) $row->rate : null,
                'date'     => $row ? Carbon::parse($row->rate_date)->toDateString() : null,
                'source'   => $row ? self::sourceLabel((string) $row->source) : null,
                'manual'   => $row ? $row->source === 'manual' : false,
                'is_today' => $row ? Carbon::parse($row->rate_date)->toDateString() === $today : false,
            ];
        }

        $recent = self::ready()
            ? DB::table('exchange_rates as r')->leftJoin('users as u', 'u.id', '=', 'r.created_by')
                ->where('r.tenant_id', $tenant->id)->where('r.base_currency', $base)
                ->orderByDesc('r.rate_date')->orderByDesc('r.updated_at')->limit(30)
                ->get(['r.id', 'r.currency', 'r.rate', 'r.rate_date', 'r.source', 'u.first_name', 'u.last_name'])
                ->map(fn ($r) => [
                    'id'       => $r->id,
                    'currency' => Currency::present(trim($r->currency)),
                    'rate'     => (float) $r->rate,
                    'date'     => Carbon::parse($r->rate_date)->toDateString(),
                    'source'   => self::sourceLabel((string) $r->source),
                    'manual'   => $r->source === 'manual',
                    'by'       => $r->first_name ? trim($r->first_name . ' ' . $r->last_name) : null,
                ])->values()->all()
            : [];

        return [
            'ready'    => self::ready(),
            'base'     => Currency::present($base),
            'today'    => $today,
            'provider' => self::providerName(),
            'current'  => $current,
            'recent'   => $recent,
        ];
    }

    public static function sourceLabel(string $source): string
    {
        return $source === 'manual' ? 'Escrito a mano' : (self::PROVIDERS[$source]['name'] ?? $source);
    }
}
