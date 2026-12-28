<?php

namespace App\Support;

use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Professional;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Backups\Restorer;
use App\Support\Payments\MercadoPagoPaymentProvider;
use App\Support\Payments\PaymentProvider;
use App\Support\Payments\SimulatedPaymentProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

class PaymentLinks
{
    public const PROVIDERS = [
        'simulated'   => ['label' => 'Simulación', 'class' => SimulatedPaymentProvider::class],
        'culqi'       => ['label' => 'Culqi', 'class' => \App\Support\Payments\CulqiPaymentProvider::class],
        'niubiz'      => ['label' => 'Niubiz', 'class' => \App\Support\Payments\NiubizPaymentProvider::class],
        'izipay'      => ['label' => 'Izipay', 'class' => \App\Support\Payments\IzipayPaymentProvider::class],
        'mercadopago' => ['label' => 'Mercado Pago', 'class' => MercadoPagoPaymentProvider::class],
        'transfer'    => ['label' => 'Transferencia', 'class' => null],
    ];

    public const NOT_CONNECTED = 'Tu empresa todavía no recibe pagos en línea: conecta Culqi, Niubiz, Izipay o Mercado Pago en Configuración → Integraciones.';

    public const STATUS_LABELS = [
        'pending'   => 'Esperando pago',
        'confirming' => 'Pago recibido: por confirmar',
        'review'    => 'Comprobante en revisión',
        'paid'      => 'Pagado',
        'expired'   => 'Vencido',
        'cancelled' => 'Anulado',
        'failed'    => 'Rechazado',
    ];

    public const GATEWAY_METHODS = ['link', 'deposit'];

    public const WEBHOOK_PROVIDERS = ['culqi', 'mercadopago', 'izipay', 'simulated'];

    public const CONFIRM_GRACE_MINUTES = 30;

    public const CONFIRMING_MESSAGE = 'Recibimos tu pago. Falta el aviso de la pasarela que lo confirma: en unos segundos verás tu pago confirmado.';

    public const SLOT_TAKEN = 'Ese horario se acaba de ocupar. Elige otro.';

    public const HOLD_MINUTES = 10;

    public static function holdUntil(mixed $expiresAt): Carbon
    {
        $hold = now()->addMinutes(self::HOLD_MINUTES);
        $expires = Carbon::parse($expiresAt);

        return $expires->lt($hold) ? $expires : $hold;
    }

    public const PREFERENCE = ['culqi', 'niubiz', 'izipay', 'mercadopago'];

    public static function integrations(string $tenantId)
    {
        return DB::table('tenant_integrations')->where('tenant_id', $tenantId)->where('kind', 'payments')->get()->keyBy('provider');
    }

    public static function integration(string $tenantId, ?string $provider = null): ?object
    {
        $rows = self::integrations($tenantId);

        if ($provider !== null) {
            return $rows->get($provider);
        }

        foreach (self::PREFERENCE as $key) {
            $row = $rows->get($key);

            if ($row && $row->status === 'active' && $row->mode !== 'simulated') {
                return $row;
            }
        }

        return $rows->first();
    }

    public static function backupFor(string $tenantId, string $key): ?PaymentProvider
    {
        foreach (self::PREFERENCE as $other) {
            if ($other === $key) {
                continue;
            }

            $row = self::integration($tenantId, $other);

            if ($row && $row->status === 'active' && $row->mode !== 'simulated') {
                return self::providerFor($tenantId, $other);
            }
        }

        return null;
    }

    public static function simulationAllowed(): bool
    {
        return (bool) config('payments.simulation');
    }

    public static function provider(Tenant|string $tenant): ?PaymentProvider
    {
        $integration = self::integration($tenant instanceof Tenant ? $tenant->id : $tenant);
        $class = $integration && $integration->status === 'active' && $integration->mode !== 'simulated'
            ? (self::PROVIDERS[$integration->provider]['class'] ?? null)
            : null;

        if ($class && $class !== SimulatedPaymentProvider::class) {
            return new $class($integration);
        }

        return self::simulationAllowed() ? new SimulatedPaymentProvider() : null;
    }

    public static function available(Tenant|string $tenant): bool
    {
        return self::provider($tenant) !== null || CustomerTransfers::enabled($tenant instanceof Tenant ? $tenant->id : $tenant);
    }

    public static function providerFor(string $tenantId, string $key): ?PaymentProvider
    {
        if ($key === 'simulated') {
            return self::simulationAllowed() ? new SimulatedPaymentProvider() : null;
        }

        $integration = self::integration($tenantId, $key);
        $class = self::PROVIDERS[$key]['class'] ?? null;

        return $class && $integration ? new $class($integration) : null;
    }

    public static function providerByKey(string $key): ?PaymentProvider
    {
        if ($key === 'simulated') {
            return self::simulationAllowed() ? new SimulatedPaymentProvider() : null;
        }

        $class = self::PROVIDERS[$key]['class'] ?? null;

        return $class ? new $class(null) : null;
    }

    public static function url(string $token): string
    {
        return rtrim((string) config('app.frontend_url'), '/') . '/pay/' . $token;
    }

    public static function priceAt(object $service, ?string $branchId): float
    {
        if ($branchId && !empty($service->id)) {
            $price = DB::table('service_branch_prices')->where('service_id', $service->id)->where('branch_id', $branchId)->value('price');
            if ($price !== null) {
                return (float) $price;
            }
        }

        return (float) $service->price;
    }

    public static function depositAmount(object $service, ?string $branchId = null, ?float $price = null): float
    {
        if (!$service->requires_deposit) {
            return 0.0;
        }

        $price ??= self::priceAt($service, $branchId);
        $value = (float) ($service->deposit_value ?? 30);

        $amount = ($service->deposit_type ?? 'percent') === 'amount'
            ? min($value, $price)
            : $price * min(100, $value) / 100;

        return max(0, round($amount, 2));
    }

    public static function depositLabel(object $service): string
    {
        return ($service->deposit_type ?? 'percent') === 'amount'
            ? Currency::format((float) $service->deposit_value, $service->currency ?? null)
            : rtrim(rtrim(number_format((float) $service->deposit_value, 2), '0'), '.') . ' %';
    }

    public static function expireDue(?string $tenantId = null): void
    {
        DB::table('payment_links')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->where('status', 'pending')
            ->where('expires_at', '<', now())
            ->update(['status' => 'expired', 'updated_at' => now()]);

        self::dropAbandoned($tenantId);
    }

    public static function dropAbandoned(?string $tenantId = null): void
    {
        $sales = DB::table('sales')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->where('notes', PackageSales::ONLINE_NOTE)
            ->where(fn ($q) => $q->where(fn ($p) => $p->where('status', 'pending')->where('paid', 0))
                ->orWhere(fn ($p) => $p->where('status', 'partial')->whereNotExists(fn ($x) => $x->from('payments')->whereColumn('payments.sale_id', 'sales.id')->where('payments.status', 'confirmed')->where('payments.method', '!=', 'points'))))
            ->whereNotExists(fn ($q) => $q->from('payment_links')->whereColumn('payment_links.sale_id', 'sales.id')->whereIn('payment_links.status', ['pending', 'confirming', 'review']))
            ->get();

        foreach ($sales as $sale) {
            try {
                if ($sale->status === 'partial') {
                    $sale = DB::transaction(fn () => Loyalty::returnOnlinePoints($sale));
                }

                Refunds::void($sale, 'El cliente no completó el pago en línea.');
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    public static function latestForSale(string $saleId): ?object
    {
        $link = DB::table('payment_links')->where('sale_id', $saleId)->orderByRaw("status = 'pending' desc")->orderByDesc('created_at')->first();

        if ($link && self::check($link)) {
            $link = DB::table('payment_links')->where('id', $link->id)->first();
        }

        if ($link && $link->status === 'pending' && Carbon::parse($link->expires_at)->isPast()) {
            DB::table('payment_links')->where('id', $link->id)->update(['status' => 'expired', 'updated_at' => now()]);
            $link->status = 'expired';
        }

        return $link;
    }

    private static function token(): string
    {
        return Str::lower(Str::random(40));
    }

    public static function forSale(Tenant $tenant, object $sale, ?User $user, ?float $amount = null): object
    {
        if (!in_array($sale->status, ['pending', 'partial'], true) || (float) $sale->balance <= 0) {
            throw ValidationException::withMessages(['link' => 'Esta venta no tiene saldo por cobrar.']);
        }

        $current = self::latestForSale($sale->id);

        if ($current && $current->status === 'pending') {
            throw ValidationException::withMessages(['link' => 'Esta venta ya tiene un link esperando pago. Anúlalo si necesitas uno nuevo.']);
        }

        $items = DB::table('sale_items')->where('sale_id', $sale->id)->pluck('description')->implode(', ');
        $hours = max(1, (int) AppointmentFlow::rule($tenant, 'payments.link_hours'));

        return self::create($tenant, [
            'branch_id'   => $sale->branch_id,
            'purpose'     => 'sale',
            'amount'      => $amount !== null ? round(min($amount, (float) $sale->balance), 2) : round((float) $sale->balance, 2),
            'currency'    => $sale->currency ?? Currency::of($tenant),
            'description' => mb_substr(($amount !== null ? "adelanto de la venta {$sale->code}" : "Venta {$sale->code}") . ($items ? " · {$items}" : ''), 0, 255),
            'sale_id'     => $sale->id,
            'customer_id' => $sale->customer_id,
            'expires_at'  => now()->addHours($hours),
            'created_by'  => $user?->id,
        ]);
    }

    public static function forDeposit(Tenant $tenant, Customer $customer, Service $service, Branch $branch, Professional $professional, Carbon $start, Carbon $end, ?string $dependentId, ?string $notes, ?float $amount = null): object
    {
        $minutes = max(5, (int) AppointmentFlow::rule($tenant, 'booking.deposit_minutes'));
        $when = $start->copy()->locale('es')->isoFormat('ddd D [de] MMM, HH:mm');
        $quote = OffPeak::quote($tenant, $service, $branch, $start);

        DB::table('payment_links')
            ->where('tenant_id', $tenant->id)
            ->where('customer_id', $customer->id)
            ->where('purpose', 'deposit')
            ->where('status', 'pending')
            ->update(['status' => 'cancelled', 'cancel_reason' => 'Lo reemplazó una reserva nueva.', 'updated_at' => now()]);

        return self::create($tenant, [
            'branch_id'             => $branch->id,
            'purpose'               => 'deposit',
            'amount'                => $amount ?? self::depositAmount($service, $branch->id, $quote['price']),
            'currency'              => Currency::of($tenant),
            'description'           => mb_substr("adelanto de {$service->name} · {$when}", 0, 255),
            'customer_id'           => $customer->id,
            'service_id'            => $service->id,
            'professional_id'       => $professional->id,
            'customer_dependent_id' => $dependentId,
            'starts_at'             => $start->copy()->utc(),
            'ends_at'               => $end->copy()->utc(),
            'notes'                 => $notes,
            'booking_price'         => $quote['price'],
            'booking_list_price'    => $quote['list_price'],
            'booking_off_peak_percent' => $quote['off_peak_percent'],
            'expires_at'            => now()->addMinutes($minutes),
        ] + ['held_until' => self::holdUntil(now()->addMinutes($minutes))] + Channels::linkColumn());
    }

    private static function create(Tenant $tenant, array $values): object
    {
        $id = (string) Str::uuid();
        $provider = self::provider($tenant);

        if (!$provider && !CustomerTransfers::enabled($tenant->id)) {
            throw ValidationException::withMessages(['link' => self::NOT_CONNECTED]);
        }

        $values += ['id' => $id, 'tenant_id' => $tenant->id, 'token' => self::token(), 'provider' => $provider?->key() ?? 'transfer', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()];

        if ($provider?->simulated()) {
            $values['external_id'] = $provider->checkout((object) $values)['external_id'] ?? null;
        }

        DB::table('payment_links')->insert($values);

        return DB::table('payment_links')->where('id', $id)->first();
    }

    public static function present(?object $link): ?array
    {
        if (!$link) {
            return null;
        }

        $iso = fn ($value) => $value ? Carbon::parse($value)->toIso8601String() : null;

        return [
            'id'            => $link->id,
            'url'           => self::url($link->token),
            'purpose'       => $link->purpose,
            'status'        => $link->status,
            'status_label'  => self::STATUS_LABELS[$link->status] ?? $link->status,
            'amount'        => round((float) $link->amount, 2),
            'currency'      => $link->currency,
            'description'   => Str::ucfirst((string) $link->description),
            'expires_at'    => $iso($link->expires_at),
            'held_until'    => $link->purpose === 'deposit' && $link->status === 'pending' ? $iso($link->held_until ?? null) : null,
            'paid_at'       => $iso($link->paid_at),
            'cancel_reason' => $link->cancel_reason,
            'provider'      => self::PROVIDERS[$link->provider]['label'] ?? $link->provider,
            'simulated'     => $link->provider === 'simulated',
        ];
    }

    public static function cancel(object $link, string $reason): void
    {
        DB::table('payment_links')->where('id', $link->id)->whereIn('status', ['pending', 'confirming'])
            ->update(['status' => 'cancelled', 'cancel_reason' => mb_substr($reason, 0, 255), 'updated_at' => now()]);
    }

    public static function cancelForSale(string $saleId, string $reason): void
    {
        DB::table('payment_links')->where('sale_id', $saleId)->whereIn('status', ['pending', 'confirming'])
            ->update(['status' => 'cancelled', 'cancel_reason' => mb_substr($reason, 0, 255), 'updated_at' => now()]);
    }

    public static function slotTaken(Tenant $tenant, object $link): ?string
    {
        $service = Service::where('tenant_id', $tenant->id)->with('status')->find($link->service_id);
        $professional = Professional::where('tenant_id', $tenant->id)->with('status')->find($link->professional_id);
        $branch = Branch::where('tenant_id', $tenant->id)->find($link->branch_id);

        if (!$service || !$professional || !$branch) {
            return 'Ese servicio u horario ya no está disponible. Elige otro.';
        }

        $timezone = AppointmentScheduler::timezone($branch, $tenant);
        $start = Carbon::parse($link->starts_at)->setTimezone($timezone);
        $duration = (int) Carbon::parse($link->starts_at)->diffInMinutes(Carbon::parse($link->ends_at));
        $previous = AppointmentScheduler::$ignoreLink;
        AppointmentScheduler::$ignoreLink = $link->id;

        try {
            $check = (new AppointmentScheduler($tenant))->check($service, $professional, $branch, $start, $duration);
        } finally {
            AppointmentScheduler::$ignoreLink = $previous;
        }

        return $check['ok'] ? null : self::SLOT_TAKEN;
    }

    public static function publicView(string $token): ?array
    {
        $link = DB::table('payment_links')->where('token', $token)->first();

        if (!$link) {
            return null;
        }

        $tenant = Tenant::with('settings')->find($link->tenant_id);
        self::check($link);
        self::expireDue($link->tenant_id);
        $link = DB::table('payment_links')->where('id', $link->id)->first();

        if ($link->status === 'pending' && $link->provider === 'simulated' && !self::simulationAllowed()) {
            self::cancel($link, 'Este link era de prueba y ya no sirve. Pide uno nuevo a la empresa.');
            $link = DB::table('payment_links')->where('id', $link->id)->first();
        }

        if ($link->status === 'pending' && $link->purpose === 'deposit' && ($taken = self::slotTaken($tenant, $link))) {
            self::cancel($link, $taken);
            $link = DB::table('payment_links')->where('id', $link->id)->first();
        }

        $company = DB::table('companies')->where('tenant_id', $tenant->id)->orderBy('created_at')->first();
        $branch = $link->branch_id ? Branch::find($link->branch_id) : null;
        $timezone = $branch ? AppointmentScheduler::timezone($branch, $tenant) : ($tenant->zone());
        $lastEvent = DB::table('payment_events')->where('payment_link_id', $link->id)->orderByDesc('created_at')->first();

        $booking = null;

        if ($link->purpose === 'deposit') {
            $service = Service::find($link->service_id);
            $booking = [
                'service'      => $service?->name,
                'professional' => Professional::find($link->professional_id)?->display_name,
                'branch'       => $branch?->name,
                'starts_at'    => $link->starts_at ? Carbon::parse($link->starts_at)->setTimezone($timezone)->format('Y-m-d\TH:i') : null,
            ] + self::bookingPrice($tenant, $link, $service, $branch);
        }

        return [
            'status'       => $link->status,
            'status_label' => self::STATUS_LABELS[$link->status] ?? $link->status,
            'purpose'      => $link->purpose,
            'online_package' => $link->sale_id && DB::table('sales')->where('id', $link->sale_id)->value('notes') === PackageSales::ONLINE_NOTE,
            'online_gift'  => OnlineGiftCards::isOnlineSale($link->sale_id),
            'amount'       => round((float) $link->amount, 2),
            'currency'     => $link->currency,
            'currency_info' => Currency::present($link->currency),
            'description'  => Str::ucfirst((string) $link->description),
            'expires_at'   => Carbon::parse($link->expires_at)->toIso8601String(),
            'held_until'   => $link->status === 'pending' && $link->purpose === 'deposit' && !empty($link->held_until) && Carbon::parse($link->held_until)->isFuture() ? Carbon::parse($link->held_until)->toIso8601String() : null,
            'paid_at'      => $link->paid_at ? Carbon::parse($link->paid_at)->toIso8601String() : null,
            'reason'       => $link->cancel_reason,
            'rejected'     => $link->status === 'pending' && $lastEvent?->event === 'payment.rejected',
            'simulated'    => $link->provider === 'simulated',
            'provider'     => self::PROVIDERS[$link->provider]['label'] ?? $link->provider,
            'gateway'      => $link->provider,
            'locked'       => $link->status === 'pending' && $link->purpose === 'deposit' && Subscriptions::lockedFor($link->tenant_id),
            'company'      => [
                'name'  => $company->trade_name ?? $tenant->name,
                'color' => Branding::colors($tenant)['primary'],
                'logo'  => $tenant->settings?->logo_url ?? null,
            ],
            'booking'      => $booking,
            'appointment'  => $link->appointment_id ? DB::table('appointments')->where('id', $link->appointment_id)->value('code') : null,
            'culqi'        => $link->status === 'pending' && $link->provider === 'culqi' ? self::culqiCheckout($link, $company->trade_name ?? $tenant->name) : null,
            'transfer'     => CustomerTransfers::publicOptions($link),
            'voucher'      => CustomerTransfers::voucherView($link),
            'conversion'   => BookingConversion::view($tenant, $link, $booking),
        ];
    }

    private static function culqiCheckout(object $link, string $title): ?array
    {
        $provider = self::providerFor($link->tenant_id, 'culqi');

        if (!$provider instanceof \App\Support\Payments\CulqiPaymentProvider || $provider->publicKey() === '') {
            return null;
        }

        return [
            'public_key'  => $provider->publicKey(),
            'script'      => (string) config('payments.culqi.script'),
            'title'       => $title,
            'description' => Str::ucfirst((string) $link->description),
            'amount'      => \App\Support\Payments\CulqiClient::cents((float) $link->amount),
            'currency'    => $link->currency ?? 'PEN',
            'email'       => $link->customer_id ? DB::table('customers')->where('id', $link->customer_id)->value('email') : null,
        ];
    }

    public static function niubizForm(string $token, string $ip): string
    {
        $link = DB::table('payment_links')->where('token', $token)->first();
        abort_unless($link && $link->provider === 'niubiz', 404, 'Este link de pago no existe.');

        if ($link->status !== 'pending' || Carbon::parse($link->expires_at)->isPast() || !$link->external_id) {
            throw ValidationException::withMessages(['link' => 'Este link ya no está esperando pago.']);
        }

        $provider = self::providerFor($link->tenant_id, 'niubiz');
        abort_unless($provider instanceof \App\Support\Payments\NiubizPaymentProvider, 422, self::NOT_CONNECTED);
        $tenant = Tenant::with('settings')->find($link->tenant_id);
        $company = DB::table('companies')->where('tenant_id', $link->tenant_id)->orderBy('created_at')->first();
        $email = $link->customer_id ? DB::table('customers')->where('id', $link->customer_id)->value('email') : null;

        return $provider->form($link, $ip, $email, (string) ($company->trade_name ?? $tenant?->name ?? 'Pago'), $tenant?->settings?->logo_url ?? null);
    }

    public static function payWithNiubiz(string $token, string $transactionToken): array
    {
        return ChargeLock::attempt(self::tenantOfLink($token), "link:{$token}", fn () => self::chargeNiubiz($token, $transactionToken))
            ?? ['status' => 'ignored', 'message' => ChargeLock::BUSY];
    }

    private static function tenantOfLink(string $token): string
    {
        $tenantId = DB::table('payment_links')->where('token', $token)->value('tenant_id');
        abort_unless($tenantId !== null, 404, 'Este link de pago no existe.');

        return (string) $tenantId;
    }

    private static function chargeNiubiz(string $token, string $transactionToken): array
    {
        $link = DB::table('payment_links')->where('token', $token)->first();
        abort_unless($link && $link->provider === 'niubiz', 404, 'Este link de pago no existe.');

        if ($link->status !== 'pending' || Carbon::parse($link->expires_at)->isPast()) {
            return ['status' => 'ignored', 'message' => 'Este link ya no está esperando pago.'];
        }

        if ($link->purpose === 'deposit' && ($taken = self::slotTaken(Tenant::find($link->tenant_id), $link))) {
            self::cancel($link, $taken);

            return ['status' => 'ignored', 'message' => $taken];
        }

        $provider = self::providerFor($link->tenant_id, 'niubiz');
        abort_unless($provider instanceof \App\Support\Payments\NiubizPaymentProvider, 422, self::NOT_CONNECTED);

        $event = $provider->authorize($link, $transactionToken);

        if ($event['type'] !== 'payment.approved') {
            $result = self::handle('niubiz', $event, $link->tenant_id);

            return ['status' => 'rejected', 'message' => $event['message'] ?? $result['message']];
        }

        $result = self::markConfirming($link, 'niubiz', $event);
        $confirmed = self::check(DB::table('payment_links')->where('id', $link->id)->first(), true, true);

        return $confirmed ?? $result;
    }

    public static function payWithCulqi(string $token, string $culqiToken, ?string $email, ?array $authentication = null, ?string $device = null): array
    {
        return ChargeLock::run(self::tenantOfLink($token), "link:{$token}", 'link', fn () => self::chargeCulqi($token, $culqiToken, $email, $authentication, $device));
    }

    private static function chargeCulqi(string $token, string $culqiToken, ?string $email, ?array $authentication, ?string $device): array
    {
        $link = DB::table('payment_links')->where('token', $token)->first();
        abort_unless($link, 404, 'Este link de pago no existe.');

        if ($link->status !== 'pending' || Carbon::parse($link->expires_at)->isPast() || $link->provider !== 'culqi') {
            throw ValidationException::withMessages(['link' => 'Este link ya no está esperando pago.']);
        }

        if ($link->purpose === 'deposit' && Subscriptions::lockedFor($link->tenant_id)) {
            throw ValidationException::withMessages(['link' => Subscriptions::PORTAL_LOCKED]);
        }

        if ($link->purpose === 'deposit' && ($taken = self::slotTaken(Tenant::find($link->tenant_id), $link))) {
            self::cancel($link, $taken);
            throw ValidationException::withMessages(['link' => $taken]);
        }

        $provider = self::providerFor($link->tenant_id, 'culqi');
        abort_unless($provider instanceof \App\Support\Payments\CulqiPaymentProvider, 422, self::NOT_CONNECTED);

        $email = $email ?: ($link->customer_id ? DB::table('customers')->where('id', $link->customer_id)->value('email') : null);
        $result = $provider->charge($link, $culqiToken, $email, $authentication, $device);

        if (\App\Support\Payments\CulqiClient::needsAuthentication($result) && !$authentication) {
            IntegrationLog::write($link->tenant_id, 'payments', 'culqi', 'charge', true, 'El banco pidió la verificación 3DS: se le mostró al cliente.');

            return [
                'status'    => 'needs_3ds',
                'message'   => 'Tu banco pide confirmar que eres tú. Sigue los pasos que aparecen en pantalla.',
                'three_ds'  => [
                    'script'     => (string) config('payments.culqi.three_ds'),
                    'public_key' => $provider->publicKey(),
                    'amount'     => \App\Support\Payments\CulqiClient::cents((float) $link->amount),
                    'currency'   => $link->currency ?? 'PEN',
                    'email'      => $email,
                    'return_url' => self::url($link->token),
                    'token'      => $culqiToken,
                ],
            ];
        }

        if (\App\Support\Payments\CulqiClient::unavailable($result) && ($backup = self::backupFor($link->tenant_id, 'culqi'))) {
            DB::table('payment_links')->where('id', $link->id)->update(['provider' => $backup->key(), 'external_id' => null, 'checkout_url' => null, 'updated_at' => now()]);

            return self::start($token) + ['message' => 'Culqi no respondió. Te llevamos a ' . (self::PROVIDERS[$backup->key()]['label'] ?? 'otra pasarela') . ' para que pagues ahí.'];
        }

        $event = \App\Support\Payments\CulqiPaymentProvider::event($result, $link->token);

        if ($event['type'] === 'payment.approved') {
            DB::table('payment_links')->where('id', $link->id)->update(['external_id' => $event['external_id'], 'updated_at' => now()]);

            return self::markConfirming(DB::table('payment_links')->where('id', $link->id)->first(), 'culqi', $event);
        }

        self::handle('culqi', $event);

        throw ValidationException::withMessages(['link' => $result['message'] ?? 'El pago fue rechazado. Prueba con otra tarjeta.']);
    }

    public static function start(string $token): array
    {
        $link = DB::table('payment_links')->where('token', $token)->first();
        abort_unless($link, 404, 'Este link de pago no existe.');

        self::check($link, true);
        $link = DB::table('payment_links')->where('id', $link->id)->first();

        if ($link->status !== 'pending' || Carbon::parse($link->expires_at)->isPast()) {
            throw ValidationException::withMessages(['link' => 'Este link ya no está esperando pago.']);
        }

        if ($link->purpose === 'deposit' && Subscriptions::lockedFor($link->tenant_id)) {
            throw ValidationException::withMessages(['link' => Subscriptions::PORTAL_LOCKED]);
        }

        if ($link->purpose === 'deposit') {
            self::rehold($link);
        }

        $provider = self::providerFor($link->tenant_id, $link->provider);
        abort_unless($provider && !$provider->simulated(), 422, self::NOT_CONNECTED);

        if ($link->external_id && $link->checkout_url) {
            $current = $provider->status($link->external_id);

            if ($current && $current['type'] === 'payment.pending') {
                return ['checkout_url' => $link->checkout_url];
            }
        }

        $email = $link->customer_id ? DB::table('customers')->where('id', $link->customer_id)->value('email') : null;
        $order = $provider->checkout((object) (['description' => Str::ucfirst((string) $link->description)] + (array) $link + ['email' => $email, 'attempt' => Str::lower(Str::random(8))]));

        DB::table('payment_links')->where('id', $link->id)->update([
            'external_id'  => $order['external_id'],
            'checkout_url' => $order['checkout_url'],
            'updated_at'   => now(),
        ]);

        return ['checkout_url' => $order['checkout_url']];
    }

    public static function rehold(object $link): void
    {
        if ($link->status !== 'pending' || $link->purpose !== 'deposit') {
            return;
        }

        $taken = DB::transaction(function () use ($link) {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['appointments:' . $link->tenant_id]);

            if ($taken = self::slotTaken(Tenant::find($link->tenant_id), $link)) {
                self::cancel($link, $taken);

                return $taken;
            }

            DB::table('payment_links')->where('id', $link->id)->update(['held_until' => self::holdUntil($link->expires_at), 'updated_at' => now()]);

            return null;
        });

        if ($taken) {
            throw ValidationException::withMessages(['link' => $taken]);
        }
    }

    public static function check(object $link, bool $force = false, bool $reconcile = false): ?array
    {
        if (!in_array($link->status, ['pending', 'confirming', 'expired', 'cancelled'], true) || !$link->external_id || $link->provider === 'simulated') {
            return null;
        }

        if (!$force && $link->checked_at && Carbon::parse($link->checked_at)->gt(now()->subSeconds(5))) {
            return null;
        }

        DB::table('payment_links')->where('id', $link->id)->update(['checked_at' => now()]);
        $provider = self::providerFor($link->tenant_id, $link->provider);

        try {
            $event = $provider?->status($link->external_id);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        if (!$event || $event['type'] === 'payment.pending') {
            return null;
        }

        if ($event['type'] === 'payment.approved' && !$reconcile && in_array($link->provider, self::WEBHOOK_PROVIDERS, true)) {
            return $link->status === 'pending' ? self::markConfirming($link, $link->provider, $event) : null;
        }

        return self::handle($link->provider, $event);
    }

    public static function waitsForNotice(string $provider): bool
    {
        return in_array($provider, self::WEBHOOK_PROVIDERS, true);
    }

    public static function markConfirming(object $link, string $provider, array $event): array
    {
        $values = ['status' => 'confirming', 'updated_at' => now(), 'confirming_at' => now(), 'gateway_reference' => mb_substr((string) ($event['external_id'] ?? $event['reference'] ?? ''), 0, 120) ?: null];

        if ($link->purpose === 'deposit') {
            $values['held_until'] = now()->addDay();
        }

        $changed = DB::table('payment_links')->where('id', $link->id)->where('status', 'pending')->update($values);

        if ($changed) {
            self::log($link, $provider, ['event_id' => $event['event_id'] . ':recibido', 'type' => 'payment.received', 'payload' => $event['payload'] ?? []], 'processed', self::waitsForNotice($provider)
                ? 'La pasarela aceptó el cobro: falta su aviso para confirmarlo.'
                : 'La pasarela aceptó el cobro: se confirma consultando su estado.');
        }

        return ['status' => 'confirming', 'message' => self::CONFIRMING_MESSAGE];
    }

    public static function checkPending(): int
    {
        $count = 0;

        DB::table('payment_links')
            ->whereIn('status', ['pending', 'confirming', 'expired', 'cancelled'])
            ->whereNotIn('tenant_id', Restorer::pausedTenants())
            ->where('provider', '!=', 'simulated')
            ->whereNotNull('external_id')
            ->where('created_at', '>', now()->subDays(3))
            ->orderBy('created_at')
            ->limit(200)
            ->get()
            ->each(function ($link) use (&$count) {
                $reconcile = !self::waitsForNotice($link->provider)
                    || ($link->status === 'confirming' && Carbon::parse($link->confirming_at ?? $link->updated_at)->lt(now()->subMinutes(self::CONFIRM_GRACE_MINUTES)));

                if (Rls::asTenant($link->tenant_id, fn () => self::check($link, true, $reconcile))) {
                    $count++;
                }
            });

        return $count;
    }

    public static function simulate(string $token, string $result): array
    {
        $link = DB::table('payment_links')->where('token', $token)->first();
        abort_unless($link && $link->provider === 'simulated' && self::simulationAllowed(), 404);

        $event = [
            'event_id'  => 'evt_' . Str::lower(Str::random(16)),
            'type'      => $result === 'approved' ? 'payment.approved' : 'payment.rejected',
            'reference' => $link->external_id ?? $link->token,
            'amount'    => (float) $link->amount,
            'payload'   => ['simulated' => true, 'result' => $result],
        ];

        if ($result !== 'approved') {
            return self::handle('simulated', $event);
        }

        $answer = self::markConfirming($link, 'simulated', $event);

        if ($answer['status'] === 'confirming') {
            $tenantId = $link->tenant_id;
            app()->terminating(fn () => self::sendSimulatedNotice($tenantId, $event));
        }

        return $answer;
    }

    public static function sendSimulatedNotice(string $tenantId, array $event): array
    {
        $body = json_encode([
            'event_id'  => $event['event_id'],
            'type'      => $event['type'],
            'reference' => $event['reference'],
            'amount'    => $event['amount'],
            'simulated' => true,
        ]);

        $request = \Illuminate\Http\Request::create('/api/webhooks/payments/simulated/' . $tenantId, 'POST', [], [], [], [
            'CONTENT_TYPE'     => 'application/json',
            'HTTP_X_SIGNATURE' => SimulatedPaymentProvider::sign($body),
        ], $body);

        $controller = app(\App\Http\Controllers\Api\PaymentController::class);

        try {
            $response = Rls::asTenant($tenantId, fn () => $controller->webhook($request, 'simulated', $tenantId));
        } catch (\Throwable $e) {
            report($e);

            return ['status' => 'failed'];
        }

        return $response instanceof \Illuminate\Http\JsonResponse ? (array) $response->getData(true) : ['status' => 'processed'];
    }

    public static function checkConfirming(): int
    {
        $count = 0;

        DB::table('payment_links')
            ->where('status', 'confirming')
            ->whereNotIn('tenant_id', Restorer::pausedTenants())
            ->where('provider', '!=', 'simulated')
            ->whereNotNull('external_id')
            ->where(fn ($q) => $q->whereNotIn('provider', self::WEBHOOK_PROVIDERS)->orWhere('confirming_at', '<', now()->subMinutes(self::CONFIRM_GRACE_MINUTES)))
            ->orderBy('confirming_at')
            ->limit(100)
            ->get()
            ->each(function ($link) use (&$count) {
                if (Rls::asTenant($link->tenant_id, fn () => self::check($link, true, true))) {
                    $count++;
                }
            });

        return $count;
    }

    private static function log(?object $link, string $provider, array $event, string $status, ?string $message): void
    {
        DB::table('payment_events')->insertOrIgnore([
            'id'              => (string) Str::uuid(),
            'tenant_id'       => $link?->tenant_id,
            'payment_link_id' => $link?->id,
            'provider'        => $provider,
            'event_id'        => mb_substr($event['event_id'], 0, 190),
            'event'           => mb_substr($event['type'], 0, 60),
            'status'          => $status,
            'message'         => $message ? mb_substr($message, 0, 255) : null,
            'payload'         => json_encode($event['payload'] ?? $event),
            'created_at'      => now(),
        ]);
    }

    public static function handle(string $provider, array $event, ?string $tenantId = null): array
    {
        Restorer::assertOpen($tenantId);

        return DB::transaction(function () use ($provider, $event, $tenantId) {
            $link = DB::table('payment_links')
                ->where('provider', $provider)
                ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
                ->where(fn ($q) => $q->where('external_id', $event['reference'])->orWhere('token', $event['reference']))
                ->lockForUpdate()
                ->first();

            if (DB::table('payment_events')->where('provider', $provider)->where('event_id', $event['event_id'])->exists()) {
                return ['status' => 'duplicate', 'message' => 'Este aviso ya se había recibido: no se registra dos veces.'];
            }

            if (!$link) {
                self::log(null, $provider, $event, 'ignored', 'No hay un link con esa referencia.');

                return ['status' => 'ignored', 'message' => 'No hay un link con esa referencia.'];
            }

            Restorer::assertOpen($link->tenant_id);

            if ($link->status === 'pending' && Carbon::parse($link->expires_at)->isPast()) {
                DB::table('payment_links')->where('id', $link->id)->update(['status' => 'expired', 'updated_at' => now()]);
                $link->status = 'expired';
            }

            if ($event['type'] === 'payment.rejected') {
                if ($link->status === 'confirming') {
                    DB::table('payment_links')->where('id', $link->id)->update(['status' => 'pending', 'updated_at' => now()] + ($link->purpose === 'deposit' ? ['held_until' => self::holdUntil($link->expires_at)] : []));
                }

                self::log($link, $provider, $event, 'processed', 'Pago rechazado: el cliente puede intentarlo de nuevo.');

                return ['status' => 'rejected', 'message' => 'El pago fue rechazado. Puedes intentarlo con otra tarjeta u otro medio.'];
            }

            if ($event['type'] !== 'payment.approved') {
                self::log($link, $provider, $event, 'ignored', 'Aviso sin cambios en el pago.');

                return ['status' => 'ignored', 'message' => 'Aviso sin cambios en el pago.'];
            }

            if (isset($event['amount']) && (float) $event['amount'] + 0.001 < (float) $link->amount) {
                self::log($link, $provider, $event, 'ignored', 'El monto pagado (' . Currency::format((float) $event['amount'], $link->currency) . ') es menor que el del link: no se registró.');

                return ['status' => 'ignored', 'message' => 'El monto pagado no coincide con el del link.'];
            }

            $tenant = Tenant::with(['settings', 'activeSubscription.plan'])->find($link->tenant_id);

            if (!in_array($link->status, ['pending', 'confirming'], true)) {
                return self::refundUnexpected($tenant, $link, $provider, $event, $link->status === 'paid'
                    ? 'Este link ya estaba pagado'
                    : 'Este link ya no estaba vigente (' . mb_strtolower(self::STATUS_LABELS[$link->status] ?? $link->status) . ')');
            }

            return $link->purpose === 'deposit'
                ? self::confirmDeposit($tenant, $link, $provider, $event)
                : self::confirmSale($tenant, $link, $provider, $event);
        });
    }

    public static function confirmVoucher(Tenant $tenant, object $link, object $voucher): array
    {
        $event = [
            'event_id'    => 'voucher:' . $voucher->id,
            'type'        => 'payment.approved',
            'reference'   => $voucher->operation_number,
            'external_id' => $voucher->operation_number,
            'amount'      => (float) $link->amount,
            'payload'     => ['voucher_id' => $voucher->id, 'method' => $voucher->method, 'account' => $voucher->account_label],
        ];

        DB::table('payment_links')->where('id', $link->id)->update(['provider' => 'transfer', 'status' => 'pending', 'updated_at' => now()]);
        $link->provider = 'transfer';
        $link->status = 'pending';

        if ($link->purpose === 'deposit') {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['appointments:' . $tenant->id]);
            AppointmentScheduler::$ignoreLink = $link->id;

            try {
                if ($taken = self::slotTaken($tenant, $link)) {
                    return ['status' => 'taken', 'message' => 'Ese horario ya se ocupó (el apartado venció antes de revisar el comprobante). Habla con el cliente para darle otro horario y, si no lo quiere, rechaza el comprobante y devuélvele el dinero.'];
                }

                return self::confirmDeposit($tenant, $link, 'transfer', $event);
            } finally {
                AppointmentScheduler::$ignoreLink = null;
            }
        }

        $sale = DB::table('sales')->where('id', $link->sale_id)->first();

        if (!$sale || !in_array($sale->status, ['pending', 'partial'], true) || (float) $sale->balance + 0.001 < (float) $link->amount) {
            return ['status' => 'changed', 'message' => 'La venta cambió y ya no tiene ese saldo por cobrar. Rechaza el comprobante y, si el cliente transfirió, devuélvele el dinero.'];
        }

        return self::confirmSale($tenant, $link, 'transfer', $event);
    }

    private static function refundUnexpected(Tenant $tenant, object $link, string $provider, array $event, string $why): array
    {
        $sale = $link->sale_id ? DB::table('sales')->where('id', $link->sale_id)->first() : null;

        if ($provider === 'culqi' && $sale && (in_array($sale->status, ['paid', 'partially_refunded', 'refunded'], true) || (float) $sale->balance + 0.001 < (float) $link->amount)) {
            return self::refundByHand($tenant, $link, $sale, $provider, $event, $why);
        }

        $amount = round((float) ($event['amount'] ?? $link->amount), 2);
        $reference = (string) ($event['external_id'] ?? $event['reference']);

        try {
            $refund = self::providerFor($tenant->id, $provider)?->refund((object) [
                'id' => $link->id, 'tenant_id' => $tenant->id, 'external_reference' => $reference, 'payment_url' => self::url($link->token), 'currency' => $link->currency,
            ], $amount, Uuid::uuid5(Uuid::NAMESPACE_URL, "unexpected:{$link->id}:{$reference}")->toString()) ?? ['ok' => false];
        } catch (ValidationException $e) {
            $refund = ['ok' => false];
        }

        if (!$refund['ok']) {
            return self::refundByHand($tenant, $link, $sale, $provider, $event, $why, (bool) ($refund['uncertain'] ?? false));
        }

        $message = "{$why}: se devolvió el pago automáticamente.";
        self::log($link, $provider, $event, 'refunded', $message);

        return ['status' => 'refunded', 'message' => $message];
    }

    private static function refundByHand(Tenant $tenant, object $link, ?object $sale, string $provider, array $event, string $why, bool $uncertain = false): array
    {
        $amount = round((float) ($event['amount'] ?? $link->amount), 2);
        $label = self::PROVIDERS[$provider]['label'] ?? ucfirst($provider);
        $money = Currency::format($amount, $link->currency);
        $task = $uncertain
            ? "Revisa en tu cuenta de {$label} si ya se devolvió y, si no, devuélvelo ahí"
            : "Devuélvelo desde tu cuenta de {$label}";
        self::log($link, $provider, $event, 'processed', "{$why}: {$label} cobró {$money}" . ($sale ? " de más en la venta {$sale->code}" : '') . '. ' . ($uncertain ? 'No se sabe si se devolvió: revísalo en tu cuenta.' : "Devolución por hacer desde tu cuenta de {$label}."));

        $customerId = $sale->customer_id ?? $link->customer_id;
        $customer = $customerId ? DB::table('customers')->where('id', $customerId)->first(['first_name', 'last_name']) : null;

        foreach (Notifier::staffWith($tenant->id, 'payments.view', $sale->branch_id ?? $link->branch_id) as $userId) {
            Notifier::send(
                $tenant->id,
                $userId,
                'payment.refund_by_hand',
                'Devolución por hacer',
                implode(' · ', array_filter([$sale ? "{$why} (venta {$sale->code})" : $why, "{$label} cobró {$money}" . ($sale ? ' más' : ''), $customer ? \App\Support\Person::name($customer) : null, $task])),
                $sale ? "/sales?venta={$sale->id}" : '/sales',
                $sale ? 'sale' : 'payment_link',
                $sale->id ?? $link->id,
                "refund-by-hand:{$link->id}:" . mb_substr((string) $event['event_id'], 0, 80),
            );
        }

        return ['status' => 'to_refund', 'message' => "{$why}: tu pago de {$money} no se aplicó. Ya avisamos a la empresa para que te lo devuelva."];
    }

    private static function gatewayPayment(Tenant $tenant, object $sale, object $link, string $method, array $event): string
    {
        $paymentId = (string) Str::uuid();

        DB::table('payments')->insert([
            'id'                 => $paymentId,
            'tenant_id'          => $tenant->id,
            'branch_id'          => $sale->branch_id,
            'sale_id'            => $sale->id,
            'appointment_id'     => $sale->appointment_id,
            'customer_id'        => $sale->customer_id,
            'method'             => $method,
            'status'             => 'confirmed',
            'amount'             => round((float) $link->amount, 2),
            'change_amount'      => 0,
            'external_reference' => mb_substr((string) ($event['external_id'] ?? $event['reference']), 0, 190),
            'provider'           => $link->provider,
            'payment_url'        => self::url($link->token),
            'confirmed_at'       => now(),
            'idempotency_key'    => 'link:' . $link->id,
            'created_by'         => $link->created_by,
            'created_at'         => now(),
        ] + Currency::column($link->currency) + (isset($event['fee']) ? ['fee_amount' => max(0, round((float) $event['fee'], 2))] : []));
        Webhooks::paymentSucceeded($tenant->id, $sale, $paymentId);

        return $paymentId;
    }

    public static function applyPayment(Tenant $tenant, object $sale, float $amount): object
    {
        $paid = round((float) $sale->paid + $amount, 2);
        $balance = round((float) $sale->total - $paid, 2);
        $isPaid = $balance <= 0.001;

        DB::table('sales')->where('id', $sale->id)->update([
            'paid'       => $paid,
            'balance'    => max(0, $balance),
            'status'     => $isPaid ? 'paid' : 'partial',
            'paid_at'    => $isPaid ? now() : null,
            'updated_at' => now(),
        ]);

        $sale = DB::table('sales')->where('id', $sale->id)->first();

        if ($isPaid) {
            Invoicing::issueOnPayment($tenant, $sale, Invoicing::validated($tenant, ['doc_type' => Invoicing::FACTURA === Invoicing::defaultType($tenant) ? Invoicing::types($tenant)[0] : Invoicing::defaultType($tenant)]), null);
            PackageSales::issueForSale($tenant, $sale, null);
            Memberships::issueForSale($tenant, $sale, null);
            Loyalty::issueForSale($tenant, $sale, null);
            Inventory::deductForSale($tenant, $sale, null);
            Inventory::notifyShortForSale($tenant, $sale);
            Loyalty::earnForSale($tenant, $sale, null);
            Commissions::forSale($tenant, $sale);
            Webhooks::salePaid($tenant->id, $sale);
        }

        if ($quote = DB::table('quotes')->where('tenant_id', $tenant->id)->where('sale_id', $sale->id)->first()) {
            Quotes::syncInstallmentsWithSale($tenant->id, $quote);
        }

        return $sale;
    }

    private static function confirmSale(Tenant $tenant, object $link, string $provider, array $event): array
    {
        $sale = DB::table('sales')->where('id', $link->sale_id)->lockForUpdate()->first();

        if (!$sale || !in_array($sale->status, ['pending', 'partial'], true) || (float) $sale->balance + 0.001 < (float) $link->amount) {
            self::cancel($link, 'La venta cambió antes del pago.');

            return self::refundUnexpected($tenant, $link, $provider, $event, 'La venta ya no tenía ese saldo por cobrar');
        }

        $method = $sale->appointment_id && (float) $link->amount + 0.001 < (float) $sale->balance ? 'deposit' : 'link';
        $paymentId = self::gatewayPayment($tenant, $sale, $link, $method, $event);
        $sale = self::applyPayment($tenant, $sale, (float) $link->amount);
        Sales::auditPayment($tenant->id, $sale, $method, round((float) $link->amount, 2), mb_substr((string) $event['reference'], 0, 190), ['actor' => null]);

        DB::table('payment_links')->where('id', $link->id)->update(['status' => 'paid', 'paid_at' => now(), 'payment_id' => $paymentId, 'updated_at' => now()]);
        self::log($link, $provider, $event, 'processed', "Pago confirmado de la venta {$sale->code}.");

        $paidTo = array_values(array_unique(array_filter([$link->created_by, ...Notifier::frontDeskIds($tenant->id, $sale->branch_id, ['cashier'])])));
        $customer = $paidTo && $sale->customer_id ? DB::table('customers')->where('id', $sale->customer_id)->first(['first_name', 'last_name']) : null;

        foreach ($paidTo as $userId) {
            Notifier::send(
                $tenant->id,
                $userId,
                'payment.link_paid',
                'Pago recibido por link',
                implode(' · ', array_filter(["Venta {$sale->code}", Currency::format((float) $link->amount, $link->currency), $customer ? \App\Support\Person::name($customer) : null])),
                '/sales',
                'sale',
                $sale->id,
                "link-paid:{$link->id}",
            );
        }

        return ['status' => 'paid', 'message' => 'Pago confirmado.'];
    }

    private static function confirmDeposit(Tenant $tenant, object $link, string $provider, array $event): array
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['appointments:' . $tenant->id]);

        if ($taken = self::slotTaken($tenant, $link)) {
            self::cancel($link, $taken);

            return self::refundUnexpected($tenant, $link, $provider, $event, 'El horario se ocupó antes del pago');
        }

        $customer = Customer::find($link->customer_id);
        $service = Service::find($link->service_id);

        $appointment = Appointment::create([
            'tenant_id'             => $tenant->id,
            'code'                  => Appointment::nextCode($tenant->id),
            'branch_id'             => $link->branch_id,
            'customer_id'           => $link->customer_id,
            'customer_dependent_id' => $link->customer_dependent_id,
            'service_id'            => $link->service_id,
            'professional_id'       => $link->professional_id,
            'starts_at'             => Carbon::parse($link->starts_at),
            'ends_at'               => Carbon::parse($link->ends_at),
            'status'                => AppointmentFlow::CONFIRMED,
            'source'                => 'online',
        ] + self::bookingPrice($tenant, $link, $service, Branch::find($link->branch_id)) + Currency::column($tenant) + (!empty($link->channel) ? ['channel' => $link->channel] : []) + [
            'notes'                 => $link->notes,
            'confirmed_at'          => now(),
            'created_by'            => null,
        ]);

        AppointmentEvents::record($appointment, null, AppointmentFlow::CONFIRMED, $customer, 'Reserva en línea con adelanto pagado', ['payment_links', 'packages']);
        Waitlist::bookMatching($appointment);

        $sale = Sales::createForAppointment($tenant, $appointment->load('service'), null);
        $paymentId = self::gatewayPayment($tenant, $sale, $link, 'deposit', $event);
        $paidSale = self::applyPayment($tenant, $sale, (float) $link->amount);
        Sales::auditPayment($tenant->id, $paidSale, 'deposit', round((float) $link->amount, 2), mb_substr((string) $event['reference'], 0, 190), ['actor' => null]);

        DB::table('payment_links')->where('id', $link->id)->update([
            'status' => 'paid', 'paid_at' => now(), 'payment_id' => $paymentId, 'sale_id' => $sale->id, 'appointment_id' => $appointment->id, 'updated_at' => now(),
        ]);
        self::log($link, $provider, $event, 'processed', "Adelanto pagado: se reservó la cita {$appointment->code}.");
        self::invalidateClashing($tenant, $appointment, $link->id);

        return ['status' => 'paid', 'message' => 'Pago confirmado.', 'appointment' => $appointment->code];
    }

    private static function bookingPrice(Tenant $tenant, object $link, ?Service $service, ?Branch $branch): array
    {
        if ($link->booking_price !== null) {
            return [
                'price'            => round((float) $link->booking_price, 2),
                'list_price'       => $link->booking_list_price !== null ? round((float) $link->booking_list_price, 2) : null,
                'off_peak_percent' => $link->booking_off_peak_percent !== null ? (int) $link->booking_off_peak_percent : null,
            ];
        }

        return [
            'price'            => $service ? round((float) $service->priceAt($branch?->id), 2) : null,
            'list_price'       => null,
            'off_peak_percent' => null,
        ];
    }

    public static function invalidateClashing(Tenant $tenant, Appointment $appointment, ?string $exceptId = null): void
    {
        DB::table('payment_links')
            ->where('tenant_id', $tenant->id)
            ->where('purpose', 'deposit')
            ->where('status', 'pending')
            ->where('professional_id', $appointment->professional_id)
            ->where('starts_at', '<', Carbon::parse($appointment->ends_at)->toIso8601String())
            ->where('ends_at', '>', Carbon::parse($appointment->starts_at)->toIso8601String())
            ->when($appointment->rest_starts_at && $appointment->rest_ends_at, fn ($q) => $q->where(fn ($q) => $q
                ->where('starts_at', '<', Carbon::parse($appointment->rest_starts_at)->toIso8601String())
                ->orWhere('ends_at', '>', Carbon::parse($appointment->rest_ends_at)->toIso8601String())))
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->update(['status' => 'cancelled', 'cancel_reason' => self::SLOT_TAKEN, 'updated_at' => now()]);
    }

    public static function depositPaid(string $saleId): float
    {
        return round((float) DB::table('payments')->where('sale_id', $saleId)->where('method', 'deposit')->where('status', 'confirmed')->sum('amount'), 2);
    }

    public static function gatewayPaid(string $saleId): float
    {
        $in = (float) DB::table('payments')->where('sale_id', $saleId)->whereIn('method', self::GATEWAY_METHODS)->where('status', 'confirmed')->sum('amount');
        $out = (float) DB::table('payments')->where('sale_id', $saleId)->where('method', 'gateway')->sum('amount');

        return round($in + $out, 2);
    }

    public static function appointmentChanged(Tenant $tenant, Appointment $appointment, ?string $from, string $to): void
    {
        try {
            if (!in_array($to, AppointmentFlow::RELEASED, true)) {
                self::invalidateClashing($tenant, $appointment);

                return;
            }

            $sale = Sales::ofAppointment($tenant->id, $appointment->id);

            if (!$sale) {
                return;
            }

            self::cancelForSale($sale->id, 'La cita se ' . ($to === AppointmentFlow::CANCELLED ? 'canceló' : 'marcó como no asistida') . '.');

            $deposit = self::depositPaid($sale->id);

            if ($deposit <= 0 || $sale->deposit_outcome || !in_array($sale->status, ['partial', 'paid'], true)) {
                return;
            }

            $hours = max(0, (int) AppointmentFlow::rule($tenant, 'booking.deposit_refund_hours'));
            $cancelledOnTime = $to === AppointmentFlow::CANCELLED && now()->lte($appointment->starts_at->copy()->subHours($hours));
            $noShowReturns = !$cancelledOnTime && !(bool) AppointmentFlow::rule($tenant, 'noshow.keep_deposit');
            $onTime = $noShowReturns || $cancelledOnTime;
            $why = $cancelledOnTime ? 'canceló a tiempo' : ($to === AppointmentFlow::NO_SHOW ? 'no asistió' : 'canceló tarde');

            if ($onTime && $sale->customer_id && self::onCancel($tenant) === 'credit') {
                CustomerCredit::fromDeposit($tenant, $sale, $appointment, $deposit, $why);

                return;
            }

            if ($onTime) {
                DB::table('sales')->where('id', $sale->id)->update(['deposit_outcome' => 'refund_due', 'updated_at' => now()]);
                $appointment->loadMissing('customer');
                $who = $appointment->customer ? \App\Support\Person::name($appointment->customer) : 'El cliente';

                foreach (Notifier::adminIds($tenant->id) as $userId) {
                    Notifier::send(
                        $tenant->id,
                        $userId,
                        'payment.deposit_refund_due',
                        'Adelanto por devolver',
                        "{$who} " . ($why === 'no asistió' ? 'no asistió a' : $why) . " la cita {$appointment->code}. Devuélvele " . Currency::format($deposit, $sale->currency ?? null) . " desde la venta {$sale->code}.",
                        '/sales',
                        'sale',
                        $sale->id,
                        "deposit-refund:{$sale->id}",
                    );
                }

                return;
            }

            self::retain($tenant, $sale, $appointment, $deposit, $to);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function staffDeposit(Tenant $tenant, Appointment $appointment, ?object $sale): ?float
    {
        if (!self::available($tenant) || !$appointment->status->isReschedulable() || !$appointment->starts_at->isFuture() || ($sale && (float) $sale->paid > 0)) {
            return null;
        }

        $service = $appointment->service;
        $amount = $service ? self::depositAmount($service, $appointment->branch_id, $appointment->off_peak_percent ? (float) $appointment->price : null) : 0.0;

        return $amount > 0 && $amount + 0.001 < (float) $appointment->price ? $amount : null;
    }

    public static function releaseNotice(Tenant $tenant, Appointment $appointment): ?array
    {
        if ($appointment->status->isClosed()) {
            return null;
        }

        $sale = Sales::ofAppointment($tenant->id, $appointment->id);

        if (!$sale || (float) $sale->paid <= 0 || !in_array($sale->status, ['partial', 'paid', 'partially_refunded'], true)) {
            return null;
        }

        $currency = $sale->currency ?? Currency::of($tenant);
        $deposit = self::depositPaid($sale->id);
        $plain = 'Esta cita ya tiene pagado ' . Currency::format((float) $sale->paid, $currency) . " (venta {$sale->code}). Si la ";
        $after = ', la venta no cambia sola: si corresponde, haz la devolución desde Ventas.';

        if ($deposit <= 0 || $sale->deposit_outcome) {
            return ['cancel' => $plain . 'cancelas' . $after, 'no_show' => $plain . 'marcas como no asistida' . $after];
        }

        $amount = Currency::format($deposit, $currency);
        $hours = max(0, (int) AppointmentFlow::rule($tenant, 'booking.deposit_refund_hours'));
        $onTime = now()->lte($appointment->starts_at->copy()->subHours($hours));
        $back = $sale->customer_id && self::onCancel($tenant) === 'credit'
            ? "el adelanto de {$amount} queda como saldo a favor del cliente."
            : "el adelanto de {$amount} queda por devolver: hazlo desde Ventas (venta {$sale->code}).";
        $kept = "el adelanto de {$amount} se retiene y no se devuelve.";

        return [
            'cancel'  => 'Si la cancelas ahora, ' . ($onTime ? $back : $kept . ($hours > 0 ? " Ya pasó el plazo de {$hours} " . ($hours === 1 ? 'hora' : 'horas') . ' antes de la cita.' : '')),
            'no_show' => 'Si marcas que no asistió, ' . ((bool) AppointmentFlow::rule($tenant, 'noshow.keep_deposit') ? $kept : $back),
        ];
    }

    public static function onCancel(Tenant $tenant): string
    {
        return AppointmentFlow::rule($tenant, 'booking.deposit_on_cancel') === 'refund' ? 'refund' : 'credit';
    }

    private static function retain(Tenant $tenant, object $sale, Appointment $appointment, float $deposit, string $to): void
    {
        $rules = Sales::rules($tenant);
        $tax = Taxes::forLine($tenant->id, 'deposit', $appointment->service_id, (float) $rules['tax_rate']);
        $totals = Sales::totals($rules, $deposit, 0, 0, [['amount' => $deposit] + $tax]);
        $why = $to === AppointmentFlow::NO_SHOW ? 'no asistió' : 'canceló tarde';
        $appointment->loadMissing('service');

        DB::table('coupon_redemptions')->where('sale_id', $sale->id)->get()->each(function ($redemption) {
            DB::table('coupons')->where('id', $redemption->coupon_id)->where('used_count', '>', 0)->decrement('used_count');
            DB::table('coupon_redemptions')->where('id', $redemption->id)->delete();
        });

        DB::table('sale_items')->where('sale_id', $sale->id)->delete();
        DB::table('sale_items')->insert([
            'id'              => (string) Str::uuid(),
            'tenant_id'       => $tenant->id,
            'sale_id'         => $sale->id,
            'item_type'       => 'deposit',
            'reference_id'    => $appointment->service_id,
            'description'     => mb_substr('Adelanto retenido: ' . ($appointment->service?->name ?? 'servicio') . " (cita {$appointment->code}, {$why})", 0, 255),
            'quantity'        => 1,
            'unit_price'      => $deposit,
            'discount'        => 0,
            'total'           => $deposit,
            'professional_id' => $appointment->professional_id,
            'appointment_id'  => $appointment->id,
        ] + Taxes::itemColumns($tax));

        DB::table('sales')->where('id', $sale->id)->update([
            'subtotal'        => $totals['subtotal'],
            'discount'        => 0,
            'tax'             => $totals['tax'],
            'total'           => $deposit,
            'paid'            => $deposit,
            'balance'         => 0,
            'status'          => 'paid',
            'paid_at'         => now(),
            'deposit_outcome' => 'retained',
            'updated_at'      => now(),
        ] + Taxes::saleColumns($totals));

        $sale = DB::table('sales')->where('id', $sale->id)->first();
        Invoicing::issueOnPayment($tenant, $sale, Invoicing::validated($tenant, ['doc_type' => Invoicing::FACTURA === Invoicing::defaultType($tenant) ? Invoicing::types($tenant)[0] : Invoicing::defaultType($tenant)]), null);
        Webhooks::salePaid($tenant->id, $sale);
    }

    public static function refundThroughGateway(Tenant $tenant, object $sale, float $amount): array
    {
        return GatewayRefunds::take($tenant, $sale, $amount);
    }

    public static function afterRefund(object $sale): void
    {
        $fresh = DB::table('sales')->where('id', $sale->id)->first();

        if ($fresh && $fresh->deposit_outcome === 'refund_due' && (float) $fresh->paid <= 0.001) {
            DB::table('sales')->where('id', $sale->id)->update([
                'status' => 'void', 'balance' => 0, 'deposit_outcome' => 'refunded',
                'void_reason' => 'La cita se canceló a tiempo: se devolvió el adelanto.', 'updated_at' => now(),
            ]);
        }
    }

    public static function forCustomer(string $tenantId, string $customerId): array
    {
        self::expireDue($tenantId);

        return DB::table('payment_links')
            ->where('tenant_id', $tenantId)
            ->where('customer_id', $customerId)
            ->whereIn('status', ['pending', 'review'])
            ->orderByDesc('created_at')
            ->limit(20)
            ->get()
            ->map(fn ($link) => self::present($link) + ['token' => $link->token, 'can_drop' => $link->status === 'pending' && ($link->purpose === 'deposit' || ($link->sale_id && DB::table('sales')->where('id', $link->sale_id)->value('notes') === PackageSales::ONLINE_NOTE))])
            ->values()
            ->all();
    }
}
