<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Audit;
use App\Support\Coupons;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CouponController extends Controller
{
    private function tenantId(Request $request): string
    {
        $user = $request->user();
        abort_unless($user->tenant_id, 403);

        return $user->tenant_id;
    }

    private function timezone(Request $request): string
    {
        return $request->user()->tenant->timezone ?? 'America/Lima';
    }

    private function present(object $coupon, string $timezone): array
    {
        $day = fn ($value) => $value ? Carbon::parse($value)->setTimezone($timezone)->toDateString() : null;

        return [
            'id'             => $coupon->id,
            'code'           => $coupon->code,
            'description'    => $coupon->description,
            'discount_type'  => $coupon->discount_type,
            'discount_value' => (float) $coupon->discount_value,
            'min_purchase'   => (float) $coupon->min_purchase,
            'max_uses'       => $coupon->max_uses,
            'used_count'     => (int) $coupon->used_count,
            'starts_on'      => $day($coupon->starts_at),
            'ends_on'        => $day($coupon->ends_at),
            'status'         => $coupon->status,
            'per_customer_limit' => isset($coupon->per_customer_limit) ? (int) $coupon->per_customer_limit : null,
            'new_customers_only' => (bool) ($coupon->new_customers_only ?? false),
            'service_ids'    => Coupons::ids($coupon->service_ids ?? null),
            'branch_ids'     => Coupons::ids($coupon->branch_ids ?? null),
            'state'          => Coupons::state($coupon),
            'created_at'     => Carbon::parse($coupon->created_at)->toIso8601String(),
        ];
    }

    private function auditable(object $coupon, string $timezone): array
    {
        $data = $this->present($coupon, $timezone);

        return [
            'code'         => $data['code'],
            'description'  => $data['description'],
            'discount'     => $data['discount_type'] === Coupons::PERCENT ? rtrim(rtrim(number_format($data['discount_value'], 2, '.', ''), '0'), '.') . ' %' : $data['discount_value'],
            'min_purchase' => $data['min_purchase'],
            'max_uses'     => $data['max_uses'],
            'starts_on'    => $data['starts_on'],
            'ends_on'      => $data['ends_on'],
            'status'       => $data['status'],
            'per_customer_limit' => $data['per_customer_limit'],
            'new_customers_only' => $data['new_customers_only'] ?: null,
            'services'     => $data['service_ids'] ? count($data['service_ids']) : null,
            'branches'     => $data['branch_ids'] ? count($data['branch_ids']) : null,
        ];
    }

    private function audit(Request $request, string $action, object $coupon, array $before, array $after): void
    {
        Audit::log($request, $action, [
            'tenant' => $coupon->tenant_id, 'entity_type' => 'coupon', 'entity_id' => $coupon->id, 'entity_label' => $coupon->code,
            'before' => $before ?: null, 'after' => $after ?: null,
        ]);
    }

    private function validated(Request $request, string $tenantId, ?string $ignoreId = null): array
    {
        $request->merge(['code' => mb_strtoupper(trim((string) $request->input('code')))]);
        $one = Coupons::who($tenantId)['one'];

        $validated = $request->validate([
            'code'           => ['required', 'string', 'max:40', 'regex:/^[A-Z0-9_-]+$/', Rule::unique('coupons', 'code')->where('tenant_id', $tenantId)->ignore($ignoreId)],
            'description'    => 'nullable|string|max:255',
            'discount_type'  => ['required', Rule::in([Coupons::PERCENT, Coupons::AMOUNT])],
            'discount_value' => ['required', 'numeric', 'min:0.01', $request->input('discount_type') === Coupons::PERCENT ? 'max:100' : 'max:99999'],
            'min_purchase'   => 'nullable|numeric|min:0|max:9999999',
            'max_uses'       => 'nullable|integer|min:1|max:1000000',
            'starts_on'      => 'nullable|date_format:Y-m-d',
            'ends_on'        => 'nullable|date_format:Y-m-d|after_or_equal:starts_on',
            'status'         => ['nullable', Rule::in(['active', 'inactive'])],
            'per_customer_limit' => 'nullable|integer|min:1|max:1000',
            'new_customers_only' => 'nullable|boolean',
            'service_ids'    => 'nullable|array|max:200',
            'service_ids.*'  => ['uuid', Rule::exists('services', 'id')->where('tenant_id', $tenantId)],
            'branch_ids'     => 'nullable|array|max:200',
            'branch_ids.*'   => ['uuid', Rule::exists('branches', 'id')->where('tenant_id', $tenantId)],
        ], [
            'per_customer_limit.integer' => 'Escribe los usos por ' . $one . ' como un número entero.',
            'per_customer_limit.min'     => 'Los usos por ' . $one . ' deben ser al menos 1. Déjalo vacío para no limitarlos.',
            'service_ids.*.exists'       => 'Uno de los servicios elegidos ya no existe.',
            'branch_ids.*.exists'        => 'Una de las sedes elegidas ya no existe.',
            'code.required'           => 'Escribe el código del cupón.',
            'code.regex'              => 'El código solo lleva letras, números y guiones, sin espacios.',
            'code.unique'             => 'Ya tienes un cupón con ese código.',
            'discount_value.required' => 'Escribe cuánto descuenta.',
            'discount_value.numeric'  => 'Escribe el descuento como un número.',
            'discount_value.min'      => 'El descuento debe ser mayor que cero.',
            'discount_value.max'      => $request->input('discount_type') === Coupons::PERCENT ? 'Un cupón descuenta como máximo 100 %.' : 'Ese descuento es demasiado alto.',
            'max_uses.integer'        => 'Escribe los usos como un número entero.',
            'max_uses.min'            => 'Los usos deben ser al menos 1. Déjalo vacío para no limitarlos.',
            'ends_on.after_or_equal'  => 'La vigencia no puede terminar antes de empezar.',
        ]);

        $timezone = $this->timezone($request);

        return [
            'code'           => $validated['code'],
            'description'    => trim((string) ($validated['description'] ?? '')) ?: null,
            'discount_type'  => $validated['discount_type'],
            'discount_value' => round((float) $validated['discount_value'], 2),
            'min_purchase'   => round((float) ($validated['min_purchase'] ?? 0), 2),
            'max_uses'       => $validated['max_uses'] ?? null,
            'starts_at'      => !empty($validated['starts_on']) ? Carbon::parse($validated['starts_on'], $timezone)->startOfDay()->utc() : null,
            'ends_at'        => !empty($validated['ends_on']) ? Carbon::parse($validated['ends_on'], $timezone)->endOfDay()->utc() : null,
            'status'         => $validated['status'] ?? 'active',
            'updated_at'     => now(),
            'per_customer_limit' => $validated['per_customer_limit'] ?? null,
            'new_customers_only' => (bool) ($validated['new_customers_only'] ?? false),
            'service_ids'        => !empty($validated['service_ids']) ? json_encode(array_values(array_unique($validated['service_ids']))) : null,
            'branch_ids'         => !empty($validated['branch_ids']) ? json_encode(array_values(array_unique($validated['branch_ids']))) : null,
        ];
    }

    public function index(Request $request)
    {
        $tenantId = $this->tenantId($request);
        $timezone = $this->timezone($request);

        return response()->json([
            'coupons' => DB::table('coupons')->where('tenant_id', $tenantId)->orderByDesc('created_at')->get()->map(fn ($c) => $this->present($c, $timezone))->values(),
            'services' => DB::table('services')->where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name'])->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->values(),
            'branches' => DB::table('branches')->where('tenant_id', $tenantId)->where('status', 'active')->orderBy('name')->get(['id', 'name'])->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->values(),
        ]);
    }

    public function store(Request $request)
    {
        $tenantId = $this->tenantId($request);
        $id = (string) Str::uuid();

        DB::table('coupons')->insert($this->validated($request, $tenantId) + ['id' => $id, 'tenant_id' => $tenantId, 'created_at' => now()]);
        $created = DB::table('coupons')->where('id', $id)->first();
        $this->audit($request, 'coupon.created', $created, [], array_filter($this->auditable($created, $this->timezone($request)), fn ($value) => $value !== null));

        return response()->json($this->present($created, $this->timezone($request)), 201);
    }

    public function update(Request $request, string $coupon)
    {
        $tenantId = $this->tenantId($request);
        $row = DB::table('coupons')->where('tenant_id', $tenantId)->where('id', $coupon)->first();
        abort_unless($row, 404);

        DB::table('coupons')->where('id', $row->id)->update($this->validated($request, $tenantId, $row->id));
        $fresh = DB::table('coupons')->where('id', $row->id)->first();
        $timezone = $this->timezone($request);
        [$before, $after] = Audit::changed($this->auditable($row, $timezone), $this->auditable($fresh, $timezone));

        if ($after) {
            $this->audit($request, 'coupon.updated', $fresh, $before, $after);
        }

        return response()->json($this->present($fresh, $timezone));
    }

    public function destroy(Request $request, string $coupon)
    {
        $tenantId = $this->tenantId($request);
        $row = DB::table('coupons')->where('tenant_id', $tenantId)->where('id', $coupon)->first();
        abort_unless($row, 404);

        if (DB::table('coupon_redemptions')->where('coupon_id', $row->id)->exists()) {
            DB::table('coupons')->where('id', $row->id)->update(['status' => 'inactive', 'updated_at' => now()]);
            $this->audit($request, 'coupon.deactivated', $row, ['status' => $row->status], ['status' => 'inactive']);

            return response()->json(['deactivated' => true]);
        }

        DB::table('coupons')->where('id', $row->id)->delete();
        $this->audit($request, 'coupon.deleted', $row, array_filter($this->auditable($row, $this->timezone($request)), fn ($value) => $value !== null), []);

        return response()->json(['deactivated' => false]);
    }

    private function coupon(Request $request): object
    {
        $tenantId = $this->tenantId($request);
        $row = DB::table('coupons')->where('tenant_id', $tenantId)->where('id', $request->route('coupon'))->first();
        abort_if($row === null, 404);

        return $row;
    }

    private function discountText(object $coupon, \App\Models\Tenant $tenant): string
    {
        return $coupon->discount_type === Coupons::PERCENT
            ? rtrim(rtrim(number_format((float) $coupon->discount_value, 2, '.', ''), '0'), '.') . ' %'
            : \App\Support\Currency::format((float) $coupon->discount_value, \App\Support\Currency::of($tenant));
    }

    private function template(object $coupon, \App\Models\Tenant $tenant): array
    {
        $ends = $coupon->ends_at ? ' Vale hasta el [Vence].' : '';
        $minimum = (float) $coupon->min_purchase > 0 ? ' En compras desde ' . \App\Support\Currency::format((float) $coupon->min_purchase, \App\Support\Currency::of($tenant)) . '.' : '';

        return [
            'subject' => 'Un descuento para ti en [Empresa]',
            'body'    => "Hola [Nombre]:\n\nTienes [Descuento] de descuento en [Empresa]. Muestra o dicta el código [Código] al pagar.{$minimum}{$ends}\n\n¡Te esperamos!",
        ];
    }

    public function uses(Request $request, string $coupon)
    {
        $row = $this->coupon($request);
        $tenant = \App\Models\Tenant::findOrFail($request->user()->tenant_id);
        $timezone = $this->timezone($request);
        $at = fn ($value) => $value ? Carbon::parse($value)->setTimezone($timezone)->format('Y-m-d\TH:i') : null;
        $saleStatus = ['pending' => 'Por cobrar', 'partial' => 'Pago parcial', 'paid' => 'Pagada', 'void' => 'Anulada', 'partially_refunded' => 'Devuelta en parte', 'refunded' => 'Devuelta'];

        $uses = DB::table('coupon_redemptions as r')
            ->join('sales as s', 's.id', '=', 'r.sale_id')
            ->leftJoin('customers as c', 'c.id', '=', 'r.customer_id')
            ->where('r.coupon_id', $row->id)
            ->orderByDesc('r.created_at')
            ->limit(500)
            ->get(['r.sale_id', 'r.discount_amount', 'r.created_at', 's.code as sale_code', 's.status as sale_status', 's.currency', 'c.id as customer_id', 'c.first_name', 'c.last_name'])
            ->map(fn ($use) => [
                'sale_id'      => $use->sale_id,
                'sale_code'    => $use->sale_code,
                'sale_status'  => $saleStatus[$use->sale_status] ?? $use->sale_status,
                'counts'       => $use->sale_status !== 'void',
                'discount'     => round((float) $use->discount_amount, 2),
                'currency'     => trim((string) $use->currency),
                'at'           => $at($use->created_at),
                'customer'     => $use->customer_id ? ['id' => $use->customer_id, 'name' => trim("{$use->first_name} {$use->last_name}")] : null,
            ])->values();

        $sends = DB::table('messages as m')
            ->leftJoin('customers as c', 'c.id', '=', 'm.customer_id')
            ->where('m.tenant_id', $row->tenant_id)
            ->where('m.entity_type', 'coupon')
            ->where('m.entity_id', $row->id)
            ->orderByDesc('m.created_at')
            ->limit(500)
            ->get(['m.id', 'm.channel', 'm.status', 'm.error', 'm.created_at', 'c.id as customer_id', 'c.first_name', 'c.last_name'])
            ->map(fn ($message) => [
                'id'           => $message->id,
                'channel'      => $message->channel,
                'status'       => $message->status,
                'status_label' => \App\Support\Messaging::STATUS_LABELS[$message->status] ?? $message->status,
                'error'        => $message->error,
                'at'           => $at($message->created_at),
                'customer'     => $message->customer_id ? ['id' => $message->customer_id, 'name' => trim("{$message->first_name} {$message->last_name}")] : null,
            ])->values();

        $usedBy = $sends->pluck('customer.id')->filter()->unique();
        $counted = $uses->where('counts', true);

        return response()->json([
            'coupon'         => $this->present($row, $timezone),
            'uses'           => $uses,
            'sends'          => $sends,
            'total_discount' => round((float) $counted->sum('discount'), 2),
            'sent_and_used'  => $counted->pluck('customer.id')->filter()->unique()->intersect($usedBy)->count(),
            'template'       => $this->template($row, $tenant),
        ]);
    }

    public function send(Request $request, string $coupon)
    {
        $row = $this->coupon($request);
        $tenant = \App\Models\Tenant::findOrFail($request->user()->tenant_id);

        $validated = $request->validate([
            'customer_ids'   => 'required|array|min:1|max:200',
            'customer_ids.*' => 'uuid',
            'channel'        => 'required|in:email,whatsapp',
            'subject'        => 'required_if:channel,email|nullable|string|max:200',
            'body'           => 'required|string|max:5000',
        ], [
            'customer_ids.required' => 'Elige a quién enviarle el cupón.',
            'customer_ids.min'      => 'Elige a quién enviarle el cupón.',
            'customer_ids.max'      => 'Se puede enviar a 200 personas a la vez. Para más, usa una campaña.',
            'subject.required_if'   => 'Escribe el asunto del correo.',
            'body.required'         => 'Escribe el mensaje.',
        ]);

        if (in_array(Coupons::state($row), ['inactive', 'expired', 'used_up'], true)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['coupon' => 'Este cupón ya no se puede usar: actívalo o cambia su vigencia antes de enviarlo.']);
        }

        $customers = \App\Models\Customer::visibleTo($request->user())->whereIn('id', array_unique($validated['customer_ids']))->get();
        $extra = [
            '[Código]'    => $row->code,
            '[Descuento]' => $this->discountText($row, $tenant),
            '[Vence]'     => $row->ends_at ? Carbon::parse($row->ends_at)->setTimezone($this->timezone($request))->locale('es')->isoFormat('D [de] MMMM [de] YYYY') : 'sin fecha de vencimiento',
        ];
        $sent = 0;
        $skipped = [];

        foreach ($customers as $customer) {
            $name = \App\Support\Person::name($customer);
            $vars = MessageController::variablesFor($tenant, $customer) + $extra;

            if ($validated['channel'] === 'whatsapp') {
                if ($blocker = \App\Support\WhatsApp::blocker($tenant, $customer, 'manual', true)) {
                    $skipped[] = ['name' => $name, 'reason' => $blocker];
                    continue;
                }
            } else {
                if (!trim((string) $customer->email)) {
                    $skipped[] = ['name' => $name, 'reason' => 'No tiene un correo registrado.'];
                    continue;
                }

                if (!\App\Support\Promotions::allowed($customer->id, 'email')) {
                    $skipped[] = ['name' => $name, 'reason' => 'No aceptó recibir promociones por correo.'];
                    continue;
                }
            }

            $messageId = (string) \Illuminate\Support\Str::uuid();
            $payload = [
                'id'           => $messageId,
                'kind'         => 'manual',
                'customer'     => $customer,
                'subject'      => trim(strtr((string) ($validated['subject'] ?? 'Un descuento para ti'), $vars)),
                'body'         => \App\Support\RichText::append(\App\Support\RichText::normalize(strtr($validated['body'], $vars)), "—\nSi no quieres recibir más promociones de " . \App\Support\Messaging::companyName($tenant) . ', entra aquí: ' . \App\Support\Campaigns::unsubscribeUrl($messageId)),
                'scheduled_at' => null,
                'branch_id'    => $request->user()->branch_id,
                'entity_type'  => 'coupon',
                'entity_id'    => $row->id,
                'dedupe_key'   => null,
                'user'         => $request->user(),
            ];

            $message = $validated['channel'] === 'whatsapp'
                ? \App\Support\WhatsApp::store($tenant, ['body' => \App\Support\RichText::toText($payload['body'])] + $payload)
                : \App\Support\Messaging::store($tenant, $payload);

            if ($message && $message->status === 'not_sent') {
                $skipped[] = ['name' => $name, 'reason' => $message->error ?: 'No se pudo enviar.'];
                continue;
            }

            $sent++;
        }

        $this->audit($request, 'coupon.sent', $row, [], array_filter([
            'channel' => $validated['channel'] === 'whatsapp' ? 'WhatsApp' : 'Correo',
            'sent'    => $sent,
            'skipped' => count($skipped) ?: null,
        ]));

        return response()->json(['sent' => $sent, 'skipped' => $skipped]);
    }
}
