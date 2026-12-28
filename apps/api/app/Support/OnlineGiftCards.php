<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OnlineGiftCards
{
    public const SETTING = 'gift_card_limits';

    public const LIMITS = ['max_amount' => 1000, 'max_daily' => 2000, 'hold_hours' => 24];

    public const DEFAULTS = ['enabled' => false, 'amounts' => [50, 100, 200], 'free' => true, 'min' => 20, 'max' => 500, 'daily' => 1000, 'refund_days' => 7, 'branch_id' => null];

    public const MAX_DAYS_AHEAD = 90;

    public const MAX_DELIVERIES = 6;

    private const REPEAT_SECONDS = 30;

    private const DELIVERY_HOUR = 9;

    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const LIMITS_CURRENCY = 'PEN';

    public static function limits(): array
    {
        $saved = (array) PlatformSetting::value(self::SETTING);

        return array_map('intval', array_intersect_key($saved, self::LIMITS) + self::LIMITS);
    }

    public static function saveLimits(array $values): array
    {
        PlatformSetting::put([self::SETTING => array_map('intval', array_intersect_key($values, self::LIMITS) + self::limits())]);

        return self::limits();
    }

    public static function limitsFor(Tenant $tenant): array
    {
        $limits = self::limits();
        $currency = Currency::of($tenant);
        $rate = $currency === self::LIMITS_CURRENCY ? 1.0 : (Currency::rateBetween($tenant, self::LIMITS_CURRENCY, $currency) ?? 1.0);

        return ['max_amount' => floor($limits['max_amount'] * $rate), 'max_daily' => floor($limits['max_daily'] * $rate), 'hold_hours' => $limits['hold_hours']];
    }

    public static function config(Tenant $tenant): array
    {
        $saved = json_decode((string) DB::table('tenant_settings')->where('tenant_id', $tenant->id)->value('online_gift_cards'), true) ?: [];
        $config = array_intersect_key($saved, self::DEFAULTS) + self::DEFAULTS;
        $limits = self::limitsFor($tenant);
        $config['max'] = min((float) $config['max'], $limits['max_amount']);
        $config['min'] = min((float) $config['min'], $config['max']);
        $config['daily'] = max($config['max'], min((float) $config['daily'], $limits['max_daily']));
        $config['amounts'] = array_values(array_filter(array_map('floatval', $config['amounts']), fn ($amount) => $amount <= $limits['max_amount']));

        return $config;
    }

    public static function saveConfig(Tenant $tenant, array $values): array
    {
        $limits = self::limitsFor($tenant);
        $currency = Currency::of($tenant);
        $amounts = collect($values['amounts'])->map(fn ($amount) => round((float) $amount, 2))->unique()->sort()->values()->all();
        $errors = [];

        if (collect($amounts)->contains(fn ($amount) => $amount > $limits['max_amount'])) {
            $errors['amounts'] = 'Ningún monto puede pasar de ' . Currency::format($limits['max_amount'], $currency) . ', que es el máximo de la plataforma.';
        }

        if ((float) $values['max'] > $limits['max_amount']) {
            $errors['max'] = 'El monto más alto no puede pasar de ' . Currency::format($limits['max_amount'], $currency) . ', que es el máximo de la plataforma.';
        }

        if ((float) $values['daily'] > $limits['max_daily']) {
            $errors['daily'] = 'Por día no puede pasar de ' . Currency::format($limits['max_daily'], $currency) . ', que es el máximo de la plataforma.';
        } elseif ((float) $values['daily'] < max((float) $values['max'], ...($amounts ?: [0]))) {
            $errors['daily'] = 'El tope por día debe alcanzar para comprar al menos la tarjeta más alta.';
        }

        if (!$amounts && empty($values['free'])) {
            $errors['amounts'] = 'Pon al menos un monto o permite el monto libre.';
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $clean = ['amounts' => $amounts] + array_intersect_key($values, self::DEFAULTS);
        DB::table('tenant_settings')->updateOrInsert(['tenant_id' => $tenant->id], ['online_gift_cards' => json_encode($clean)]);
        Microsite::forget($tenant->id);

        return self::config($tenant);
    }

    public static function blocker(Tenant $tenant): ?string
    {
        return match (true) {
            DemoBusinesses::is($tenant) => 'En un negocio de ejemplo no se vende nada.',
            !Loyalty::enabled($tenant) => 'Tu plan no incluye las gift cards.',
            !Loyalty::rules($tenant)['gift_cards_enabled'] => 'Primero enciende las gift cards en Configuración.',
            !PaymentLinks::available($tenant) => 'Primero conecta un pago en línea en Integraciones o activa el pago con comprobante.',
            !Messaging::emailReady($tenant->id) => 'Falta el correo de envío: la gift card se entrega por correo.',
            self::branch($tenant, self::config($tenant)) === null => 'Necesitas una sede activa.',
            default => null,
        };
    }

    public static function available(Tenant $tenant): bool
    {
        return self::config($tenant)['enabled'] && self::blocker($tenant) === null;
    }

    private static function branch(Tenant $tenant, array $config): ?Branch
    {
        $active = Branch::where('tenant_id', $tenant->id)->where('status', 'active')->orderBy('created_at')->get();

        return $active->firstWhere('id', $config['branch_id']) ?? $active->first();
    }

    public static function offer(Tenant $tenant): ?array
    {
        if (!self::available($tenant)) {
            return null;
        }

        $config = self::config($tenant);

        return [
            'currency'      => Currency::of($tenant),
            'amounts'       => $config['amounts'],
            'free'          => (bool) $config['free'],
            'min'           => $config['min'],
            'max'           => $config['max'],
            'validity_days' => Loyalty::rules($tenant)['gift_card_validity_days'],
            'refund_days'   => (int) $config['refund_days'],
            'hold_hours'    => self::limits()['hold_hours'],
            'today'         => now($tenant->zone())->toDateString(),
            'last_day'      => now($tenant->zone())->addDays(self::MAX_DAYS_AHEAD)->toDateString(),
        ];
    }

    public static function present(Tenant $tenant): array
    {
        return [
            'config'   => self::config($tenant),
            'limits'   => self::limitsFor($tenant),
            'currency' => Currency::of($tenant),
            'blocker'  => self::blocker($tenant),
            'validity_days' => Loyalty::rules($tenant)['gift_card_validity_days'],
            'branches' => Branch::where('tenant_id', $tenant->id)->where('status', 'active')->orderBy('created_at')->get(['id', 'name'])->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->values()->all(),
        ];
    }

    public static function amount(array $config, mixed $asked, string $currency): float
    {
        $amount = round((float) $asked, 2);

        if (in_array($amount, $config['amounts'], true)) {
            return $amount;
        }

        if (!$config['free']) {
            throw ValidationException::withMessages(['amount' => 'Elige uno de los montos de la lista.']);
        }

        if ($amount < $config['min'] || $amount > $config['max']) {
            throw ValidationException::withMessages(['amount' => 'Elige un monto entre ' . Currency::format($config['min'], $currency) . ' y ' . Currency::format($config['max'], $currency) . '.']);
        }

        return $amount;
    }

    public static function buy(Tenant $tenant, Customer $customer, array $data): array
    {
        if ($why = self::available($tenant) ? null : 'Las gift cards no se venden en línea por ahora.') {
            throw ValidationException::withMessages(['amount' => $why]);
        }

        $config = self::config($tenant);
        $currency = Currency::of($tenant);
        $amount = self::amount($config, $data['amount'], $currency);
        $details = [
            'amount'          => $amount,
            'recipient_name'  => trim((string) $data['recipient_name']),
            'recipient_email' => mb_strtolower(trim((string) $data['recipient_email'])),
            'online'          => true,
            'sender_name'     => trim((string) $data['sender_name']),
            'message'         => trim((string) ($data['message'] ?? '')) ?: null,
            'deliver_on'      => $data['deliver_on'] ?? null,
        ];
        PaymentLinks::expireDue($tenant->id);

        return DB::transaction(function () use ($tenant, $customer, $config, $currency, $amount, $details): array {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["gift-online:{$customer->id}"]);
            $previous = self::previous($tenant, $customer->id);

            if ($previous && (json_decode((string) $previous->details, true) ?: []) == $details) {
                return ['token' => $previous->status === 'paid' ? null : (string) $previous->link, 'paid' => $previous->status === 'paid', 'reused' => true];
            }

            if ($previous && $previous->link_status === 'pending') {
                PaymentLinks::cancelForSale($previous->id, 'El cliente empezó otra compra de gift card.');
                PaymentLinks::dropAbandoned($tenant->id);
            }

            $spent = (float) self::purchases($tenant, $customer->id)->whereIn('s.status', ['paid', 'pending', 'partial'])
                ->where('s.created_at', '>=', now($tenant->zone())->startOfDay()->toIso8601String())->sum('s.total');

            if ($spent + $amount > $config['daily'] + 0.001) {
                throw ValidationException::withMessages(['amount' => 'Por seguridad, cada persona puede comprar hasta ' . Currency::format($config['daily'], $currency) . ' en gift cards por día.']);
            }

            $sale = self::sale($tenant, $customer, self::branch($tenant, $config), $amount, $details);

            return ['token' => (string) PaymentLinks::forSale($tenant, $sale, null)->token, 'paid' => false, 'reused' => false, 'sale' => $sale];
        });
    }

    private static function purchases(Tenant $tenant, string $customerId): \Illuminate\Database\Query\Builder
    {
        return DB::table('sales as s')->join('sale_items as i', 'i.sale_id', '=', 's.id')
            ->where('s.tenant_id', $tenant->id)->where('s.customer_id', $customerId)->where('s.notes', PackageSales::ONLINE_NOTE)->where('i.item_type', 'gift_card');
    }

    private static function previous(Tenant $tenant, string $customerId): ?object
    {
        return self::purchases($tenant, $customerId)->join('payment_links as l', 'l.sale_id', '=', 's.id')->whereIn('l.status', ['pending', 'confirming', 'review'])
            ->orderByDesc('l.created_at')->first(['s.*', 'l.token as link', 'l.status as link_status', 'i.details as details'])
            ?? self::purchases($tenant, $customerId)->where('s.status', 'paid')->where('s.created_at', '>=', now()->subSeconds(self::REPEAT_SECONDS)->toIso8601String())
                ->orderByDesc('s.created_at')->first(['s.*', DB::raw('null as link'), DB::raw('null as link_status'), 'i.details as details']);
    }

    private static function sale(Tenant $tenant, Customer $customer, Branch $branch, float $amount, array $details): object
    {
        $rules = Sales::rules($tenant);
        $lineTax = Taxes::forLine($tenant->id, 'gift_card', null, (float) $rules['tax_rate']);
        $totals = Sales::totals(['prices_include_tax' => true] + $rules, $amount, 0, 0, [['amount' => $amount] + $lineTax]);
        $id = (string) Str::uuid();

        DB::table('sales')->insert([
            'id' => $id, 'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id, 'code' => Codes::next($tenant->id, 'sale'),
            'status' => 'pending', 'subtotal' => $amount, 'discount' => 0, 'tax' => $totals['tax'], 'total' => $totals['total'], 'paid' => 0, 'balance' => $totals['total'],
            'tax_rate' => $rules['tax_rate'], 'prices_include_tax' => true, 'notes' => PackageSales::ONLINE_NOTE, 'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
        ] + Currency::column($tenant) + Taxes::saleColumns($totals));

        DB::table('sale_items')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'sale_id' => $id, 'item_type' => 'gift_card', 'reference_id' => null,
            'description' => "Gift card para {$details['recipient_name']}", 'quantity' => 1, 'unit_price' => $amount, 'discount' => 0, 'total' => $amount,
        ] + Taxes::itemColumns($lineTax) + ['position' => 0, 'details' => json_encode($details)]);

        return DB::table('sales')->where('id', $id)->first();
    }

    public static function isOnlineSale(?string $saleId): bool
    {
        return $saleId !== null && DB::table('sales as s')->join('sale_items as i', 'i.sale_id', '=', 's.id')->where('s.id', $saleId)
            ->where('s.notes', PackageSales::ONLINE_NOTE)->where('i.item_type', 'gift_card')->exists();
    }

    public static function code(string $tenantId): string
    {
        do {
            $letters = implode('', array_map(fn () => self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)], range(1, 12)));
            $code = 'GC-' . implode('-', str_split($letters, 4));
        } while (DB::table('gift_cards')->where('tenant_id', $tenantId)->where('code', $code)->exists());

        return $code;
    }

    public static function columns(Tenant $tenant, object $sale, array $details, int $validityDays): array
    {
        $deliver = self::deliverAt($tenant, $details['deliver_on'] ?? null);
        $hold = self::limits()['hold_hours'];
        $known = DB::table('gift_cards')->where('tenant_id', $tenant->id)->where('purchaser_customer_id', $sale->customer_id)->where('origin', 'online')
            ->where('status', '!=', 'cancelled')->whereNull('blocked_at')->where('created_at', '<=', now()->subHours($hold)->toIso8601String())->exists();

        return [
            'origin'      => 'online',
            'sender_name' => $details['sender_name'] ?? null,
            'message'     => $details['message'] ?? null,
            'deliver_at'  => $deliver,
            'usable_from' => $hold > 0 && !$known ? now()->addHours($hold) : null,
            'expires_at'  => $validityDays > 0 ? $deliver->copy()->addDays($validityDays) : null,
        ];
    }

    private static function deliverAt(Tenant $tenant, ?string $day): Carbon
    {
        $at = $day ? Carbon::parse($day, $tenant->zone())->setTime(self::DELIVERY_HOUR, 0)->utc() : now();

        return $at->isPast() ? now() : $at;
    }

    public static function issued(Tenant $tenant, string $cardId): void
    {
        $card = DB::table('gift_cards')->where('id', $cardId)->first();
        $buyer = Customer::find($card->purchaser_customer_id);
        $sale = DB::table('sales')->where('id', $card->sale_id)->first();
        $amount = Currency::format((float) $card->initial_amount, $sale->currency ?? Currency::of($tenant));
        $deliver = Carbon::parse($card->deliver_at);

        Messaging::queue($tenant, 'gift_card_bought', $buyer, [
            'Monto'  => $amount,
            'Para'   => (string) $card->recipient_name,
            'Fecha'  => $deliver->isFuture() ? 'el ' . Messaging::longDate($deliver->copy()->setTimezone($tenant->zone())) : 'hoy',
            'Portal' => Messaging::portalUrl(),
        ], ['branch_id' => $sale->branch_id, 'entity_type' => 'gift_card', 'entity_id' => $card->id, 'dedupe_key' => "gift-bought:{$card->id}"]);
        Notifier::giftCardBought($tenant, $card, $sale, $buyer);
        self::deliver($tenant, $card->id);
    }

    public static function deliverDue(): int
    {
        $sent = 0;
        $due = DB::table('gift_cards')->where('origin', 'online')->where('status', 'active')->whereNull('delivered_at')->whereNull('blocked_at')->where('deliver_at', '<=', now()->toIso8601String())
            ->whereNotIn('tenant_id', Backups\Restorer::pausedTenants())->orderBy('deliver_at')->limit(200)->get(['id', 'tenant_id']);

        foreach ($due as $card) {
            try {
                $sent += (int) Rls::asTenant($card->tenant_id, fn () => ($tenant = Tenant::with('settings')->find($card->tenant_id)) && self::deliver($tenant, $card->id));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $sent;
    }

    public static function deliver(Tenant $tenant, string $cardId, bool $again = false): bool
    {
        return DB::transaction(function () use ($tenant, $cardId, $again): bool {
            $card = DB::table('gift_cards')->where('tenant_id', $tenant->id)->where('id', $cardId)->lockForUpdate()->first();

            if (!$card || $card->origin !== 'online' || $card->status !== 'active' || $card->blocked_at || ($card->delivered_at && !$again) || Carbon::parse($card->deliver_at)->isFuture()) {
                return false;
            }

            $token = Str::random(48);
            $number = (int) $card->deliveries + 1;
            $currency = $card->sale_id ? DB::table('sales')->where('id', $card->sale_id)->value('currency') : null;
            $message = Messaging::queue($tenant, 'gift_card_delivery', null, [
                'Nombre' => (string) $card->recipient_name,
                'Regala' => (string) $card->sender_name,
                'Monto'  => Currency::format((float) $card->initial_amount, $currency ?? Currency::of($tenant)),
                'Mensaje' => (string) $card->message,
                'Vence'  => $card->expires_at ? Messaging::longDate(Carbon::parse($card->expires_at)->setTimezone($tenant->zone())) : 'sin fecha de vencimiento',
                'Enlace' => self::url($token),
            ], ['to' => $card->recipient_email, 'to_name' => $card->recipient_name, 'force' => true, 'must' => ['Enlace' => 'Ver mi gift card: [Enlace]'], 'entity_type' => 'gift_card', 'entity_id' => $card->id, 'dedupe_key' => "gift-delivery:{$card->id}:{$number}"]);

            if (!$message) {
                return false;
            }

            DB::table('gift_cards')->where('id', $card->id)->update(['view_token_hash' => hash('sha256', $token), 'delivered_at' => now(), 'deliveries' => $number, 'updated_at' => now()]);

            return true;
        });
    }

    public static function url(string $token): string
    {
        return rtrim((string) config('app.frontend_url'), '/') . "/regalo/{$token}";
    }

    public static function resend(Tenant $tenant, string $cardId, ?string $email, ?string $purchaserId = null): object
    {
        return DB::transaction(function () use ($tenant, $cardId, $email, $purchaserId): object {
            $card = DB::table('gift_cards')->where('tenant_id', $tenant->id)->where('id', $cardId)->where('origin', 'online')
                ->when($purchaserId, fn ($q) => $q->where('purchaser_customer_id', $purchaserId))->lockForUpdate()->first();
            abort_if($card === null, 404);

            if ($card->status !== 'active' || $card->blocked_at) {
                throw ValidationException::withMessages(['recipient_email' => $card->blocked_at ? 'Esta gift card está bloqueada mientras se revisa.' : 'Esta gift card ya no se puede enviar.']);
            }

            if ((int) $card->deliveries >= self::MAX_DELIVERIES) {
                throw ValidationException::withMessages(['recipient_email' => 'Ya se envió ' . self::MAX_DELIVERIES . ' veces. Da el código en persona o por teléfono desde el negocio.']);
            }

            $email = $email === null ? $card->recipient_email : mb_strtolower(trim($email));
            $changed = $email !== $card->recipient_email;

            if ($changed && $card->delivered_at && (float) $card->balance < (float) $card->initial_amount - 0.001) {
                throw ValidationException::withMessages(['recipient_email' => 'Ya se usó una parte de esta gift card, así que no se puede pasar a otro correo.']);
            }

            if ($changed) {
                DB::table('gift_cards')->where('id', $card->id)->update(['recipient_email' => $email, 'view_token_hash' => null, 'updated_at' => now()] + ($card->delivered_at ? ['code' => self::code($tenant->id)] : []));
            }

            if (!Carbon::parse($card->deliver_at)->isFuture()) {
                self::deliver($tenant, $card->id, true);
            }

            return DB::table('gift_cards')->where('id', $card->id)->first();
        });
    }

    public static function block(Tenant $tenant, string $cardId, bool $blocked, string $reason): array
    {
        return DB::transaction(function () use ($tenant, $cardId, $blocked, $reason): array {
            $card = DB::table('gift_cards')->where('tenant_id', $tenant->id)->where('id', $cardId)->lockForUpdate()->first();
            abort_if($card === null, 404);

            if ($blocked && ($card->status !== 'active' || $card->blocked_at)) {
                throw ValidationException::withMessages(['reason' => $card->blocked_at ? 'Esta gift card ya está bloqueada.' : 'Solo se bloquea una gift card vigente.']);
            }

            if (!$blocked && !$card->blocked_at) {
                throw ValidationException::withMessages(['reason' => 'Esta gift card no está bloqueada.']);
            }

            DB::table('gift_cards')->where('id', $card->id)->update(['blocked_at' => $blocked ? now() : null, 'block_reason' => $blocked ? mb_substr(trim($reason), 0, 255) : null, 'updated_at' => now()]);

            return [$card, DB::table('gift_cards')->where('id', $card->id)->first()];
        });
    }

    public static function assertUsable(Tenant $tenant, object $card, string $field): void
    {
        $why = match (true) {
            !empty($card->blocked_at) => 'está bloqueada mientras se revisa el pago',
            !empty($card->usable_from) && Carbon::parse($card->usable_from)->isFuture() => 'se puede usar desde el ' . Carbon::parse($card->usable_from)->setTimezone($tenant->zone())->locale('es')->isoFormat('D [de] MMMM [a las] HH:mm'),
            $card->sale_id && GatewayRefunds::open($card->sale_id)->isNotEmpty() => 'se está devolviendo',
            default => null,
        };

        if ($why) {
            throw ValidationException::withMessages([$field => "La gift card {$card->code} {$why}."]);
        }
    }

    public static function deliveryStates(Collection $cards): array
    {
        $messages = DB::table('messages')->where('entity_type', 'gift_card')->where('kind', 'gift_card_delivery')->whereIn('entity_id', $cards->pluck('id')->all())
            ->orderBy('created_at')->get(['entity_id', 'status'])->keyBy('entity_id');

        return $cards->mapWithKeys(function ($card) use ($messages) {
            $sent = $messages[$card->id]->status ?? null;
            $state = match (true) {
                $card->origin !== 'online' => null,
                $card->status === 'cancelled' => 'cancelled',
                $card->blocked_at !== null => 'blocked',
                $card->delivered_at === null => 'scheduled',
                in_array($sent, ['sent', 'simulated', 'delivered', 'read'], true) => 'sent',
                in_array($sent, ['failed', 'not_sent', 'cancelled'], true) => 'failed',
                default => 'sending',
            };

            return [$card->id => $state];
        })->all();
    }

    public static function boughtBy(Tenant $tenant, string $customerId): array
    {
        $cards = DB::table('gift_cards')->where('tenant_id', $tenant->id)->where('purchaser_customer_id', $customerId)->where('origin', 'online')->orderByDesc('created_at')->limit(50)->get();
        $states = self::deliveryStates($cards);

        return $cards->map(fn ($card) => [
            'id'              => $card->id,
            'amount'          => round((float) $card->initial_amount, 2),
            'recipient_name'  => $card->recipient_name,
            'recipient_email' => $card->recipient_email,
            'message'         => $card->message,
            'state'           => $states[$card->id],
            'deliver_at'      => Carbon::parse($card->deliver_at)->toIso8601String(),
            'delivered_at'    => $card->delivered_at ? Carbon::parse($card->delivered_at)->toIso8601String() : null,
            'expires_at'      => $card->expires_at ? Carbon::parse($card->expires_at)->toIso8601String() : null,
            'can_resend'      => $card->status === 'active' && !$card->blocked_at && (int) $card->deliveries < self::MAX_DELIVERIES,
        ])->values()->all();
    }

    public static function findByToken(string $token): ?object
    {
        return DB::table('gift_cards')->where('view_token_hash', hash('sha256', $token))->first();
    }

    public static function publicView(Tenant $tenant, object $card): array
    {
        $state = match (true) {
            $card->status === 'cancelled' => 'cancelled',
            $card->blocked_at !== null => 'blocked',
            $card->status === 'expired' || ($card->expires_at && Carbon::parse($card->expires_at)->isPast()) => 'expired',
            $card->status === 'redeemed' => 'used',
            $card->usable_from && Carbon::parse($card->usable_from)->isFuture() => 'waiting',
            default => 'ready',
        };
        $shown = in_array($state, ['ready', 'waiting'], true);
        $brand = Branding::present($tenant);

        return [
            'state'       => $state,
            'company'     => ['name' => Messaging::companyName($tenant), 'slug' => $tenant->slug, 'primary' => $brand['colors']['primary'], 'accent' => $brand['colors']['accent'], 'colors' => Branding::publicColors($tenant), 'logo' => $brand['logo_url']],
            'sender'      => $card->sender_name,
            'recipient'   => $card->recipient_name,
            'message'     => $card->message,
            'amount'      => round((float) $card->initial_amount, 2),
            'balance'     => $shown ? round((float) $card->balance, 2) : null,
            'currency'    => ($card->sale_id ? DB::table('sales')->where('id', $card->sale_id)->value('currency') : null) ?? Currency::of($tenant),
            'code'        => $shown ? $card->code : null,
            'usable_from' => $state === 'waiting' ? Carbon::parse($card->usable_from)->toIso8601String() : null,
            'expires_at'  => $card->expires_at ? Carbon::parse($card->expires_at)->toIso8601String() : null,
            'can_book'    => PublicBooking::open($tenant),
        ];
    }

    public static function outstanding(string $tenantId): array
    {
        $row = DB::table('gift_cards')->where('tenant_id', $tenantId)->where('status', 'active')->where('balance', '>', 0)->where('code', 'not like', CustomerCredit::PREFIX . '%')
            ->selectRaw('count(*) as total, coalesce(sum(balance), 0) as money')->first();

        return ['count' => (int) $row->total, 'amount' => round((float) $row->money, 2)];
    }
}
