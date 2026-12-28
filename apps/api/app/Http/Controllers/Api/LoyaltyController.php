<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\Audit;
use App\Support\Campaigns;
use App\Support\Coupons;
use App\Support\Currency;
use App\Support\ListPage;
use App\Support\Loyalty;
use App\Support\OnlineGiftCards;
use App\Support\Person;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LoyaltyController extends Controller
{
    private function tenant(Request $request): Tenant
    {
        Loyalty::ensurePermissions();

        return $request->user()->tenant;
    }

    public function index(Request $request)
    {
        $tenant = $this->tenant($request);
        $user = $request->user();
        Loyalty::expireDue($tenant->id);
        Loyalty::expirePointsDue($tenant->id);
        Loyalty::settlePendingReferrals($tenant);

        $rules = Loyalty::rules($tenant);
        $vipIds = array_flip(Campaigns::customers($tenant, ['group' => 'vip'])->pluck('c.id')->all());
        $iso = fn ($value) => $value ? Carbon::parse($value)->toIso8601String() : null;

        $txStats = DB::table('loyalty_transactions')
            ->where('tenant_id', $tenant->id)
            ->selectRaw("
                customer_id,
                COUNT(*) as movements_count,
                COALESCE(SUM(CASE WHEN points > 0 THEN points ELSE 0 END), 0) as earned,
                COALESCE(SUM(CASE WHEN points < 0 AND type = 'redeem' THEN ABS(points) ELSE 0 END), 0) as redeemed,
                MAX(created_at) as last_movement_at
            ")
            ->groupBy('customer_id')
            ->get()
            ->keyBy('customer_id');

        $latestBalances = DB::table('loyalty_transactions as lt')
            ->where('lt.tenant_id', $tenant->id)
            ->whereRaw('lt.created_at = (SELECT MAX(lt2.created_at) FROM loyalty_transactions lt2 WHERE lt2.tenant_id = lt.tenant_id AND lt2.customer_id = lt.customer_id)')
            ->pluck('lt.balance_after', 'lt.customer_id');

        $customers = DB::table('customers')
            ->where('tenant_id', $tenant->id)
            ->whereNull('deleted_at')
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->limit(600)
            ->get(['id', 'first_name', 'last_name', 'document_number', 'email', 'phone'])
            ->map(function ($c) use ($txStats, $latestBalances, $rules, $iso, $vipIds) {
                $stat = $txStats[$c->id] ?? null;
                $points = max(0, (int) ($latestBalances[$c->id] ?? 0));
                $earned = (int) ($stat->earned ?? 0);
                $redeemed = (int) ($stat->redeemed ?? 0);
                $movementsCount = (int) ($stat->movements_count ?? 0);

                return [
                    'id'               => $c->id,
                    'name'             => Person::name($c),
                    'document_number'  => $c->document_number,
                    'email'            => $c->email,
                    'phone'            => $c->phone,
                    'points'           => $points,
                    'earned'           => $earned,
                    'redeemed'         => $redeemed,
                    'movements_count'  => $movementsCount,
                    'redeemable_value' => round($points * $rules['point_value'], 2),
                    'can_redeem'       => $points >= $rules['min_redeem_points'],
                    'tier'             => Loyalty::tierOf($earned, $rules),
                    'vip'              => isset($vipIds[$c->id]),
                    'last_movement_at' => $iso($stat->last_movement_at ?? null),
                ];
            })
            ->sortByDesc(fn ($c) => [$c['points'] > 0 ? 1 : 0, $c['points'], $c['movements_count']])
            ->values();

        $pointMovements = DB::table('loyalty_transactions as lt')
            ->join('customers as c', 'c.id', '=', 'lt.customer_id')
            ->leftJoin('sales as s', 's.id', '=', 'lt.sale_id')
            ->leftJoin('users as u', 'u.id', '=', 'lt.actor_user_id')
            ->where('lt.tenant_id', $tenant->id)
            ->orderByDesc('lt.created_at')
            ->limit(250)
            ->get([
                'lt.id',
                'lt.customer_id',
                'lt.type',
                'lt.points',
                'lt.balance_after',
                'lt.reason',
                'lt.expires_at',
                'lt.created_at',
                'c.first_name as customer_first_name',
                'c.last_name as customer_last_name',
                'c.document_number as customer_document',
                's.code as sale_code',
                'u.first_name as user_first_name',
                'u.last_name as user_last_name',
            ]);

        $lots = Loyalty::lotStates($tenant->id, $pointMovements->where('points', '>', 0)->pluck('customer_id')->all());

        $pointMovements = $pointMovements
            ->map(fn ($m) => [
                'id'                => $m->id,
                'expired_points'    => (int) ($lots[$m->id]['expired'] ?? 0),
                'customer_id'       => $m->customer_id,
                'customer_name'     => trim(($m->customer_first_name ?? '') . ' ' . ($m->customer_last_name ?? '')),
                'customer_document' => $m->customer_document,
                'type'              => $m->type,
                'type_label'        => Loyalty::POINT_TYPES[$m->type] ?? $m->type,
                'points'            => (int) $m->points,
                'balance_after'     => (int) $m->balance_after,
                'reason'            => $m->reason,
                'sale_code'         => $m->sale_code,
                'expires_at'        => $iso($m->expires_at),
                'actor'             => trim(($m->user_first_name ?? '') . ' ' . ($m->user_last_name ?? '')) ?: null,
                'created_at'        => $iso($m->created_at),
            ])
            ->values();

        $giftCards = collect($this->giftCardRows($this->giftCardQuery($tenant)->orderByDesc('gc.created_at')->limit(300)->get()));

        $giftCardMovements = DB::table('gift_card_transactions as gct')
            ->join('gift_cards as gc', 'gc.id', '=', 'gct.gift_card_id')
            ->leftJoin('sales as s', 's.id', '=', 'gct.sale_id')
            ->where('gct.tenant_id', $tenant->id)
            ->where('gc.code', 'not like', \App\Support\CustomerCredit::PREFIX . '%')
            ->orderByDesc('gct.created_at')
            ->limit(250)
            ->get([
                'gct.id',
                'gct.gift_card_id',
                'gct.type',
                'gct.amount',
                'gct.created_at',
                'gct.reason',
                'gc.code as gift_card_code',
                'gc.recipient_name',
                's.code as sale_code',
            ])
            ->map(fn ($m) => [
                'id'             => $m->id,
                'gift_card_id'   => $m->gift_card_id,
                'gift_card_code' => $m->gift_card_code,
                'recipient_name' => $m->recipient_name,
                'type'           => $m->type,
                'type_label'     => Loyalty::GIFT_CARD_TX_TYPES[$m->type] ?? $m->type,
                'amount'         => round((float) $m->amount, 2),
                'reason'         => $m->reason ?? null,
                'sale_code'      => $m->sale_code,
                'created_at'     => $iso($m->created_at),
            ])
            ->values();

        return response()->json([
            'currency'            => Currency::of($tenant),
            'rules'               => $rules,
            'can'                 => [
                'create' => $user->allows('loyalty.create'),
                'edit'   => $user->allows('loyalty.edit'),
                'delete' => $user->allows('loyalty.delete'),
            ],
            'customers'           => $customers,
            'point_movements'     => $pointMovements,
            'gift_cards'          => $giftCards,
            'gift_card_movements' => $giftCardMovements,
            'summary'             => $this->summary($tenant, $rules, $latestBalances),
            'referrals'           => $this->referrals($tenant),
            'tiers'               => collect(Loyalty::tiers($rules))->map(fn ($tier, $key) => ['key' => $key, 'label' => $tier['label'], 'from' => $tier['from']])->values(),
        ]);
    }

    private function giftCardQuery(Tenant $tenant)
    {
        return DB::table('gift_cards as gc')
            ->leftJoin('customers as p', 'p.id', '=', 'gc.purchaser_customer_id')
            ->leftJoin('customers as r', 'r.id', '=', 'gc.recipient_customer_id')
            ->leftJoin('sales as s', 's.id', '=', 'gc.sale_id')
            ->where('gc.tenant_id', $tenant->id)
            ->where('gc.code', 'not like', \App\Support\CustomerCredit::PREFIX . '%')
            ->select([
                'gc.*',
                'p.first_name as purchaser_first_name',
                'p.last_name as purchaser_last_name',
                'r.first_name as recipient_first_name',
                'r.last_name as recipient_last_name',
                's.code as sale_code',
            ]);
    }

    private function giftCardRows(\Illuminate\Support\Collection $rows): array
    {
        $states = OnlineGiftCards::deliveryStates($rows);

        return $rows->map(fn ($gc) => $this->giftCardRow($gc, $states[$gc->id] ?? null))->values()->all();
    }

    private function giftCardRow(object $gc, ?string $delivery): array
    {
        $iso = fn ($value) => $value ? Carbon::parse($value)->toIso8601String() : null;
        $expires = $gc->expires_at ? Carbon::parse($gc->expires_at) : null;
        $daysLeft = $expires ? (int) now()->startOfDay()->diffInDays($expires->copy()->startOfDay(), false) : null;
        $recipientCustomer = trim(($gc->recipient_first_name ?? '') . ' ' . ($gc->recipient_last_name ?? '')) ?: null;
        $purchaserCustomer = trim(($gc->purchaser_first_name ?? '') . ' ' . ($gc->purchaser_last_name ?? '')) ?: null;

        return [
            'id'                    => $gc->id,
            'code'                  => $gc->code,
            'initial_amount'        => round((float) $gc->initial_amount, 2),
            'balance'               => round((float) $gc->balance, 2),
            'used_amount'           => max(0, round((float) $gc->initial_amount - (float) $gc->balance, 2)),
            'status'                => $gc->status,
            'status_label'          => Loyalty::GIFT_CARD_STATUSES[$gc->status] ?? $gc->status,
            'purchaser_customer_id' => $gc->purchaser_customer_id,
            'purchaser_name'        => $purchaserCustomer,
            'recipient_customer_id' => $gc->recipient_customer_id,
            'recipient_name'        => $gc->recipient_name ?: $recipientCustomer,
            'recipient_email'       => $gc->recipient_email,
            'sale_id'               => $gc->sale_id,
            'sale_code'             => $gc->sale_code,
            'online'                => $gc->origin === 'online',
            'delivery_state'        => $delivery,
            'deliver_at'            => $iso($gc->deliver_at),
            'usable_from'           => $gc->usable_from && Carbon::parse($gc->usable_from)->isFuture() ? $iso($gc->usable_from) : null,
            'blocked_at'            => $iso($gc->blocked_at),
            'block_reason'          => $gc->block_reason,
            'expires_at'            => $iso($gc->expires_at),
            'days_left'             => $daysLeft,
            'created_at'            => $iso($gc->created_at),
        ];
    }

    public function giftCards(Request $request)
    {
        $tenant = $this->tenant($request);
        Loyalty::expireDue($tenant->id);

        $validated = $request->validate([
            'view'   => 'nullable|in:all,active,expiring,closed',
            'status' => ['nullable', Rule::in(array_keys(Loyalty::GIFT_CARD_STATUSES))],
            'search' => 'nullable|string|max:100',
        ]);

        $today = now()->startOfDay();
        $range = [$today->toIso8601String(), $today->copy()->addDays(31)->toIso8601String()];
        $conditions = [
            'active'   => ["gc.status = 'active' and gc.balance > 0", []],
            'expiring' => ["gc.status = 'active' and gc.balance > 0 and gc.expires_at >= ? and gc.expires_at < ?", $range],
            'closed'   => ["(gc.status <> 'active' or gc.balance <= 0)", []],
        ];

        $query = $this->giftCardQuery($tenant);
        $counts = (clone $query)->select(DB::raw('count(*) as "all"'));
        foreach ($conditions as $key => [$sql, $bindings]) {
            $counts->selectRaw("count(*) filter (where {$sql}) as {$key}", $bindings);
        }

        if ($condition = $conditions[$validated['view'] ?? ''] ?? null) {
            $query->whereRaw(...$condition);
        }

        $query->when($validated['status'] ?? null, fn ($q, $status) => $q->where('gc.status', $status));
        ListPage::dates($query, $request, 'expires_at', 'gc.expires_at', $tenant->zone());
        ListPage::search($query, $request, [
            'gc.code', 'gc.recipient_name', 'gc.recipient_email',
            "coalesce(r.first_name, '') || ' ' || coalesce(r.last_name, '')",
            "coalesce(p.first_name, '') || ' ' || coalesce(p.last_name, '')",
        ]);
        ListPage::sort($query, $request, ['created_at' => 'gc.created_at', 'balance' => 'gc.balance', 'initial_amount' => 'gc.initial_amount', 'code' => 'gc.code'], 'gc.created_at');
        $query->orderBy('gc.id');

        return response()->json(ListPage::run($query, $request, fn ($rows) => $this->giftCardRows($rows)) + [
            'counts' => array_map('intval', (array) $counts->first()),
        ]);
    }

    private function customerName(?string $customerId): ?string
    {
        $customer = $customerId ? DB::table('customers')->where('id', $customerId)->first(['first_name', 'last_name']) : null;

        return Person::name($customer) ?: null;
    }

    private function auditGiftCard(Request $request, Tenant $tenant, string $action, object $card, array $after, array $before = []): void
    {
        Audit::log($request, $action, [
            'tenant'       => $tenant->id,
            'entity_type'  => 'gift_card',
            'entity_id'    => $card->id,
            'entity_label' => $card->code,
            'before'       => array_filter($before, fn ($value) => $value !== null) ?: null,
            'after'        => array_filter($after, fn ($value) => $value !== null),
        ]);
    }

    public function adjustPoints(Request $request)
    {
        $tenant = $this->tenant($request);
        $user = $request->user();
        $rules = Loyalty::rules($tenant);

        $validated = $request->validate([
            'customer_id' => 'required|uuid',
            'type'        => ['required', Rule::in(['earn', 'redeem', 'adjust', 'referral'])],
            'direction'   => ['nullable', Rule::in(['add', 'subtract'])],
            'points'      => 'required|integer|min:1|max:999999',
            'reason'      => 'required|string|max:255',
        ], [
            'customer_id.required' => 'Elige ' . Coupons::who($tenant->id)['to_the'] . '.',
            'points.required'      => 'Escribe la cantidad de puntos.',
            'points.min'           => 'La cantidad debe ser al menos 1 punto.',
            'reason.required'      => 'Escribe el motivo del movimiento.',
        ]);

        $customerExists = DB::table('customers')
            ->where('tenant_id', $tenant->id)
            ->whereNull('deleted_at')
            ->where('id', $validated['customer_id'])
            ->exists();

        if (!$customerExists) {
            throw ValidationException::withMessages(['customer_id' => 'Ese cliente no pertenece a tu empresa.']);
        }

        $absPoints = abs((int) $validated['points']);
        $subtract = $validated['type'] === 'redeem' || ($validated['type'] === 'adjust' && ($validated['direction'] ?? 'add') === 'subtract');
        $delta = $subtract ? -$absPoints : $absPoints;

        DB::transaction(function () use ($tenant, $validated, $delta, $absPoints, $rules, $user) {
            $current = Loyalty::customerPoints($tenant->id, $validated['customer_id']);

            if ($delta < 0 && $current < $absPoints) {
                throw ValidationException::withMessages([
                    'points' => "El cliente tiene {$current} pts disponibles y no alcanza para descontar {$absPoints} pts.",
                ]);
            }

            if ($validated['type'] === 'redeem' && $current < $rules['min_redeem_points']) {
                throw ValidationException::withMessages([
                    'points' => "El mínimo configurado para canjear es de {$rules['min_redeem_points']} puntos.",
                ]);
            }

            $expiresAt = $delta > 0 && $rules['points_validity_days'] > 0
                ? now()->addDays($rules['points_validity_days'])
                : null;

            Loyalty::recordPoints(
                tenant: $tenant,
                customerId: $validated['customer_id'],
                type: $validated['type'],
                points: $delta,
                actor: $user,
                reason: trim($validated['reason']),
                saleId: null,
                expiresAt: $expiresAt,
            );
        });

        $customer = $this->customerName($validated['customer_id']);
        Audit::log($request, 'loyalty.points_adjusted', [
            'tenant'       => $tenant->id,
            'entity_type'  => 'customer',
            'entity_id'    => $validated['customer_id'],
            'entity_label' => $customer,
            'after'        => array_filter([
                'type'     => Loyalty::POINT_TYPES[$validated['type']] ?? $validated['type'],
                'points'   => $delta,
                'reason'   => trim($validated['reason']),
                'customer' => $customer,
            ], fn ($value) => $value !== null),
        ]);

        return $this->index($request);
    }

    public function storeGiftCard(Request $request)
    {
        $tenant = $this->tenant($request);
        $rules = Loyalty::rules($tenant);

        $validated = $request->validate([
            'code'                  => 'nullable|string|max:40',
            'initial_amount'        => 'required|numeric|min:1|max:999999',
            'purchaser_customer_id' => ['nullable', 'uuid', Rule::exists('customers', 'id')->where('tenant_id', $tenant->id)->whereNull('deleted_at')],
            'recipient_customer_id' => ['nullable', 'uuid', Rule::exists('customers', 'id')->where('tenant_id', $tenant->id)->whereNull('deleted_at')],
            'recipient_name'        => 'nullable|string|max:150',
            'recipient_email'       => 'nullable|email|max:250',
            'validity_days'         => 'nullable|integer|min:0|max:3650',
            'reason'                => 'required|string|min:3|max:255',
        ], [
            'reason.required'         => 'Escribe por qué la emites sin una venta.',
            'reason.min'              => 'Escribe por qué la emites sin una venta.',
            'initial_amount.required' => 'Escribe el monto inicial de la gift card.',
            'initial_amount.min'      => 'El monto inicial debe ser mayor que cero.',
            'recipient_email.email'   => 'Escribe un correo válido para el destinatario.',
        ]);

        $code = isset($validated['code']) && trim($validated['code']) !== ''
            ? mb_strtoupper(trim($validated['code']))
            : Loyalty::nextGiftCardCode($tenant->id);

        $exists = DB::table('gift_cards')
            ->where('tenant_id', $tenant->id)
            ->whereRaw('UPPER(code) = ?', [$code])
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages(['code' => "Ya existe una gift card con el código {$code}."]);
        }

        $recipientName = isset($validated['recipient_name']) ? trim($validated['recipient_name']) : null;
        $recipientEmail = isset($validated['recipient_email']) ? trim($validated['recipient_email']) : null;

        if (!empty($validated['recipient_customer_id'])) {
            $recipient = DB::table('customers')
                ->where('tenant_id', $tenant->id)
                ->where('id', $validated['recipient_customer_id'])
                ->first(['first_name', 'last_name', 'email']);

            if ($recipient) {
                $recipientName = $recipientName ?: Person::name($recipient);
                $recipientEmail = $recipientEmail ?: $recipient->email;
            }
        }

        $validityDays = array_key_exists('validity_days', $validated) && $validated['validity_days'] !== null
            ? (int) $validated['validity_days']
            : $rules['gift_card_validity_days'];

        $expiresAt = $validityDays > 0 ? now()->addDays($validityDays) : null;
        $amount = round((float) $validated['initial_amount'], 2);

        $id = DB::transaction(function () use ($tenant, $code, $amount, $validated, $recipientName, $recipientEmail, $expiresAt) {
            $id = (string) Str::uuid();

            DB::table('gift_cards')->insert([
                'id'                    => $id,
                'tenant_id'             => $tenant->id,
                'code'                  => $code,
                'initial_amount'        => $amount,
                'balance'               => $amount,
                'purchaser_customer_id' => $validated['purchaser_customer_id'] ?? null,
                'recipient_customer_id' => $validated['recipient_customer_id'] ?? null,
                'recipient_name'        => $recipientName ?: null,
                'recipient_email'       => $recipientEmail ?: null,
                'sale_id'               => null,
                'status'                => 'active',
                'expires_at'            => $expiresAt,
                'created_at'            => now(),
                'updated_at'            => now(),
            ]);

            DB::table('gift_card_transactions')->insert([
                'id'           => (string) Str::uuid(),
                'tenant_id'    => $tenant->id,
                'gift_card_id' => $id,
                'type'         => 'issue',
                'amount'       => $amount,
                'sale_id'      => null,
                'created_at'   => now(),
            ] + $this->reasonColumn($validated['reason']));

            return $id;
        });

        $this->auditGiftCard($request, $tenant, 'gift_card.issued', (object) ['id' => $id, 'code' => $code], [
            'code'       => $code,
            'amount'     => $amount,
            'purchaser'  => $this->customerName($validated['purchaser_customer_id'] ?? null),
            'recipient'  => $recipientName ?: null,
            'reason'     => trim($validated['reason']),
            'ends_at'    => $expiresAt?->toIso8601String(),
        ]);

        return $this->index($request);
    }

    public function redeemGiftCard(Request $request, string $giftCard)
    {
        $tenant = $this->tenant($request);

        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01|max:999999',
        ], [
            'amount.required' => 'Escribe el monto a descontar.',
            'amount.min'      => 'El monto debe ser mayor que cero.',
        ]);

        [$card, $amount, $newBalance] = DB::transaction(function () use ($tenant, $giftCard, $validated) {
            $card = DB::table('gift_cards')
                ->where('tenant_id', $tenant->id)
                ->where('id', $giftCard)
                ->lockForUpdate()
                ->first();

            abort_unless($card, 404);

            if ($card->status !== 'active') {
                $statusLabel = mb_strtolower(Loyalty::GIFT_CARD_STATUSES[$card->status] ?? $card->status);
                throw ValidationException::withMessages(['amount' => "Esta gift card no está activa ({$statusLabel})."]);
            }

            OnlineGiftCards::assertUsable($tenant, $card, 'amount');
            $amount = round((float) $validated['amount'], 2);
            $balance = round((float) $card->balance, 2);

            if ($amount > $balance + 0.001) {
                throw ValidationException::withMessages([
                    'amount' => 'El monto supera el saldo disponible de ' . Currency::format($balance, Currency::of($tenant)) . '.',
                ]);
            }

            $newBalance = max(0, round($balance - $amount, 2));

            DB::table('gift_cards')->where('id', $card->id)->update([
                'balance'    => $newBalance,
                'status'     => $newBalance <= 0.001 ? 'redeemed' : 'active',
                'updated_at' => now(),
            ]);

            DB::table('gift_card_transactions')->insert([
                'id'           => (string) Str::uuid(),
                'tenant_id'    => $tenant->id,
                'gift_card_id' => $card->id,
                'type'         => 'redeem',
                'amount'       => $amount,
                'sale_id'      => null,
                'created_at'   => now(),
            ]);

            return [$card, $amount, $newBalance];
        });

        $this->auditGiftCard($request, $tenant, 'gift_card.discounted', $card, ['amount' => $amount, 'balance' => $newBalance], ['balance' => round((float) $card->balance, 2)]);

        return $this->index($request);
    }

    public function extendGiftCard(Request $request, string $giftCard)
    {
        $tenant = $this->tenant($request);

        $validated = $request->validate([
            'days'   => 'required|integer|min:1|max:1095',
            'reason' => 'required|string|min:3|max:255',
        ], [
            'reason.required' => 'Escribe el motivo.',
            'reason.min'      => 'Escribe el motivo.',
            'days.required' => 'Escribe los días a ampliar.',
            'days.min'      => 'Amplía al menos 1 día.',
        ]);

        [$card, $newExpires] = DB::transaction(function () use ($tenant, $giftCard, $validated) {
            $card = DB::table('gift_cards')
                ->where('tenant_id', $tenant->id)
                ->where('id', $giftCard)
                ->lockForUpdate()
                ->first();

            abort_unless($card, 404);

            if ($card->status === 'cancelled') {
                throw ValidationException::withMessages(['days' => 'Una gift card anulada no puede ampliarse.']);
            }

            $base = $card->expires_at && Carbon::parse($card->expires_at)->isFuture()
                ? Carbon::parse($card->expires_at)
                : now();

            $newExpires = $base->copy()->addDays((int) $validated['days']);
            $newStatus = $card->status === 'expired' && (float) $card->balance > 0.001 ? 'active' : $card->status;

            DB::table('gift_cards')->where('id', $card->id)->update([
                'expires_at' => $newExpires,
                'status'     => $newStatus,
                'updated_at' => now(),
            ]);

            DB::table('gift_card_transactions')->insert([
                'id'           => (string) Str::uuid(),
                'tenant_id'    => $tenant->id,
                'gift_card_id' => $card->id,
                'type'         => 'extend',
                'amount'       => round((float) $card->balance, 2),
                'sale_id'      => null,
                'created_at'   => now(),
            ] + $this->reasonColumn($validated['reason']));

            return [$card, $newExpires];
        });

        $this->auditGiftCard($request, $tenant, 'gift_card.extended', $card, [
            'days' => (int) $validated['days'], 'ends_at' => $newExpires->toIso8601String(), 'reason' => trim($validated['reason']),
        ], ['ends_at' => $card->expires_at ? Carbon::parse($card->expires_at)->toIso8601String() : null]);

        return $this->index($request);
    }

    public function cancelGiftCard(Request $request, string $giftCard)
    {
        $tenant = $this->tenant($request);

        $validated = $request->validate([
            'reason' => 'required|string|min:3|max:255',
        ], [
            'reason.required' => 'Escribe el motivo de la anulación.',
            'reason.min'      => 'Escribe el motivo de la anulación.',
        ]);

        [$card, $remaining] = DB::transaction(function () use ($tenant, $giftCard, $validated) {
            $card = DB::table('gift_cards')
                ->where('tenant_id', $tenant->id)
                ->where('id', $giftCard)
                ->lockForUpdate()
                ->first();

            abort_unless($card, 404);

            if ($card->status === 'cancelled') {
                throw ValidationException::withMessages(['gift_card' => 'Esta gift card ya está anulada.']);
            }

            $remaining = round((float) $card->balance, 2);

            DB::table('gift_cards')->where('id', $card->id)->update([
                'balance'    => 0,
                'status'     => 'cancelled',
                'updated_at' => now(),
            ]);

            DB::table('gift_card_transactions')->insert([
                'id'           => (string) Str::uuid(),
                'tenant_id'    => $tenant->id,
                'gift_card_id' => $card->id,
                'type'         => 'cancel',
                'amount'       => $remaining,
                'sale_id'      => null,
                'created_at'   => now(),
            ] + $this->reasonColumn($validated['reason']));

            return [$card, $remaining];
        });

        $this->auditGiftCard($request, $tenant, 'gift_card.cancelled', $card, [
            'status' => Loyalty::GIFT_CARD_STATUSES['cancelled'], 'balance' => 0, 'reason' => trim($validated['reason']),
        ], ['status' => Loyalty::GIFT_CARD_STATUSES[$card->status] ?? $card->status, 'balance' => $remaining]);

        return $this->index($request);
    }

    private function reasonColumn(string $reason): array
    {
        return ['reason' => mb_substr(trim($reason), 0, 255)];
    }

    private function summary(Tenant $tenant, array $rules, $latestBalances): array
    {
        $since = now()->subDays(30);
        $circulation = (int) collect($latestBalances)->sum(fn ($balance) => max(0, (int) $balance));

        $moves = DB::table('loyalty_transactions')
            ->where('tenant_id', $tenant->id)
            ->where('created_at', '>=', $since)
            ->selectRaw("coalesce(sum(points) FILTER (WHERE points > 0 AND type IN ('earn', 'referral', 'adjust')), 0) AS issued")
            ->selectRaw("coalesce(sum(-points) FILTER (WHERE type = 'redeem'), 0) AS redeemed")
            ->first();

        $cards = DB::table('gift_cards')
            ->where('tenant_id', $tenant->id)
            ->selectRaw("coalesce(sum(balance) FILTER (WHERE status = 'active'), 0) AS pending")
            ->selectRaw("coalesce(sum(initial_amount) FILTER (WHERE status <> 'cancelled'), 0) AS sold")
            ->selectRaw("count(*) FILTER (WHERE status = 'expired') AS expired")
            ->first();

        return [
            'points_in_circulation' => $circulation,
            'points_debt'           => round($circulation * $rules['point_value'], 2),
            'issued_30d'            => (int) $moves->issued,
            'redeemed_30d'          => (int) $moves->redeemed,
            'gift_cards_pending'    => round((float) $cards->pending, 2),
            'gift_cards_sold'       => round((float) $cards->sold, 2),
            'gift_cards_expired'    => (int) $cards->expired,
        ];
    }

    private function referrals(Tenant $tenant): array
    {
        return DB::table('customer_referrals as r')
            ->join('customers as a', 'a.id', '=', 'r.referrer_customer_id')
            ->join('customers as b', 'b.id', '=', 'r.referred_customer_id')
            ->where('r.tenant_id', $tenant->id)
            ->orderByDesc('r.created_at')
            ->limit(200)
            ->get(['r.id', 'r.referrer_customer_id', 'r.referred_customer_id', 'r.bonus_points', 'r.status', 'r.created_at', 'r.rewarded_at', 'a.first_name as a_first', 'a.last_name as a_last', 'b.first_name as b_first', 'b.last_name as b_last'])
            ->map(fn ($r) => [
                'id'            => $r->id,
                'referrer_id'   => $r->referrer_customer_id,
                'referrer_name' => trim("{$r->a_first} {$r->a_last}"),
                'referred_id'   => $r->referred_customer_id,
                'referred_name' => trim("{$r->b_first} {$r->b_last}"),
                'bonus_points'  => (int) $r->bonus_points,
                'status'        => $r->status,
                'status_label'  => Loyalty::REFERRAL_STATUSES[$r->status] ?? $r->status,
                'created_at'    => Carbon::parse($r->created_at)->toIso8601String(),
                'rewarded_at'   => $r->rewarded_at ? Carbon::parse($r->rewarded_at)->toIso8601String() : null,
            ])
            ->all();
    }

    public function storeReferral(Request $request)
    {
        $tenant = $this->tenant($request);
        $who = Coupons::who($tenant->id);
        $female = str_starts_with($who['to_the'], 'a la');

        $validated = $request->validate([
            'referrer_id'  => 'required|uuid',
            'referred_id'  => 'required|uuid|different:referrer_id',
            'bonus_points' => 'required|integer|min:0|max:100000',
        ], [
            'referrer_id.required'  => 'Elige ' . $who['to_the'] . ' que recomendó.',
            'referred_id.required'  => 'Elige ' . $who['to_the'] . ' que llegó ' . ($female ? 'recomendada.' : 'recomendado.'),
            'referred_id.different' => 'Elige dos ' . explode(' ', $who['new'])[0] .($female ? ' distintas.' : ' distintos.'),
            'bonus_points.required' => 'Escribe los puntos de bono.',
        ]);

        $found = DB::table('customers')
            ->where('tenant_id', $tenant->id)
            ->whereNull('deleted_at')
            ->whereIn('id', [$validated['referrer_id'], $validated['referred_id']])
            ->count();

        if ($found !== 2) {
            throw ValidationException::withMessages(['referrer_id' => 'Esos clientes no son de tu empresa.']);
        }

        $credited = DB::transaction(function () use ($tenant, $validated, $request) {
            $exists = DB::table('customer_referrals')
                ->where('tenant_id', $tenant->id)
                ->where('referred_customer_id', $validated['referred_id'])
                ->lockForUpdate()
                ->exists();

            if ($exists) {
                throw ValidationException::withMessages(['referred_id' => 'Ese cliente ya tiene registrado quién lo recomendó.']);
            }

            DB::table('customer_referrals')->insert([
                'id'                   => (string) Str::uuid(),
                'tenant_id'            => $tenant->id,
                'referrer_customer_id' => $validated['referrer_id'],
                'referred_customer_id' => $validated['referred_id'],
                'bonus_points'         => (int) $validated['bonus_points'],
                'status'               => 'pending',
                'created_by'           => $request->user()->id,
                'created_at'           => now(),
                'updated_at'           => now(),
            ]);

            return Loyalty::settleReferrals($tenant, $validated['referred_id'], $request->user());
        });

        Audit::log($request, 'loyalty.referral_registered', [
            'tenant'       => $tenant->id,
            'entity_type'  => 'customer',
            'entity_id'    => $validated['referrer_id'],
            'entity_label' => $this->customerName($validated['referrer_id']),
            'after'        => [
                'referred'     => $this->customerName($validated['referred_id']),
                'bonus_points' => (int) $validated['bonus_points'],
                'credited'     => $credited > 0 ? 'Sí' : 'Al completar su primera atención',
            ],
        ]);

        return $this->index($request)->header('X-Referral-Credited', $credited > 0 ? '1' : '0');
    }

    public function onlineGiftCards(Request $request)
    {
        return response()->json(OnlineGiftCards::present($this->tenant($request)));
    }

    public function saveOnlineGiftCards(Request $request)
    {
        $tenant = $this->tenant($request);
        $values = $request->validate([
            'enabled'     => 'required|boolean',
            'amounts'     => 'present|array|max:3',
            'amounts.*'   => 'numeric|min:1|max:99999999',
            'free'        => 'required|boolean',
            'min'         => 'required|numeric|min:1',
            'max'         => 'required|numeric|gte:min',
            'daily'       => 'required|numeric|min:1',
            'refund_days' => 'required|integer|min:0|max:365',
            'branch_id'   => ['nullable', 'uuid', Rule::exists('branches', 'id')->where('tenant_id', $tenant->id)->where('status', 'active')],
        ], [
            'amounts.max'   => 'Puedes poner hasta tres montos.',
            'amounts.*.min' => 'Cada monto debe ser mayor que cero.',
            'max.gte'       => 'El monto más alto no puede ser menor que el más bajo.',
        ]);

        $before = OnlineGiftCards::config($tenant);

        if ($values['enabled'] && !$before['enabled'] && ($why = OnlineGiftCards::blocker($tenant))) {
            throw ValidationException::withMessages(['enabled' => $why]);
        }

        $after = OnlineGiftCards::saveConfig($tenant, $values);
        $names = fn (array $c) => ['enabled' => $c['enabled'], 'gift_amounts' => implode(', ', $c['amounts']), 'gift_free' => $c['free'], 'gift_min' => $c['min'], 'gift_max' => $c['max'], 'gift_daily' => $c['daily'], 'gift_refund_days' => $c['refund_days']];
        [$old, $new] = Audit::changed($names($before), $names($after));
        Audit::log($request, 'gift_card.online_settings', ['tenant' => $tenant->id, 'before' => $old ?: null, 'after' => $new ?: null]);

        return $this->onlineGiftCards($request);
    }

    public function resendGiftCard(Request $request, string $giftCard)
    {
        $tenant = $this->tenant($request);
        $email = $request->validate(['recipient_email' => 'nullable|email|max:250'], ['recipient_email.email' => 'Escribe un correo válido.'])['recipient_email'] ?? null;
        $card = OnlineGiftCards::resend($tenant, $giftCard, $email);
        $this->auditGiftCard($request, $tenant, 'gift_card.resent', $card, ['recipient' => $card->recipient_name]);

        return $this->index($request);
    }

    public function blockGiftCard(Request $request, string $giftCard)
    {
        $tenant = $this->tenant($request);
        $values = $request->validate(['blocked' => 'required|boolean', 'reason' => 'required|string|min:3|max:255'], ['reason.required' => 'Escribe el motivo.', 'reason.min' => 'Escribe el motivo.']);
        [, $card] = OnlineGiftCards::block($tenant, $giftCard, (bool) $values['blocked'], $values['reason']);
        $this->auditGiftCard($request, $tenant, $values['blocked'] ? 'gift_card.blocked' : 'gift_card.unblocked', $card, ['reason' => trim($values['reason'])]);

        return $this->index($request);
    }
}
