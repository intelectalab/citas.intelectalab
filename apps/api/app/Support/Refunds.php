<?php

namespace App\Support;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Refunds
{
    public const REQUEST_LABELS = ['pending' => 'Esperando aprobación', 'approved' => 'Aprobada', 'rejected' => 'Rechazada'];

    public static function needsApproval(Tenant $tenant, float $amount): bool
    {
        $over = Sales::rules($tenant)['refund_approval_over'];

        if ($over <= 0 || round($amount, 2) <= $over + 0.001) {
            return false;
        }

        return true;
    }

    public static function hasPendingRequest(string $saleId): bool
    {
        return DB::table('refund_requests')->where('sale_id', $saleId)->where('status', 'pending')->exists();
    }

    public static function request(Tenant $tenant, string $saleId, array $data, User $user): string
    {
        $sale = DB::table('sales')->where('tenant_id', $tenant->id)->where('id', $saleId)->lockForUpdate()->first();
        abort_unless($sale, 404);

        $state = self::availability($tenant, $sale);

        if ($state['blocked']) {
            throw ValidationException::withMessages(['amount' => $state['blocked']]);
        }

        $amount = round((float) $data['amount'], 2);

        if ($amount <= 0 || $amount > $state['available']) {
            throw ValidationException::withMessages(['amount' => 'El monto debe ser mayor que cero y no pasar de ' . Currency::format($state['available'], $sale->currency ?? null) . ', que es lo que queda por devolver.']);
        }

        if ($data['method'] === 'gateway' && PaymentLinks::gatewayPaid($sale->id) <= 0) {
            throw ValidationException::withMessages(['method' => 'Esta venta no se pagó por la pasarela.']);
        }

        $restock = self::restock($tenant, $sale, $data['restock'] ?? null);
        $id = (string) Str::uuid();
        DB::table('refund_requests')->insert([
            'id' => $id, 'tenant_id' => $tenant->id, 'sale_id' => $sale->id, 'branch_id' => $sale->branch_id,
            'amount' => $amount, 'currency' => $sale->currency ?? Currency::of($tenant), 'method' => $data['method'],
            'cash_session_id' => $data['cash_session_id'] ?? null, 'reason' => mb_substr($data['reason'], 0, 255),
            'status' => 'pending', 'requested_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
        ] + ($restock ? ['restock' => json_encode($restock)] : []));

        return $id;
    }

    public static function requestsOf(string $saleId, User $viewer): array
    {
        $rows = DB::table('refund_requests')->where('sale_id', $saleId)->orderByDesc('created_at')->get();
        $names = DB::table('users')->whereIn('id', $rows->pluck('requested_by')->merge($rows->pluck('reviewed_by'))->filter()->unique()->values())
            ->get(['id', 'first_name', 'last_name'])->mapWithKeys(fn ($u) => [$u->id => Person::name($u)]);
        $iso = fn ($value) => $value ? Carbon::parse($value)->toIso8601String() : null;

        return $rows->map(fn ($r) => [
            'id'           => $r->id,
            'amount'       => round((float) $r->amount, 2),
            'currency'     => $r->currency,
            'method_label' => (Sales::METHODS + Sales::OTHER_METHODS + ['gateway' => 'Por la pasarela'])[$r->method] ?? $r->method,
            'reason'       => $r->reason,
            'status'       => $r->status,
            'status_label' => self::REQUEST_LABELS[$r->status] ?? $r->status,
            'requested_by' => $names[$r->requested_by] ?? null,
            'requested_at' => $iso($r->created_at),
            'reviewed_by'  => $r->reviewed_by ? ($names[$r->reviewed_by] ?? null) : null,
            'reviewed_at'  => $iso($r->reviewed_at),
            'review_notes' => $r->review_notes,
            'mine'         => $r->requested_by === $viewer->id,
            'can_review'   => $r->status === 'pending' && $r->requested_by !== $viewer->id && $viewer->allows('sales.approve'),
        ])->values()->all();
    }

    public static function notifyRequested(Tenant $tenant, string $requestId, User $actor): void
    {
        try {
            $row = DB::table('refund_requests')->where('id', $requestId)->first();
            $sale = DB::table('sales')->where('id', $row->sale_id)->first(['id', 'code']);
            $body = Person::name($actor) . ' pide devolver ' . Currency::format((float) $row->amount, $row->currency) . " de la venta {$sale->code}: {$row->reason}";

            foreach (Notifier::staffWith($tenant->id, 'sales.approve', $row->branch_id) as $userId) {
                if ($userId !== $actor->id) {
                    Notifier::send($tenant->id, $userId, 'refund.requested', 'Devolución por aprobar', $body, "/sales?venta={$sale->id}", 'sale', $sale->id);
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function notifyReviewed(Tenant $tenant, object $row, bool $approved, User $actor, ?string $notes): void
    {
        try {
            if ($row->requested_by === $actor->id) {
                return;
            }

            $code = DB::table('sales')->where('id', $row->sale_id)->value('code');
            $amount = Currency::format((float) $row->amount, $row->currency);
            $title = $approved ? 'Devolución aprobada' : 'Devolución rechazada';
            $body = ($approved ? "Se devolvió {$amount} de la venta {$code}." : "No se aprobó devolver {$amount} de la venta {$code}: {$notes}") . ' La revisó ' . Person::name($actor) . '.';
            Notifier::send($tenant->id, $row->requested_by, $approved ? 'refund.approved' : 'refund.rejected', $title, $body, "/sales?venta={$row->sale_id}", 'sale', $row->sale_id);
        } catch (\Throwable $e) {
            report($e);
        }
    }
    public static function total(string $saleId): float
    {
        return round((float) DB::table('sale_refunds')->where('sale_id', $saleId)->sum('amount'), 2);
    }

    public static function voidBlocked(object $sale): ?string
    {
        return match (true) {
            $sale->status === 'void' => 'Esta venta ya está anulada.',
            (float) $sale->paid > 0 || !in_array($sale->status, ['pending', 'partial'], true)
                => 'Esta venta tiene dinero cobrado: no se anula, se devuelve.',
            default => null,
        };
    }

    public static function void(object $sale, string $reason): void
    {
        if ($blocked = self::voidBlocked($sale)) {
            throw ValidationException::withMessages(['reason' => $blocked]);
        }

        DB::table('sales')->where('id', $sale->id)->update([
            'status' => 'void', 'void_reason' => mb_substr($reason, 0, 255), 'balance' => 0, 'updated_at' => now(),
        ]);
        PaymentLinks::cancelForSale($sale->id, 'La venta se anuló.');
        PackageSales::returnForVoidedSale($sale, request()->user() instanceof User ? request()->user() : null);

        self::releaseCoupons($sale->id);
    }

    public static function releaseCoupons(string $saleId): void
    {
        foreach (DB::table('coupon_redemptions')->where('sale_id', $saleId)->get() as $redemption) {
            DB::table('coupons')->where('id', $redemption->coupon_id)->where('used_count', '>', 0)->decrement('used_count');
            DB::table('coupon_redemptions')->where('id', $redemption->id)->delete();
        }
    }

    public static function restock(Tenant $tenant, object $sale, ?array $wanted): array
    {
        $wanted = collect($wanted ?? [])->filter(fn ($r) => is_array($r) && !empty($r['product_id']) && (float) ($r['quantity'] ?? 0) > 0)
            ->groupBy('product_id')->map(fn ($rows) => round((float) $rows->sum('quantity'), 4));

        if ($wanted->isEmpty()) {
            return [];
        }

        $left = collect(Inventory::returnable($tenant->id, $sale->id))->groupBy('product_id')->map(fn ($rows) => ['name' => $rows->first()['name'], 'left' => round((float) $rows->sum('left'), 4)]);

        foreach ($wanted as $productId => $qty) {
            $row = $left->get($productId);

            if (!$row) {
                throw ValidationException::withMessages(['restock' => 'Ese producto no salió del stock con esta venta.']);
            }

            if ($qty > $row['left'] + 0.0001) {
                throw ValidationException::withMessages(['restock' => "De {$row['name']} solo pueden volver " . Inventory::formatQty($row['left']) . ' al stock.']);
            }
        }

        return $wanted->map(fn ($qty, $productId) => ['product_id' => (string) $productId, 'quantity' => $qty])->values()->all();
    }

    public static function loyaltyMethod(string $saleId): string
    {
        if (CustomerCredit::usedOn($saleId)) {
            return 'credit';
        }

        return DB::table('gift_card_transactions')->where('sale_id', $saleId)->where('type', 'redeem')->exists() ? 'gift_card' : 'points';
    }

    public static function paidMethods(string $saleId): array
    {
        return DB::table('payments')->where('sale_id', $saleId)->where('status', 'confirmed')->where('amount', '>', 0)
            ->whereNotIn('method', Sales::LOYALTY_METHODS)
            ->groupBy('method')->selectRaw('method, sum(amount) AS total')->orderByDesc('total')
            ->pluck('method')->all();
    }

    public static function methodsFor(Tenant $tenant, object $sale): array
    {
        $paid = self::paidMethods($sale->id);
        $gateway = PaymentLinks::gatewayPaid($sale->id) > 0;
        $strict = (bool) AppointmentFlow::rule($tenant, 'pos.refund_same_method') && $paid !== [];
        $options = collect(Sales::METHODS)
            ->filter(fn ($label, $key) => !$strict || $key !== 'cash' || in_array('cash', $paid, true))
            ->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()
            ->when($gateway, fn ($list) => $list->prepend(['value' => 'gateway', 'label' => 'Por la pasarela']));
        $first = $paid[0] ?? null;
        $suggested = in_array($first, PaymentLinks::GATEWAY_METHODS, true) && $gateway ? 'gateway' : $first;

        return [
            'options'   => $options->all(),
            'suggested' => $options->contains('value', $suggested) ? $suggested : ($options->first()['value'] ?? 'cash'),
        ];
    }

    public static function availability(Tenant $tenant, object $sale): array
    {
        $available = in_array($sale->status, ['partial', 'paid', 'partially_refunded'], true) ? round((float) $sale->paid, 2) : 0.0;

        $days = Sales::rules($tenant)['refund_days'];

        $blocked = match (true) {
            $sale->status === 'void'     => 'Una venta anulada no tiene nada que devolver.',
            $sale->status === 'refunded' => 'Esta venta ya se devolvió por completo.',
            $available <= 0              => 'Esta venta no tiene dinero cobrado: si no va a cobrarse, anúlala.',
            $days > 0 && Carbon::parse($sale->created_at)->lt(now()->subDays($days))
                => "Pasó el plazo de {$days} días para devolver esta venta.",
            default => null,
        };

        return ['available' => max(0, $available), 'blocked' => $blocked];
    }

    public static function refund(Tenant $tenant, string $saleId, array $data, User $user): object
    {
        $sale = DB::table('sales')->where('tenant_id', $tenant->id)->where('id', $saleId)->lockForUpdate()->first();
        abort_unless($sale, 404);
        GatewayRefunds::assertNone($sale->id);

        $state = self::availability($tenant, $sale);

        if ($state['blocked'] && !(GatewayRefunds::settling() && $state['available'] > 0)) {
            throw ValidationException::withMessages(['amount' => $state['blocked']]);
        }

        $amount = GatewayRefunds::scaled(round((float) $data['amount'], 2));

        if ($amount <= 0 || $amount > $state['available']) {
            throw ValidationException::withMessages(['amount' => 'El monto debe ser mayor que cero y no pasar de ' . Currency::format($state['available'], $sale->currency ?? null) . ', que es lo que queda por devolver.']);
        }

        if (empty($data['from_package'])) {
            $held = PackageSales::heldInSale($sale->id);
            $free = round(max(0, $state['available'] - $held['amount']), 2);

            if ($held['amount'] > 0 && $amount > $free + 0.001) {
                throw ValidationException::withMessages(['amount' => 'De esta venta, ' . Currency::format(min($held['amount'], $state['available']), $sale->currency ?? null) . " son {$held['label']}, que sigue vigente: eso se devuelve al anularlo, donde se calcula lo que corresponde. Aquí puedes devolver hasta " . Currency::format($free, $sale->currency ?? null) . '.']);
            }
        }

        if (!collect(self::methodsFor($tenant, $sale)['options'])->contains('value', $data['method'])) {
            throw ValidationException::withMessages(['method' => $data['method'] === 'cash' ? 'Esta venta no se pagó en efectivo: devuélvela por el mismo medio con que se pagó.' : 'Elige otro medio para devolver.']);
        }

        DB::table('gift_cards')->where('sale_id', $sale->id)->lockForUpdate()->get(['id']);
        $usedCards = Loyalty::usedFromSale($sale->id);

        if ($usedCards > 0 && $amount > round(max(0, $state['available'] - $usedCards), 2) + 0.001) {
            $free = round(max(0, $state['available'] - $usedCards), 2);
            throw ValidationException::withMessages(['amount' => 'De esta venta, ' . Currency::format(min($usedCards, $state['available']), $sale->currency ?? null) . ' son gift cards que ya se usaron: eso no se devuelve. Aquí puedes devolver hasta ' . Currency::format($free, $sale->currency ?? null) . '.']);
        }

        $last = $amount >= $state['available'] - 0.001;
        $restock = $last ? null : self::restock($tenant, $sale, $data['restock'] ?? null);
        $loyalty = Loyalty::giveBack($tenant, $sale, $last ? 1.0 : $amount / $state['available'], $user);
        $money = round(max(0, $amount - $loyalty), 2);
        $session = null;
        $parts = [];

        if ($money > 0 && $data['method'] === 'gateway') {
            $parts = PaymentLinks::refundThroughGateway($tenant, $sale, $money);
            $money = round(array_sum(array_column($parts, 'amount')), 2);
            $amount = round(min($state['available'], $loyalty + $money), 2);
        } elseif ($money > 0) {
            $parts = [['id' => null, 'amount' => $money, 'external_id' => null]];
        }

        if ($money > 0 && $data['method'] === 'cash') {
            $open = Cash::openSessions($tenant->id, $sale->branch_id);
            $wanted = $data['cash_session_id'] ?? null;
            $session = $wanted ? $open->firstWhere('id', $wanted) : ($open->firstWhere('opened_by', $user->id) ?? $open->first());

            if (!$session && Sales::rules($tenant)['require_open_cash']) {
                abort(response()->json(['message' => 'La caja de la sede está cerrada: ábrela para devolver en efectivo, o devuelve por otro medio.', 'code' => 'CASH_CLOSED'], 409));
            }

            if ($session) {
                $inCash = Cash::present(DB::table('cash_sessions')->where('id', $session->id)->first())['expected_amount'];

                if ($money > $inCash) {
                    throw ValidationException::withMessages(['amount' => 'En la caja solo hay ' . Currency::format($inCash, $sale->currency ?? Currency::of($tenant)) . ' en efectivo.']);
                }
            }
        }

        $paymentId = null;

        foreach ($parts as $part) {
            $partPaymentId = (string) Str::uuid();
            $paymentId ??= $partPaymentId;
            DB::table('payments')->insert([
                'id' => $partPaymentId, 'tenant_id' => $tenant->id, 'branch_id' => $sale->branch_id, 'sale_id' => $sale->id,
                'appointment_id' => $sale->appointment_id, 'customer_id' => $sale->customer_id,
                'method' => $data['method'], 'status' => 'refunded', 'amount' => -$part['amount'],
                'external_reference' => mb_substr((string) $part['external_id'], 0, 190) ?: 'Devolución', 'confirmed_at' => now(), 'cash_session_id' => $session?->id,
                'created_by' => $user->id, 'created_at' => now(),
            ] + Currency::column($sale->currency ?? Currency::of($tenant)));

            if ($part['id']) {
                GatewayRefunds::registered($part['id'], $partPaymentId);
            }
        }

        if ($session && $paymentId) {
            DB::table('cash_movements')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'cash_session_id' => $session->id,
                'type' => 'refund', 'amount' => $money, 'reference_type' => 'payment', 'reference_id' => $paymentId,
                'description' => $sale->code, 'created_by' => $user->id, 'created_at' => now(),
            ]);
        }

        $paid = max(0, round((float) $sale->paid - $amount, 2));

        if ($sale->status === 'partial') {
            DB::table('sales')->where('id', $sale->id)->update([
                'paid' => $paid, 'balance' => round((float) $sale->total - $paid, 2), 'status' => $paid <= 0.001 ? 'pending' : 'partial', 'updated_at' => now(),
            ]);
            $note = null;
        } else {
            DB::table('sales')->where('id', $sale->id)->update([
                'paid' => $paid, 'status' => $paid <= 0.001 ? 'refunded' : 'partially_refunded', 'updated_at' => now(),
            ]);
            $billed = (float) $sale->total > 0 ? round($amount * ((float) $sale->total - (float) ($sale->tip ?? 0)) / (float) $sale->total, 2) : $amount;
            $note = Invoicing::creditNote($tenant, $sale, $last ? INF : $billed, $data['reason'], $user);
        }

        $id = (string) Str::uuid();
        DB::table('sale_refunds')->insert([
            'id' => $id, 'tenant_id' => $tenant->id, 'sale_id' => $sale->id, 'amount' => $amount, 'method' => $money > 0 ? $data['method'] : self::loyaltyMethod($sale->id),
            'reason' => mb_substr($data['reason'], 0, 255), 'payment_id' => $paymentId, 'invoice_id' => $note?->id,
            'created_by' => $user->id, 'created_at' => now(),
        ]);

        Commissions::forRefund($tenant, DB::table('sale_refunds')->where('id', $id)->first());
        PaymentLinks::afterRefund($sale);
        $fresh = DB::table('sales')->where('id', $sale->id)->first();
        PackageSales::afterSaleRefunded($tenant, $fresh, $user);
        Memberships::afterSaleRefunded($tenant, $fresh, $user);
        Loyalty::cancelUncoveredGiftCards($tenant, $fresh, $user);

        if ($fresh && $fresh->status === 'partially_refunded') {
            $refunded = self::total($sale->id);
            Loyalty::reverseEarned($tenant, $fresh, $refunded / max(0.01, $refunded + (float) $fresh->paid), $user);

            if ($restock) {
                Inventory::returnForSale($tenant, $fresh, $user, $data['reason'] ?? null, $restock);
            }
        }

        if ($fresh && $fresh->status === 'refunded') {
            self::releaseCoupons($fresh->id);
            Inventory::returnForSale($tenant, $fresh, $user, $data['reason'] ?? null);
            Loyalty::afterSaleRefunded($tenant, $fresh, $user);
        }

        $fresh->refund_id = $id;
        $fresh->refund_amount = $amount;

        return $fresh;
    }
}
