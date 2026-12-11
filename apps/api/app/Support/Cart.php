<?php

namespace App\Support;

use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Professional;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Cart
{
    public const TYPES = ['appointment', 'service', 'product', 'package', 'membership', 'gift_card', 'custom'];

    public const PRICED_TYPES = ['appointment', 'service', 'product', 'custom'];

    public const NO_PRICE_PERMISSION = 'Tu cuenta no tiene permiso para cambiar precios ni vender algo fuera del catálogo. Pídeselo a quien administra los usuarios.';

    public const SELLABLE = ['retail', 'both'];

    public const MAX_ITEMS = 50;

    public const NO_PRODUCTS = 'Tu plan no incluye productos: se venden con el módulo Inventario.';

    public static function productsEnabled(Tenant $tenant): bool
    {
        return self::productsReady() && $tenant->hasModule('inventory');
    }

    public static function productsReady(): bool
    {
        static $ready = null;

        return $ready ??= Schema::hasTable('products') && Schema::hasColumn('products', 'kind');
    }

    private static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private static function personName(?object $person): string
    {
        return $person ? \App\Support\Person::name($person) : '';
    }

    public static function resolve(Tenant $tenant, User $user, array $input, ?object $sale = null): array
    {
        $branch = Branch::where('tenant_id', $tenant->id)->find($sale->branch_id ?? $input['branch_id'] ?? null);

        if (!$branch) {
            self::fail('branch_id', 'Elige la sede donde se vende.');
        }

        Access::assertBranch($user, $branch->id, true);

        $timezone = AppointmentScheduler::timezone($branch, $tenant);
        $currency = Currency::of($tenant);
        $customer = !empty($input['customer_id']) ? Customer::where('tenant_id', $tenant->id)->find($input['customer_id']) : null;

        if (!empty($input['customer_id']) && !$customer) {
            self::fail('customer_id', 'No encontramos a ese cliente.');
        }

        $items = array_values($input['items'] ?? []);

        if ($items === []) {
            self::fail('items', 'Agrega al menos algo al carrito.');
        }

        if (count($items) > self::MAX_ITEMS) {
            self::fail('items', 'Una venta lleva como máximo ' . self::MAX_ITEMS . ' líneas.');
        }

        $lines = [];
        $seen = [];
        $memberships = [];

        foreach ($items as $index => $item) {
            $type = $item['type'] ?? null;
            $id = $item['id'] ?? null;
            $quantity = max(1, (int) ($item['quantity'] ?? 1));
            $field = "items.{$index}";

            if (!in_array($type, self::TYPES, true) || !$id) {
                self::fail($field, 'Hay una línea del carrito que no se reconoce. Quítala y agrégala de nuevo.');
            }

            if ($type === 'appointment') {
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;

                $appointment = Appointment::where('tenant_id', $tenant->id)->with(['service', 'professional', 'customer'])->find($id);

                if (!$appointment) {
                    self::fail($field, 'Una de las citas del carrito ya no existe. Quítala del carrito.');
                }

                $code = $appointment->code;

                if ($appointment->branch_id !== $branch->id) {
                    self::fail($field, "La cita {$code} es de otra sede: se cobra en su sede.");
                }

                if (in_array($appointment->status, AppointmentFlow::RELEASED, true)) {
                    self::fail($field, "La cita {$code} está " . mb_strtolower(AppointmentFlow::name($tenant, $appointment->status)) . ': no se cobra.');
                }

                if ($appointment->customer_package_id && Packages::ready()) {
                    self::fail($field, "La cita {$code} se paga con un paquete: no se cobra aparte.");
                }

                if ((float) $appointment->price <= 0) {
                    self::fail($field, "La cita {$code} no tiene un monto por cobrar: su servicio se agendó con precio cero.");
                }

                if (Currency::ready() && ($appointment->currency ?? $currency) !== $currency) {
                    $from = Currency::present($appointment->currency)['symbol'];
                    $to = Currency::present($currency)['symbol'];
                    self::fail($field, "El precio de la cita {$code} está en {$from} y tu empresa ahora cobra en {$to}. Pásala a {$to} en Configuración → Moneda → \"Cambiar registros anteriores\".");
                }

                $other = DB::table('sales')
                    ->where('tenant_id', $tenant->id)
                    ->whereIn('id', Sales::holding($appointment->id))
                    ->where('status', '!=', 'void')
                    ->when($sale, fn ($q) => $q->where('id', '!=', $sale->id))
                    ->first(['code', 'status']);

                if ($other) {
                    self::fail($field, $other->status === 'pending'
                        ? "La cita {$code} ya está en la venta {$other->code}, que quedó por cobrar. Ábrela desde \"Por cobrar\"."
                        : "La cita {$code} ya se cobró en la venta {$other->code}.");
                }

                if (!$customer) {
                    $customer = $appointment->customer;
                } elseif ($customer->id !== $appointment->customer_id) {
                    self::fail($field, 'Una venta es de un solo cliente: la cita ' . $code . ' es de ' . self::personName($appointment->customer) . ' y el carrito es de ' . self::personName($customer) . '.');
                }

                $lines[] = [
                    'type'            => 'appointment',
                    'id'              => $appointment->id,
                    'item_type'       => 'service',
                    'reference_id'    => $appointment->service_id,
                    'description'     => $appointment->service?->name ?? 'Servicio',
                    'quantity'        => 1,
                    'unit_price'      => round((float) $appointment->price, 2),
                    'professional_id' => $appointment->professional_id,
                    'professional'    => $appointment->professional?->display_name,
                    'appointment_id'  => $appointment->id,
                    'no_membership'   => !empty($item['no_membership']),
                    'appointment'     => [
                        'code'      => $code,
                        'starts_at' => $appointment->starts_at->copy()->setTimezone($timezone)->format('Y-m-d\TH:i'),
                        'status'    => AppointmentFlow::name($tenant, $appointment->status),
                    ],
                ];

                continue;
            }

            if ($type === 'service') {
                $service = Service::where('tenant_id', $tenant->id)->with('status')->find($id);

                if (!$service || $service->status?->slug === 'inactive') {
                    self::fail($field, 'Uno de los servicios del carrito ya no está activo. Quítalo del carrito.');
                }

                if (!$service->offeredAt($branch->id)) {
                    self::fail($field, "{$service->name} no se da en {$branch->name}. Quítalo del carrito o cambia de sede.");
                }

                $professional = null;

                if (!empty($item['professional_id'])) {
                    $professional = Professional::where('tenant_id', $tenant->id)->find($item['professional_id']);

                    if (!$professional || !Access::worksAt($professional->id, $branch->id)) {
                        self::fail($field, 'Elige a alguien que trabaje en esta sede, o deja el campo vacío.');
                    }
                }

                if ($quantity > 99) {
                    self::fail($field, 'Un servicio se vende como máximo 99 veces en una venta.');
                }

                $lines[] = [
                    'type'            => 'service',
                    'id'              => $service->id,
                    'item_type'       => 'service',
                    'reference_id'    => $service->id,
                    'description'     => $service->name,
                    'quantity'        => $quantity,
                    'unit_price'      => round((float) $service->priceAt($branch->id), 2),
                    'professional_id' => $professional?->id,
                    'professional'    => $professional?->display_name,
                    'appointment_id'  => null,
                    'no_membership'   => !empty($item['no_membership']),
                    'appointment'     => null,
                ];

                continue;
            }

            if ($type === 'package') {
                $lines[] = self::packageLine($tenant, $item, $field, $currency);

                continue;
            }

            if ($type === 'gift_card') {
                $lines[] = Loyalty::giftCardLine($tenant, $item, $field, $currency);

                continue;
            }

            if ($type === 'custom') {
                $lines[] = self::customLine($tenant, $user, $branch, $item, $field, $quantity, $sale);

                continue;
            }

            if ($type === 'membership') {
                if ($memberships) {
                    self::fail($field, 'Una venta lleva una sola membresía.');
                }

                $memberships[] = [count($lines), $item, $field];
                $lines[] = null;

                continue;
            }

            if (!self::productsReady()) {
                self::fail($field, Sales::NOT_READY);
            }

            if (!self::productsEnabled($tenant) && !($sale && DB::table('sale_items')->where('sale_id', $sale->id)->where('item_type', 'product')->where('reference_id', $id)->exists())) {
                self::fail($field, self::NO_PRODUCTS);
            }

            $product = DB::table('products')->where('tenant_id', $tenant->id)->whereNull('deleted_at')->where('id', $id)->first();

            if (!$product || $product->status !== 'active' || !in_array($product->kind, self::SELLABLE, true)) {
                self::fail($field, 'Uno de los productos del carrito ya no se vende. Quítalo del carrito.');
            }

            if ($quantity > 999) {
                self::fail($field, 'Un producto se vende como máximo 999 unidades en una venta.');
            }

            $seller = null;

            if (!empty($item['professional_id'])) {
                $seller = Professional::where('tenant_id', $tenant->id)->find($item['professional_id']);

                if (!$seller || !Access::worksAt($seller->id, $branch->id)) {
                    self::fail($field, 'Elige a alguien que trabaje en esta sede, o deja el campo vacío.');
                }
            }

            $lines[] = [
                'type'            => 'product',
                'id'              => $product->id,
                'item_type'       => 'product',
                'reference_id'    => $product->id,
                'description'     => $product->name,
                'quantity'        => $quantity,
                'unit_price'      => round((float) $product->price, 2),
                'professional_id' => $seller?->id,
                'professional'    => $seller?->display_name,
                'appointment_id'  => null,
                'no_membership'   => !empty($item['no_membership']),
                'appointment'     => null,
            ];
        }

        foreach ($memberships as [$position, $item, $field]) {
            if (!$customer) {
                self::fail('customer_id', 'Elige al cliente: la membresía queda a su nombre.');
            }

            $lines[$position] = Memberships::line($tenant, $customer, $item, $field, $currency);
        }

        $prices = [];

        foreach ($items as $index => $item) {
            if (($item['type'] ?? null) === 'custom' || !isset($item['price']) || $item['price'] === '') {
                continue;
            }

            if (!in_array($item['type'] ?? null, self::PRICED_TYPES, true)) {
                self::fail("items.{$index}", 'El precio a mano es solo para servicios, productos y citas.');
            }

            $prices[($item['type'] ?? '') . ':' . ($item['id'] ?? '')] = [$index, round(max(0, (float) $item['price']), 2)];
        }

        foreach ($lines as &$line) {
            $key = $line['type'] . ':' . $line['id'];

            if (!isset($prices[$key]) || abs($prices[$key][1] - (float) $line['unit_price']) < 0.005) {
                continue;
            }

            [$index, $price] = $prices[$key];

            if (!$user->allows('pos.price') && !self::keptPrice($sale, $line, $price)) {
                self::fail("items.{$index}", self::NO_PRICE_PERMISSION);
            }

            $line['details'] = (($line['details'] ?? null) ?: []) + ['list_price' => $line['unit_price']];
            $line['list_price'] = $line['unit_price'];
            $line['unit_price'] = $price;
        }
        unset($line);

        $percents = [];

        foreach ($items as $index => $item) {
            $pct = round((float) ($item['discount_percent'] ?? 0), 2);

            if ($pct <= 0) {
                continue;
            }

            if (!in_array($item['type'] ?? null, self::LINE_DISCOUNT_TYPES, true)) {
                self::fail("items.{$index}", 'El descuento por línea es solo para servicios, productos y citas.');
            }

            if ($pct > 100) {
                self::fail("items.{$index}", 'El descuento de una línea va de 1 a 100 %.');
            }

            $percents[($item['type'] ?? '') . ':' . ($item['id'] ?? '')] = $pct;
        }

        foreach ($lines as &$line) {
            $line['discount'] = 0.0;
            $line['total'] = round($line['unit_price'] * $line['quantity'], 2);

            if (!empty($line['plan_credit'])) {
                $line['discount'] = min($line['total'], round((float) $line['plan_credit'], 2));
                $line['total'] = round($line['total'] - $line['discount'], 2);
            }

            if (isset($percents[$line['type'] . ':' . $line['id']])) {
                $line['discount_percent'] = $percents[$line['type'] . ':' . $line['id']];
                $line['no_membership'] = true;
            }
        }
        unset($line);

        if (!$customer && collect($lines)->contains('type', 'package')) {
            self::fail('customer_id', 'Elige al cliente: el paquete queda a su nombre.');
        }

        $membership = Memberships::apply($tenant, $customer, $lines, $sale?->id);
        $lineDiscount = 0.0;

        foreach ($lines as &$line) {
            if (!empty($line['discount_percent'])) {
                $base = round($line['unit_price'] * $line['quantity'], 2);
                $line['discount'] = round($base * $line['discount_percent'] / 100, 2);
                $line['total'] = round($base - $line['discount'], 2);
                $line['details'] = ($line['details'] ?? null ?: []) + ['discount_percent' => $line['discount_percent']];
                $lineDiscount += $line['discount'];
            }
        }
        unset($line);

        Inventory::assertStockForItems($tenant, $branch->id, $lines);

        $gross = round(array_sum(array_column($lines, 'total')), 2);

        if ($gross <= 0 && collect($lines)->contains(fn ($l) => !empty($l['plan_credit']))) {
            self::fail('items', 'Lo que queda pagado de la membresía actual cubre todo el precio del plan nuevo: cámbiala cuando esté por vencer o elige un plan de mayor precio.');
        }

        if ($gross <= 0 && !Memberships::covered($lines)) {
            self::fail('items', 'El carrito no tiene nada por cobrar: todo lo que lleva tiene precio cero.');
        }

        $code = trim((string) ($input['coupon_code'] ?? ''));
        $applied = $code !== '' && $gross > 0 ? Coupons::check($tenant->id, $code, $gross, $currency, [
            'customer_id' => $customer instanceof Customer ? $customer->id : null,
            'branch_id'   => $branch->id,
            'sale_id'     => $sale?->id,
            'lines'       => array_values($lines),
            'allow_full'  => true,
        ]) : null;
        $rules = Sales::rules($tenant);

        foreach ($lines as &$line) {
            $line['tax'] = Taxes::forLine($tenant->id, $line['item_type'] ?? null, $line['reference_id'] ?? null, (float) $rules['tax_rate']);
        }
        unset($line);

        $taxLines = array_map(fn (array $line) => ['amount' => (float) $line['total']] + $line['tax'], array_values($lines));
        $manual = self::manualDiscount($tenant, $user, $input, $gross, (float) ($applied['discount'] ?? 0), $currency, round($lineDiscount, 2));
        $tip = self::tip($tenant, $input, $gross, $currency);

        return [
            'branch'   => $branch,
            'customer' => $customer,
            'currency' => $currency,
            'tip_professional' => self::tipProfessional($tenant, $branch, $input, $lines, $tip),
            'lines'    => $lines,
            'gross'    => $gross,
            'applied'  => $applied,
            'membership' => $membership,
            'manual'   => $manual,
            'line_discount' => round($lineDiscount, 2),
            'totals'   => Sales::totals($rules, $gross, ($applied['discount'] ?? 0) + $manual['amount'], $tip, $taxLines) + [
                'manual_discount'    => $manual['amount'],
                'tax_rate'           => $rules['tax_rate'],
                'prices_include_tax' => $rules['prices_include_tax'],
                'currency'           => $currency,
            ],
        ];
    }

    public const LINE_DISCOUNT_TYPES = ['service', 'product', 'appointment', 'custom'];

    private static function keptPrice(?object $sale, array $line, float $price): bool
    {
        if (!$sale) {
            return false;
        }

        return DB::table('sale_items')
            ->where('sale_id', $sale->id)
            ->where('item_type', $line['item_type'])
            ->when($line['item_type'] === 'custom', fn ($q) => $q->where('description', $line['description']), fn ($q) => $q->where('reference_id', $line['reference_id']))
            ->when($line['appointment_id'] ?? null, fn ($q, $id) => $q->where('appointment_id', $id))
            ->where('unit_price', $price)
            ->exists();
    }

    private static function customLine(Tenant $tenant, User $user, Branch $branch, array $item, string $field, int $quantity, ?object $sale): array
    {
        $description = trim(preg_replace('/\s+/', ' ', (string) ($item['description'] ?? '')));
        $price = round((float) ($item['price'] ?? 0), 2);

        if ($description === '') {
            self::fail($field, 'Escribe qué se está cobrando en la línea libre.');
        }

        if ($price <= 0) {
            self::fail($field, "Escribe el precio de «{$description}».");
        }

        if ($quantity > 99) {
            self::fail($field, 'Una línea libre se vende como máximo 99 veces en una venta.');
        }

        $line = [
            'type'            => 'custom',
            'id'              => (string) $item['id'],
            'item_type'       => 'custom',
            'reference_id'    => null,
            'description'     => mb_substr($description, 0, 120),
            'quantity'        => $quantity,
            'unit_price'      => $price,
            'professional_id' => null,
            'professional'    => null,
            'appointment_id'  => null,
            'no_membership'   => true,
            'appointment'     => null,
            'details'         => ['custom' => true],
        ];

        if (!$user->allows('pos.price') && !self::keptPrice($sale, $line, $price)) {
            self::fail($field, self::NO_PRICE_PERMISSION);
        }

        if (!empty($item['professional_id'])) {
            $professional = Professional::where('tenant_id', $tenant->id)->find($item['professional_id']);

            if (!$professional || !Access::worksAt($professional->id, $branch->id)) {
                self::fail($field, 'Elige a alguien que trabaje en esta sede, o deja el campo vacío.');
            }

            $line['professional_id'] = $professional->id;
            $line['professional'] = $professional->display_name;
        }

        return $line;
    }

    public const APPROVAL_MINUTES = 10;

    public static function approval(Tenant $tenant, ?string $token): ?array
    {
        if (!$token || !preg_match('/^[A-Za-z0-9]{40}$/', $token)) {
            return null;
        }

        $approval = \Illuminate\Support\Facades\Cache::get(TenantKeys::for($tenant->id, 'pos-discount-approval', $token));

        return is_array($approval) && ($approval['tenant_id'] ?? null) === $tenant->id ? $approval : null;
    }

    private static function manualDiscount(Tenant $tenant, User $user, array $input, float $gross, float $coupon, string $currency, float $lineDiscount = 0.0): array
    {
        $amount = round(max(0, (float) ($input['manual_discount'] ?? 0)), 2);
        $reason = trim((string) ($input['discount_reason'] ?? '')) ?: null;

        if ($amount <= 0 && $lineDiscount <= 0) {
            return ['amount' => 0.0, 'reason' => null];
        }

        if (!Sales::discountReady()) {
            self::fail('manual_discount', 'Falta actualizar la base de datos para dar descuentos a mano: ejecuta php artisan migrate.');
        }

        $room = round(max(0, $gross - $coupon), 2);

        if ($amount > $room + 0.001) {
            self::fail('manual_discount', 'El descuento no puede pasar de ' . Currency::format($room, $currency) . ', que es lo que queda por cobrar.');
        }

        $limit = Sales::discountRules($tenant)['max_discount'];
        $before = $gross + $lineDiscount;
        $percent = $before > 0 ? ($amount + $lineDiscount) * 100 / $before : 100;
        $approval = self::approval($tenant, $input['discount_approval'] ?? null);

        if ($percent > $limit + 0.001 && !$user->allows('pos.discount') && !$approval) {
            self::fail('manual_discount', $limit <= 0
                ? 'Tu empresa no permite descuentos a mano sin autorización. Pide a alguien con el permiso "Descuento alto" que lo autorice con su clave.'
                : 'El descuento es de ' . rtrim(rtrim(number_format($percent, 1), '0'), '.') . ' % y tu tope es de ' . rtrim(rtrim(number_format($limit, 1), '0'), '.') . ' %. Para dar más, pide a alguien con el permiso "Descuento alto" que lo autorice con su clave.');
        }

        if ($amount <= 0) {
            return ['amount' => 0.0, 'reason' => null, 'approved_by' => $approval['name'] ?? null, 'approved_id' => $approval['user_id'] ?? null];
        }

        return ['amount' => $amount, 'reason' => $reason ? mb_substr($reason, 0, 255) : null, 'approved_by' => $approval['name'] ?? null, 'approved_id' => $approval['user_id'] ?? null];
    }

    private static function tip(Tenant $tenant, array $input, float $gross, string $currency): float
    {
        $tip = round(max(0, (float) ($input['tip'] ?? 0)), 2);

        if ($tip <= 0) {
            return 0.0;
        }

        if (!Sales::discountRules($tenant)['tips_enabled']) {
            self::fail('tip', 'Tu empresa no recibe propinas en el cobro. Se encienden en Configuración → Ventas y caja.');
        }

        if ($tip > max($gross, 0)) {
            self::fail('tip', 'La propina no puede ser mayor que ' . Currency::format($gross, $currency) . ', el valor de la venta.');
        }

        return $tip;
    }

    public static function tipReady(): bool
    {
        static $ready = null;

        return $ready ??= Schema::hasColumn('sales', 'tip_professional_id');
    }

    private static function tipProfessional(Tenant $tenant, Branch $branch, array $input, array $lines, float $tip): ?array
    {
        if ($tip <= 0 || !self::tipReady()) {
            return null;
        }

        $chosen = $input['tip_professional_id'] ?? null;

        if ($chosen) {
            $onLine = collect($lines)->firstWhere('professional_id', $chosen);

            if ($onLine) {
                return ['id' => $chosen, 'name' => $onLine['professional']];
            }

            $professional = Professional::where('tenant_id', $tenant->id)->find($chosen);

            if (!$professional || !Access::worksAt($professional->id, $branch->id)) {
                self::fail('tip_professional_id', 'La propina va para alguien que trabaje en esta sede. Elige a otra persona o deja el campo vacío.');
            }

            return ['id' => $professional->id, 'name' => $professional->display_name];
        }

        $people = collect($lines)->filter(fn ($l) => !empty($l['professional_id']))->unique('professional_id');

        return $people->count() === 1 ? ['id' => $people->first()['professional_id'], 'name' => $people->first()['professional']] : null;
    }

    private static function packageLine(Tenant $tenant, array $item, string $field, string $currency): array
    {
        if (!Packages::enabled($tenant)) {
            self::fail($field, Packages::ready() ? 'Tu plan no incluye paquetes.' : Packages::NOT_READY);
        }

        $plan = DB::table('package_plans')->where('tenant_id', $tenant->id)->whereNull('deleted_at')->where('id', $item['id'])->first();

        if (!$plan || $plan->status !== 'active') {
            self::fail($field, 'Uno de los paquetes del carrito ya no se vende. Quítalo del carrito.');
        }

        if (($plan->currency ?? $currency) !== $currency) {
            self::fail($field, "El precio del paquete {$plan->name} está en otra moneda. Edítalo en Paquetes → Catálogo.");
        }

        if ((int) ($item['quantity'] ?? 1) > 1) {
            self::fail($field, 'Un paquete se vende de a uno. Si el cliente quiere dos, agrégalo otra vez.');
        }

        $c = Packages::conditionsOf($plan);
        $items = Packages::planItems([$plan->id])[$plan->id] ?? collect();
        $details = null;

        if ($c['booking_mode'] === 'scheduled') {
            $raw = $item['details'] ?? [];
            $slots = array_values(array_filter($raw['slots'] ?? [], fn ($s) => !empty($s['date'])));
            $sessions = (int) $items->sum('sessions');

            if (count($slots) > $sessions) {
                self::fail($field, "El paquete {$plan->name} trae " . Packages::sessions($sessions) . ': no se pueden agendar más.');
            }

            $details = [
                'professional_id' => $raw['professional_id'] ?? null,
                'branch_id'       => $raw['branch_id'] ?? null,
                'slots'           => array_map(fn ($s) => [
                    'date'            => (string) $s['date'],
                    'time'            => isset($s['time']) ? (string) $s['time'] : null,
                    'professional_id' => $s['professional_id'] ?? null,
                ], $slots),
            ];
        }

        return [
            'type'            => 'package',
            'id'              => $plan->id,
            'item_type'       => 'package',
            'reference_id'    => $plan->id,
            'description'     => $plan->name,
            'quantity'        => 1,
            'unit_price'      => round((float) $plan->price, 2),
            'professional_id' => null,
            'professional'    => null,
            'appointment_id'  => null,
            'appointment'     => null,
            'details'         => $details,
            'snapshot'        => Packages::snapshot($plan),
            'package'         => [
                'sessions'       => (int) $items->sum('sessions'),
                'booking_mode'   => $c['booking_mode'],
                'schedule_label' => Packages::scheduleLabel($c),
                'scheduled'      => count($details['slots'] ?? []),
            ],
        ];
    }

    private static function storedDetails(array $line): ?string
    {
        $details = ($line['details'] ?? null) ?: [];

        if (!empty($line['snapshot'])) {
            $details['plan'] = $line['snapshot'];
        }

        if (!empty($line['membership'])) {
            $details['membership'] = $line['membership'];
        }

        if (!empty($line['no_membership'])) {
            $details['no_membership'] = true;
        }

        return $details ? json_encode($details) : null;
    }

    private static function shownDetails(?string $raw): ?array
    {
        $details = $raw ? (json_decode($raw, true) ?: []) : [];
        unset($details['list_price'], $details['custom'], $details['plan'], $details['membership'], $details['no_membership'], $details['issued'], $details['extended_from'], $details['replaced'], $details['replaced_status'], $details['extended_status']);

        return $details ?: null;
    }

    public static function preview(array $resolved): array
    {
        $customer = $resolved['customer'];

        return [
            'branch_id' => $resolved['branch']->id,
            'customer'  => $customer ? self::customer($customer) : null,
            'lines'     => array_map(fn (array $line) => [
                'type'         => $line['type'],
                'id'           => $line['id'],
                'description'  => $line['description'],
                'quantity'     => $line['quantity'],
                'unit_price'   => $line['unit_price'],
                'list_price'   => $line['list_price'] ?? null,
                'discount'     => $line['discount'] ?? 0,
                'discount_percent' => $line['discount_percent'] ?? null,
                'total'        => $line['total'],
                'membership'   => isset($line['membership']) ? ['code' => $line['membership']['code'], 'included' => $line['membership']['included'], 'label' => $line['membership']['label']] : null,
                'membership_plan' => $line['membership_plan'] ?? null,
                'no_membership' => !empty($line['no_membership']),
                'professional' => $line['professional_id'] ? ['id' => $line['professional_id'], 'name' => $line['professional']] : null,
                'appointment'  => $line['appointment'],
                'details'      => array_diff_key($line['details'] ?? [], ['list_price' => 1, 'custom' => 1]) ?: null,
                'package'      => $line['package'] ?? null,
            ], $resolved['lines']),
            'totals'    => $resolved['totals'],
            'membership' => $resolved['membership'] ?? null,
            'manual'    => $resolved['manual'] ?? ['amount' => 0.0, 'reason' => null],
            'tip_professional' => $resolved['tip_professional'] ?? null,
            'free'      => (float) $resolved['totals']['total'] <= 0,
            'coupon'    => $resolved['applied'] ? Coupons::summary($resolved['applied']['coupon'], $resolved['applied']['discount'], $resolved['currency']) : null,
        ];
    }

    public static function customer(object $customer): array
    {
        return [
            'id'              => $customer->id,
            'code'            => $customer->code,
            'first_name'      => $customer->first_name,
            'last_name'       => $customer->last_name,
            'phone'           => $customer->phone,
            'document_number' => $customer->document_number,
        ];
    }

    public static function save(Tenant $tenant, User $user, array $input, ?string $saleId = null): object
    {
        return DB::transaction(function () use ($tenant, $user, $input, $saleId) {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['sales-cart:' . $tenant->id]);

            $sale = null;

            if ($saleId) {
                $sale = DB::table('sales')->where('tenant_id', $tenant->id)->where('id', $saleId)->lockForUpdate()->first();
                abort_unless($sale, 404);
                Access::assertBranch($user, $sale->branch_id, true);

                if ($blocked = self::editBlocked($sale)) {
                    self::fail('items', $blocked);
                }
            }

            $resolved = self::resolve($tenant, $user, $input, $sale);
            $totals = $resolved['totals'];
            $appointments = array_values(array_filter(array_column($resolved['lines'], 'appointment_id')));

            $values = [
                'branch_id'          => $resolved['branch']->id,
                'customer_id'        => $resolved['customer']?->id,
                'appointment_id'     => count($appointments) === 1 ? $appointments[0] : null,
                'subtotal'           => $totals['subtotal'],
                'discount'           => $totals['discount'],
                'tax'                => $totals['tax'],
                'total'              => $totals['total'],
                'paid'               => 0,
                'balance'            => $totals['total'],
                'tax_rate'           => $totals['tax_rate'],
                'prices_include_tax' => $totals['prices_include_tax'],
                'tip'                => $totals['tip'],
                'updated_at'         => now(),
            ] + (self::tipReady() ? ['tip_professional_id' => $resolved['tip_professional']['id'] ?? null] : []) + Taxes::saleColumns($totals) + Currency::column($resolved['currency']) + (Sales::discountReady() ? [
                'manual_discount' => $resolved['manual']['amount'],
                'discount_reason' => $resolved['manual']['reason'],
                'discount_by'     => $resolved['manual']['amount'] > 0 ? ($resolved['manual']['approved_id'] ?? $user->id) : null,
            ] : []);

            if ($sale) {
                PaymentLinks::cancelForSale($sale->id, 'La venta cambió: genera un link nuevo.');
                self::releaseCoupon($sale->id);
                DB::table('sale_items')->where('sale_id', $sale->id)->delete();
                DB::table('sales')->where('id', $sale->id)->update($values);
                $id = $sale->id;
            } else {
                $id = (string) Str::uuid();
                DB::table('sales')->insert($values + [
                    'id'         => $id,
                    'tenant_id'  => $tenant->id,
                    'code'       => Codes::next($tenant->id, 'sale'),
                    'status'     => 'pending',
                    'created_by' => $user->id,
                    'created_at' => now(),
                ]);
            }

            $ordered = Schema::hasColumn('sale_items', 'position');
            $detailed = Schema::hasColumn('sale_items', 'details');

            foreach ($resolved['lines'] as $index => $line) {
                if (($line['type'] ?? null) !== 'package' || empty($line['details']['slots'])) {
                    continue;
                }

                $plan = DB::table('package_plans')->where('id', $line['id'])->first();
                $service = Service::where('tenant_id', $tenant->id)->with('status')->find(Packages::planItems([$plan->id])[$plan->id]->first()->service_id ?? null);
                $branch = Branch::where('tenant_id', $tenant->id)->find($line['details']['branch_id'] ?? $resolved['branch']->id) ?? $resolved['branch'];
                $checked = Packages::check($tenant, $branch, $service, $resolved['customer']->id, $line['details']['slots'], $line['details']['professional_id'], Packages::expiresFrom($tenant, now(), (int) $plan->validity_days));
                $bad = collect($checked)->firstWhere('ok', false);

                if ($bad) {
                    self::fail("items.{$index}", "La sesión del {$bad['weekday']} " . Carbon::parse($bad['date'])->format('d/m') . ($bad['time'] ? ' a las ' . Packages::hour($bad['time']) : '') . ' no se puede agendar: ' . mb_strtolower(collect($bad['reasons'])->pluck('message')->implode(' · ')) . '. Cámbiala en "Agendar sesiones".');
                }
            }

            DB::table('sale_items')->insert(array_map(fn (array $line, int $position) => [
                'id'              => (string) Str::uuid(),
                'tenant_id'       => $tenant->id,
                'sale_id'         => $id,
                'item_type'       => $line['item_type'],
                'reference_id'    => $line['reference_id'],
                'description'     => $line['description'],
                'quantity'        => $line['quantity'],
                'unit_price'      => $line['unit_price'],
                'discount'        => $line['discount'] ?? 0,
                'total'           => $line['total'],
                'professional_id' => $line['professional_id'],
                'appointment_id'  => $line['appointment_id'],
            ] + Taxes::itemColumns($line['tax'] ?? Taxes::resolve(null, null, (float) $totals['tax_rate'])) + ($ordered ? ['position' => $position] : []) + ($detailed ? ['details' => self::storedDetails($line)] : []), $resolved['lines'], array_keys($resolved['lines'])));

            if ($resolved['applied']) {
                Coupons::redeem($resolved['applied']['coupon'], $id, $resolved['customer']?->id, $resolved['applied']['discount']);
            }

            Memberships::recordUsages($tenant, $id, $resolved['lines']);

            if ((float) $totals['total'] <= 0) {
                DB::table('sales')->where('id', $id)->update(['status' => 'paid', 'balance' => 0, 'paid_at' => now(), 'updated_at' => now()]);
                $paid = DB::table('sales')->where('id', $id)->first();
                Inventory::deductForSale($tenant, $paid, $user, strict: true, errorField: 'items');
                Commissions::forSale($tenant, $paid);
                Webhooks::salePaid($tenant->id, $paid);
            }

            return DB::table('sales')->where('id', $id)->first();
        });
    }

    public static function editBlocked(object $sale): ?string
    {
        return match (true) {
            $sale->status === 'void' => 'Esta venta está anulada: ya no se cambia.',
            (float) $sale->paid > 0 || $sale->status !== 'pending' => 'Esta venta ya tiene pagos: no se cambia. Si hay un error, devuélvela desde Ventas.',
            default => null,
        };
    }

    private static function releaseCoupon(string $saleId): void
    {
        foreach (DB::table('coupon_redemptions')->where('sale_id', $saleId)->get() as $redemption) {
            DB::table('coupons')->where('id', $redemption->coupon_id)->where('used_count', '>', 0)->decrement('used_count');
            DB::table('coupon_redemptions')->where('id', $redemption->id)->delete();
        }
    }

    public static function load(Tenant $tenant, object $sale): array
    {
        $coupon = DB::table('coupon_redemptions as r')->join('coupons as c', 'c.id', '=', 'r.coupon_id')->where('r.sale_id', $sale->id)->value('c.code');
        $customer = $sale->customer_id ? Customer::where('tenant_id', $tenant->id)->find($sale->customer_id) : null;

        return [
            'sale_id'      => $sale->id,
            'code'         => $sale->code,
            'status'       => $sale->status,
            'branch_id'    => $sale->branch_id,
            'customer'     => $customer ? self::customer($customer) : null,
            'coupon_code'  => $coupon,
            'manual_discount' => round((float) ($sale->manual_discount ?? 0), 2),
            'discount_reason' => $sale->discount_reason ?? null,
            'tip'          => round((float) ($sale->tip ?? 0), 2),
            'tip_professional_id' => $sale->tip_professional_id ?? null,
            'edit_blocked' => self::editBlocked($sale),
            'items'        => DB::table('sale_items')->where('sale_id', $sale->id)->when(Schema::hasColumn('sale_items', 'position'), fn ($q) => $q->orderBy('position'))->get()->map(fn ($i) => [
                'type'            => $i->appointment_id ? 'appointment' : $i->item_type,
                'id'              => $i->appointment_id ?? (in_array($i->item_type, ['gift_card', 'custom'], true) ? $i->id : $i->reference_id),
                'quantity'        => (int) round((float) $i->quantity),
                'professional_id' => $i->appointment_id ? null : $i->professional_id,
                'no_membership'   => (bool) ((json_decode((string) ($i->details ?? ''), true) ?: [])['no_membership'] ?? false),
                'discount_percent' => (float) ((json_decode((string) ($i->details ?? ''), true) ?: [])['discount_percent'] ?? 0) ?: null,
                'price'           => $i->item_type === 'custom' || isset((json_decode((string) ($i->details ?? ''), true) ?: [])['list_price']) ? round((float) $i->unit_price, 2) : null,
                'description'     => $i->item_type === 'custom' ? $i->description : null,
                'details'         => self::shownDetails($i->details ?? null),
            ])->values(),
        ];
    }

    public static function pendingSales(Tenant $tenant, string $branchId): array
    {
        $iso = fn ($value) => $value ? Carbon::parse($value)->toIso8601String() : null;

        $sales = DB::table('sales as s')
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->leftJoin('users as u', 'u.id', '=', 's.created_by')
            ->where('s.tenant_id', $tenant->id)
            ->where('s.branch_id', $branchId)
            ->whereIn('s.status', ['pending', 'partial'])
            ->when(Schema::hasColumn('sales', 'deposit_outcome'), fn ($q) => $q->whereNull('s.deposit_outcome'))
            ->orderByDesc('s.created_at')
            ->limit(200)
            ->get(['s.*', 'c.first_name', 'c.last_name', 'u.first_name as user_first', 'u.last_name as user_last']);

        $items = DB::table('sale_items')->whereIn('sale_id', $sales->pluck('id'))->get(['sale_id', 'description', 'quantity'])->groupBy('sale_id');

        return $sales->map(fn ($s) => [
            'id'         => $s->id,
            'code'       => $s->code,
            'status'     => $s->status,
            'created_at' => $iso($s->created_at),
            'customer'   => $s->customer_id ? ['id' => $s->customer_id, 'name' => \App\Support\Person::name($s)] : null,
            'by'         => trim("{$s->user_first} {$s->user_last}") ?: null,
            'detail'     => ($items[$s->id] ?? collect())->map(fn ($i) => ((float) $i->quantity > 1 ? (int) $i->quantity . ' × ' : '') . $i->description)->implode(', '),
            'total'      => round((float) $s->total, 2),
            'balance'    => round((float) $s->balance, 2),
            'paid'       => round((float) $s->paid, 2),
            'deposit'    => PaymentLinks::ready() ? PaymentLinks::depositPaid($s->id) : 0.0,
            'currency'   => $s->currency ?? Currency::DEFAULT,
        ])->values()->all();
    }

    public static function pendingAppointments(Tenant $tenant, Branch $branch, ?string $ownProfessionalId = null): array
    {
        $timezone = AppointmentScheduler::timezone($branch, $tenant);
        $today = now($timezone)->startOfDay();
        $currency = Currency::of($tenant);

        return Appointment::where('tenant_id', $tenant->id)
            ->where('branch_id', $branch->id)
            ->when($ownProfessionalId, fn ($q, $id) => $q->where('professional_id', $id))
            ->where('price', '>', 0)
            ->whereNotIn('status', AppointmentFlow::RELEASED)
            ->when(Currency::ready(), fn ($q) => $q->where('currency', $currency))
            ->when(Packages::ready(), fn ($q) => $q->whereNull('customer_package_id'))
            ->whereNotIn('id', DB::table('sale_items as i')->join('sales as s', 's.id', '=', 'i.sale_id')->where('s.tenant_id', $tenant->id)->where('s.status', '!=', 'void')->whereNotNull('i.appointment_id')->select('i.appointment_id'))
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('starts_at', '>=', $today->toIso8601String())->where('starts_at', '<', $today->copy()->addDay()->toIso8601String()))
                ->orWhere(fn ($q) => $q->where('status', AppointmentFlow::COMPLETED)->where('starts_at', '>=', $today->copy()->subDays(3)->toIso8601String())->where('starts_at', '<', $today->toIso8601String())))
            ->with(['customer', 'service', 'professional'])
            ->orderBy('starts_at')
            ->limit(200)
            ->get()
            ->map(fn (Appointment $a) => [
                'id'           => $a->id,
                'code'         => $a->code,
                'starts_at'    => $a->starts_at->copy()->setTimezone($timezone)->format('Y-m-d\TH:i'),
                'today'        => $a->starts_at->copy()->setTimezone($timezone)->isSameDay($today),
                'status'       => $a->status,
                'status_name'  => AppointmentFlow::name($tenant, $a->status),
                'customer'     => $a->customer ? ['id' => $a->customer->id, 'name' => self::personName($a->customer)] : null,
                'service'      => $a->service?->name,
                'professional' => $a->professional ? ['id' => $a->professional->id, 'name' => $a->professional->display_name] : null,
                'price'        => round((float) $a->price, 2),
                'currency'     => $a->currency ?? Currency::DEFAULT,
            ])
            ->sort(fn (array $a, array $b) => [$b['today'], $a['starts_at']] <=> [$a['today'], $b['starts_at']])
            ->values()
            ->all();
    }
}
