<?php

namespace App\Support;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class GatewayRefunds
{
    public const CLAIM_MINUTES = 3;

    private const REHEARSE = 'rehearse';

    private const SETTLE = 'settle';

    private static ?string $mode = null;

    private static array $parts = [];

    private static float $planned = 0.0;

    public static function rehearsing(): bool
    {
        return self::$mode === self::REHEARSE;
    }

    public static function settling(): bool
    {
        return self::$mode === self::SETTLE;
    }

    public static function open(string $saleId): Collection
    {
        $operation = DB::table('gateway_refunds')->where('sale_id', $saleId)
            ->where(fn ($q) => $q->whereIn('status', ['queued', 'sending', 'uncertain'])->orWhere(fn ($s) => $s->where('status', 'succeeded')->whereNull('registered_at')))
            ->orderBy('created_at')->value('operation_id');

        return $operation ? self::rows($operation) : collect();
    }

    private static function rows(string $operation): Collection
    {
        return DB::table('gateway_refunds')->where('operation_id', $operation)->orderBy('position')->get();
    }

    public static function assertNone(string $saleId): void
    {
        if (!self::$mode && self::open($saleId)->isNotEmpty()) {
            throw ValidationException::withMessages(['amount' => 'Esta venta tiene una devolución por la pasarela sin terminar. Termínala antes de hacer otra.']);
        }
    }

    public static function present(object $sale, User $viewer): ?array
    {
        $rows = self::open($sale->id);

        if ($rows->isEmpty()) {
            return null;
        }

        $currency = $sale->currency ?? null;
        $done = $rows->where('status', 'succeeded');
        $unknown = $rows->whereIn('status', ['uncertain', 'sending']);
        $state = self::claimed($rows) ? 'processing' : ($unknown->isNotEmpty() ? 'uncertain' : ($done->isNotEmpty() ? 'to_register' : 'waiting'));
        $request = $rows->first()->refund_request_id ? DB::table('refund_requests')->where('id', $rows->first()->refund_request_id)->first(['requested_by']) : null;
        $money = fn (Collection $list) => Currency::format((float) $list->sum('amount'), $currency);

        return [
            'state'      => $state,
            'amount'     => round((float) $rows->sum('amount'), 2),
            'done'       => round((float) $done->sum('amount'), 2),
            'gateways'   => $rows->pluck('provider')->unique()->map(fn ($key) => self::label($key))->values()->all(),
            'can_finish' => $rows->first()->refund_request_id
                ? $viewer->allows('sales.approve') && $request?->requested_by !== $viewer->id
                : $viewer->allows('sales.refund'),
            'can_confirm' => $viewer->isTenantAdmin(),
            'message'    => match ($state) {
                'processing'  => 'La pasarela está procesando una devolución de ' . $money($rows) . '. Espera un momento y vuelve a abrir la venta.',
                'uncertain'   => ($done->isNotEmpty() ? $money($done) . ' ya se devolvieron. ' : '') . 'No sabemos si ' . $unknown->pluck('provider')->unique()->map(fn ($key) => self::label($key))->implode(' y ') . ' devolvió ' . $money($unknown) . ': se cortó la conexión. Todavía no se anotó en la venta.',
                'to_register' => 'La pasarela ya devolvió ' . $money($done) . ', pero falta anotarlo en la venta. Al terminar no se vuelve a pedir el dinero.',
                default       => 'Quedó preparada una devolución de ' . $money($rows) . ' que no llegó a pedirse a la pasarela.',
            },
        ];
    }

    private static function label(string $provider): string
    {
        return PaymentLinks::PROVIDERS[$provider]['label'] ?? ucfirst($provider);
    }

    public static function balances(string $saleId): Collection
    {
        $payments = DB::table('payments')->where('sale_id', $saleId)->whereIn('method', PaymentLinks::GATEWAY_METHODS)->where('status', 'confirmed')->where('amount', '>', 0)
            ->orderByDesc('created_at')->orderByDesc('id')->get();
        $traced = DB::table('gateway_refunds')->where('sale_id', $saleId)->where('status', 'succeeded')->get(['payment_id', 'amount', 'registered_at']);
        $untraced = round(-(float) DB::table('payments')->where('sale_id', $saleId)->where('method', 'gateway')->sum('amount') - (float) $traced->whereNotNull('registered_at')->sum('amount'), 2);

        return $payments->each(function ($payment) use ($traced, &$untraced) {
            $left = round((float) $payment->amount - (float) $traced->where('payment_id', $payment->id)->sum('amount'), 2);
            $old = min(max(0, $untraced), max(0, $left));
            $untraced = round($untraced - $old, 2);
            $payment->provider ??= 'simulated';
            $payment->left = round(max(0, $left - $old), 2);
        });
    }

    public static function allocate(Tenant $tenant, object $sale, float $amount): array
    {
        $available = PaymentLinks::gatewayPaid($sale->id);
        $currency = $sale->currency ?? null;

        if ($available + 0.001 < $amount) {
            throw ValidationException::withMessages(['amount' => 'Por la pasarela solo se puede devolver ' . Currency::format($available, $currency) . ', que es lo que se pagó por ella.']);
        }

        $rest = round($amount, 2);
        $parts = [];
        $byHand = [];
        $offline = [];

        foreach (self::balances($sale->id) as $payment) {
            if ($payment->left <= 0.001) {
                continue;
            }

            if ($payment->provider === 'transfer') {
                $byHand[] = $payment;
                continue;
            }

            if (!PaymentLinks::providerFor($tenant->id, $payment->provider)) {
                $offline[] = $payment;
                continue;
            }

            if ($rest > 0.001) {
                $take = round(min($rest, $payment->left), 2);
                $parts[] = ['payment_id' => $payment->id, 'provider' => $payment->provider, 'amount' => $take];
                $rest = round($rest - $take, 2);
            }
        }

        if ($rest <= 0.001) {
            return $parts;
        }

        $limit = $parts ? 'Por la pasarela solo se pueden devolver ' . Currency::format(round($amount - $rest, 2), $currency) . ' de esta venta. El resto: ' : null;

        if ($byHand) {
            throw ValidationException::withMessages(['amount' => $limit
                ? $limit . 'entró por transferencia, Yape o Plin con comprobante. Devuélvelo tú al cliente y regístralo aparte, en efectivo o transferencia.'
                : 'Ese pago entró por transferencia, Yape o Plin con comprobante: devuélvelo tú al cliente y regístralo como devolución en efectivo o transferencia.']);
        }

        $label = $offline ? self::label($offline[0]->provider) : 'una pasarela';

        throw ValidationException::withMessages(['amount' => $limit
            ? $limit . "entró por {$label}, que ya no está conectada. Devuélvelo desde la cuenta de esa pasarela y regístralo aparte, en efectivo o transferencia."
            : "Ese pago entró por {$label}, que ya no está conectada: devuélvelo desde la cuenta de esa pasarela y regístralo como devolución en efectivo o transferencia."]);
    }

    public static function take(Tenant $tenant, object $sale, float $amount): array
    {
        if (self::$mode === self::REHEARSE) {
            self::$parts = self::allocate($tenant, $sale, $amount);

            return array_map(fn (array $part) => ['id' => null, 'amount' => $part['amount'], 'external_id' => 'pendiente'], self::$parts);
        }

        if (self::$mode !== self::SETTLE) {
            throw new \LogicException('Una devolución por la pasarela empieza en GatewayRefunds::run.');
        }

        $done = round(array_sum(array_column(self::$parts, 'amount')), 2);

        if ($done + 0.001 >= self::$planned && abs($done - $amount) > 0.02) {
            throw new \RuntimeException("La pasarela devolvió {$done} y la venta {$sale->code} calcula {$amount}.");
        }

        return self::$parts;
    }

    public static function scaled(float $amount): float
    {
        if (self::$mode !== self::SETTLE || self::$planned <= 0) {
            return $amount;
        }

        $done = array_sum(array_column(self::$parts, 'amount'));

        return $done + 0.001 >= self::$planned ? $amount : round($amount * $done / self::$planned, 2);
    }

    public static function registered(string $partId, string $paymentId): void
    {
        DB::table('gateway_refunds')->where('id', $partId)->update(['registered_at' => now(), 'refund_payment_id' => $paymentId, 'claimed_at' => null, 'updated_at' => now()]);
    }

    public static function run(Tenant $tenant, object $sale, array $data, User $user, callable $apply, ?string $requestId = null, ?bool $gone = null): array
    {
        if ($data['method'] !== 'gateway') {
            return ['sale' => DB::transaction(fn () => $apply($data)), 'notice' => null];
        }

        $rows = self::open($sale->id);

        if ($rows->isEmpty()) {
            $parts = self::rehearse($data, $apply);

            if (!$parts) {
                return ['sale' => DB::transaction(fn () => $apply($data)), 'notice' => null];
            }

            $operation = self::prepare($tenant, $sale, $data, $parts, $user, $requestId);
        } else {
            $operation = $rows->first()->operation_id;
            $data = self::resume($sale, $rows, $data, $requestId);
        }

        if ($gone !== null) {
            self::confirmByHand($operation, $gone, $user);
        }

        self::send($tenant, $operation);

        return self::settle($tenant, $sale, $operation, $data, $apply, $gone === false);
    }

    public static function pendingData(string $saleId): array
    {
        $rows = self::open($saleId);
        abort_if($rows->isEmpty(), 409, 'Esta venta no tiene devoluciones por terminar.');

        return [json_decode($rows->first()->payload, true), $rows->first()->refund_request_id];
    }

    private static function rehearse(array $data, callable $apply): array
    {
        $done = new \RuntimeException('Ensayo terminado.');
        $attributes = request()->attributes->all();
        self::$mode = self::REHEARSE;
        self::$parts = [];

        try {
            DB::transaction(function () use ($apply, $data, $done) {
                $apply($data);

                throw $done;
            });
        } catch (\RuntimeException $e) {
            if ($e !== $done) {
                throw $e;
            }
        } finally {
            self::$mode = null;
            request()->attributes->replace($attributes);
        }

        return self::$parts;
    }

    private static function prepare(Tenant $tenant, object $sale, array $data, array $parts, User $user, ?string $requestId): string
    {
        return DB::transaction(function () use ($tenant, $sale, $data, $parts, $user, $requestId) {
            $fresh = DB::table('sales')->where('id', $sale->id)->lockForUpdate()->first();

            if (self::open($sale->id)->isNotEmpty() || (float) $fresh->paid !== (float) $sale->paid || $fresh->status !== $sale->status) {
                abort(409, 'La venta cambió mientras se preparaba la devolución. Vuelve a abrirla y revisa el monto.');
            }

            DB::table('gift_cards')->where('sale_id', $sale->id)->lockForUpdate()->get(['id']);
            abort_if(Loyalty::usedFromSale($sale->id) > 0 && round((float) $data['amount'], 2) > round((float) $fresh->paid - Loyalty::usedFromSale($sale->id), 2) + 0.001, 409, 'La gift card de esta venta se acaba de usar. Vuelve a abrir la venta y revisa el monto.');

            $parts = self::allocate($tenant, $fresh, round(array_sum(array_column($parts, 'amount')), 2));
            $operation = (string) Str::uuid();

            foreach ($parts as $position => $part) {
                DB::table('gateway_refunds')->insert($part + [
                    'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'sale_id' => $sale->id, 'operation_id' => $operation, 'position' => $position,
                    'refund_request_id' => $requestId, 'currency' => $fresh->currency ?? Currency::of($tenant), 'status' => 'queued', 'payload' => json_encode($data),
                    'created_by' => $user->id, 'claimed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            return $operation;
        });
    }

    private static function claimed(Collection $rows): bool
    {
        $last = $rows->max('claimed_at');

        return $last && Carbon::parse($last)->gt(now()->subMinutes(self::CLAIM_MINUTES));
    }

    private static function resume(object $sale, Collection $rows, array $data, ?string $requestId): array
    {
        $saved = json_decode($rows->first()->payload, true);

        if (abs((float) $saved['amount'] - (float) $data['amount']) > 0.001 || $rows->first()->refund_request_id !== $requestId) {
            throw ValidationException::withMessages(['amount' => 'Esta venta tiene una devolución de ' . Currency::format((float) $saved['amount'], $sale->currency ?? null) . ' por la pasarela sin terminar. Termínala antes de hacer otra.']);
        }

        DB::transaction(function () use ($sale, $rows) {
            DB::table('sales')->where('id', $sale->id)->lockForUpdate()->first(['id']);
            abort_if(self::claimed(self::rows($rows->first()->operation_id)), 409, 'La devolución se está procesando. Espera un momento y vuelve a abrir la venta.');
            DB::table('gateway_refunds')->where('operation_id', $rows->first()->operation_id)->update(['claimed_at' => now()]);
        });

        return $saved;
    }

    private static function confirmByHand(string $operation, bool $gone, User $user): void
    {
        DB::table('gateway_refunds')->where('operation_id', $operation)->whereIn('status', ['uncertain', 'sending'])->update([
            'status' => $gone ? 'succeeded' : 'rejected', 'checked_by' => $user->id, 'updated_at' => now(),
            'message' => $gone ? 'Confirmado a mano: el dinero sí se devolvió.' : 'Confirmado a mano: el dinero no se devolvió.',
        ]);
    }

    private static function mark(object $row, array $values): void
    {
        DB::table('gateway_refunds')->where('id', $row->id)->update($values + ['updated_at' => now()]);
    }

    private static function send(Tenant $tenant, string $operation): void
    {
        $stopped = self::rows($operation)->contains(fn ($row) => in_array($row->status, ['rejected', 'skipped'], true));

        foreach (self::rows($operation) as $row) {
            if (in_array($row->status, ['succeeded', 'rejected', 'skipped'], true)) {
                continue;
            }

            if ($stopped && $row->status === 'queued') {
                self::mark($row, ['status' => 'skipped']);
                continue;
            }

            $status = self::sendPart($tenant, $row);

            if ($status === 'uncertain') {
                return;
            }

            $stopped = $stopped || $status !== 'succeeded';
        }
    }

    private static function sendPart(Tenant $tenant, object $row): string
    {
        $payment = DB::table('payments')->where('id', $row->payment_id)->first();
        $asked = in_array($row->status, ['uncertain', 'sending'], true);

        try {
            $gateway = PaymentLinks::providerFor($tenant->id, $row->provider);

            if (!$gateway) {
                $answer = ['ok' => false, 'message' => self::label($row->provider) . ' ya no está conectada.'];
            } else {
                if ($asked) {
                    $before = round((float) $payment->amount - (float) self::balances($row->sale_id)->firstWhere('id', $payment->id)->left, 2);
                    $refunded = $gateway->refunded($payment);

                    if ($refunded !== null && abs($refunded - $before - (float) $row->amount) < 0.005) {
                        self::mark($row, ['status' => 'succeeded', 'message' => 'La pasarela confirmó la devolución al consultarla.']);

                        return 'succeeded';
                    }

                    if (!$gateway->repeatsRefundsSafely()) {
                        self::mark($row, ['status' => 'uncertain']);

                        return 'uncertain';
                    }
                }

                self::mark($row, ['status' => 'sending', 'sent_at' => now()]);
                $answer = $gateway->refund($payment, (float) $row->amount, $row->id);
            }
        } catch (ValidationException $e) {
            $answer = ['ok' => false, 'message' => $e->getMessage()];
        } catch (\Throwable $e) {
            report($e);
            $answer = ['ok' => false, 'uncertain' => true, 'message' => 'Se cortó la comunicación con la pasarela.'];
        }

        $status = $answer['ok'] ? 'succeeded' : ($asked || ($answer['uncertain'] ?? false) ? 'uncertain' : 'rejected');
        self::mark($row, [
            'status' => $status, 'message' => mb_substr((string) ($answer['message'] ?? ''), 0, 255) ?: null,
            'external_id' => $answer['ok'] ? mb_substr((string) ($answer['external_id'] ?? ''), 0, 190) ?: null : null,
        ]);

        return $status;
    }

    private static function settle(Tenant $tenant, object $sale, string $operation, array $data, callable $apply, bool $discarded = false): array
    {
        $rows = self::rows($operation);
        $currency = $sale->currency ?? null;
        $done = $rows->where('status', 'succeeded')->whereNull('registered_at');
        $failed = $rows->firstWhere('status', 'rejected');

        if ($rows->contains(fn ($row) => in_array($row->status, ['uncertain', 'sending', 'queued'], true))) {
            self::release($operation);
            self::warn($tenant, $sale, $operation, 'No se sabe si la pasarela devolvió ' . Currency::format((float) $rows->sum('amount'), $currency) . " de la venta {$sale->code}. Ábrela y revisa la devolución.");
            abort(response()->json(['message' => 'La pasarela no respondió a tiempo y no sabemos si devolvió el dinero. No lo devuelvas por otro medio todavía: en la venta quedó el aviso para revisarlo y terminar.', 'code' => 'REFUND_UNCERTAIN'], 409));
        }

        if ($done->isEmpty()) {
            self::release($operation);

            if ($discarded) {
                return ['sale' => null, 'notice' => 'Listo: esa devolución quedó sin efecto y no se anotó nada. Si todavía corresponde, vuelve a hacerla.'];
            }

            throw ValidationException::withMessages(['amount' => 'La pasarela no aceptó la devolución: ' . ($failed->message ?? 'inténtalo de nuevo.')]);
        }

        self::$mode = self::SETTLE;
        self::$planned = round((float) $rows->sum('amount'), 2);
        self::$parts = $done->map(fn ($row) => ['id' => $row->id, 'amount' => round((float) $row->amount, 2), 'external_id' => $row->external_id])->values()->all();

        try {
            $fresh = DB::transaction(fn () => $apply($data));
        } catch (\Throwable $e) {
            report($e);
            self::release($operation);
            self::warn($tenant, $sale, $operation, 'La pasarela devolvió ' . Currency::format((float) $done->sum('amount'), $currency) . " de la venta {$sale->code}, pero falta anotarlo. Ábrela y termina la devolución.");
            abort(response()->json(['message' => 'La pasarela ya devolvió ' . Currency::format((float) $done->sum('amount'), $currency) . ', pero no se pudo anotar en la venta. Pulsa «Terminar devolución»: no se vuelve a pedir el dinero.', 'code' => 'REFUND_NOT_REGISTERED'], 409));
        } finally {
            self::$mode = null;
            self::$parts = [];
        }

        $missing = round(self::$planned - (float) $done->sum('amount'), 2);

        return ['sale' => $fresh, 'notice' => $missing > 0.001
            ? 'Se devolvieron ' . Currency::format((float) $done->sum('amount'), $currency) . ' y quedaron anotados. Faltan ' . Currency::format($missing, $currency) . ', que no salieron' . ($failed?->message ? ': ' . rtrim($failed->message, '.') : '') . '. Vuelve a intentarlo con esa parte o devuélvela por otro medio.'
            : null];
    }

    private static function release(string $operation): void
    {
        DB::table('gateway_refunds')->where('operation_id', $operation)->update(['claimed_at' => null, 'updated_at' => now()]);
    }

    private static function warn(Tenant $tenant, object $sale, string $operation, string $body): void
    {
        try {
            foreach (Notifier::staffWith($tenant->id, 'sales.refund', $sale->branch_id) as $userId) {
                Notifier::send($tenant->id, $userId, 'payment.refund_unfinished', 'Devolución por terminar', $body, "/sales?venta={$sale->id}", 'sale', $sale->id, "refund-unfinished:{$operation}");
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
