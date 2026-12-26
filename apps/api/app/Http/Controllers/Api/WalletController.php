<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\Idempotency;
use App\Models\Subscription;
use App\Support\Audit;
use App\Support\MessageRates;
use App\Support\MessageWallet;
use App\Support\PlanBilling;
use App\Support\PlanTransfers;
use App\Support\Subscriptions;
use App\Support\WalletTopups;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WalletController extends Controller
{
    public const SUPPORT = 'Entraste como soporte: desde aquí no se puede recargar ni cambiar el saldo de la empresa.';

    private function tenant(Request $request): \App\Models\Tenant
    {
        abort_unless(MessageWallet::enabled(), 404, MessageWallet::OFF_TEXT);
        abort_if($request->user()->tenant_id === null, 403);

        return \App\Models\Tenant::findOrFail($request->user()->tenant_id);
    }

    private function own(Request $request): void
    {
        abort_if(Audit::impersonatorId($request) !== null, 403, self::SUPPORT);
    }

    private function subscription(Request $request): Subscription
    {
        $subscription = Subscriptions::latest($request->user()->tenant_id);
        abort_if($subscription === null, 422, 'Tu empresa no tiene un plan. Elige uno para empezar.');

        return $subscription;
    }

    private function payload(Request $request): array
    {
        $tenant = $this->tenant($request);
        $subscription = Subscriptions::latest($tenant->id);
        $topup = $request->user()->allows('wallet.topup');

        return MessageWallet::present($tenant) + [
            'options'   => $subscription && $topup ? WalletTopups::options($subscription) : null,
            'topups'    => $subscription ? WalletTopups::open($subscription) : [],
            'can_topup' => $topup && Audit::impersonatorId($request) === null,
        ];
    }

    public function show(Request $request)
    {
        $tenant = $this->tenant($request);
        $subscription = Subscriptions::latest($tenant->id);

        if ($subscription && DB::table('plan_payments')->where('subscription_id', $subscription->id)->where('intent', WalletTopups::INTENT)
            ->where('provider', 'mercadopago')->where('status', 'pending')->where('created_at', '>', now()->subDay())->exists()) {
            try {
                PlanBilling::sync($subscription);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->json($this->payload($request));
    }

    public function moves(Request $request)
    {
        $tenant = $this->tenant($request);
        $filters = $request->validate([
            'cursor' => 'nullable|integer|min:1',
            'from'   => 'nullable|date_format:Y-m-d',
            'to'     => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'kind'   => ['nullable', Rule::in(array_keys(MessageWallet::MOVES))],
            'limit'  => 'nullable|integer|min:1|max:200',
        ], ['to.after_or_equal' => 'La fecha final no puede ser anterior a la inicial.']);

        return response()->json(MessageWallet::moves($tenant, $filters, (int) ($filters['limit'] ?? 50)));
    }

    public function settings(Request $request)
    {
        $tenant = $this->tenant($request);
        $this->own($request);
        $money = ['numeric', 'min:0', 'max:99999', 'regex:/^\d+(\.\d{1,2})?$/'];
        $values = $request->validate([
            'low_alert_at'   => ['sometimes', 'required', ...$money],
            'auto_topup'     => 'sometimes|required|boolean',
            'auto_below'     => ['nullable', 'required_if_accepted:auto_topup', ...$money],
            'auto_amount'    => ['nullable', 'required_if_accepted:auto_topup', ...$money],
            'auto_month_max' => ['nullable', 'required_if_accepted:auto_topup', ...$money],
        ], [
            'low_alert_at.required'              => 'Escribe desde qué monto quieres que te avisemos.',
            'auto_below.required_if_accepted'     => 'Escribe desde qué monto se recarga sola.',
            'auto_amount.required_if_accepted'    => 'Escribe cuánto se recarga cada vez.',
            'auto_month_max.required_if_accepted' => 'Escribe el tope de cada mes.',
            '*.regex'                             => 'Usa dos decimales como máximo.',
        ]);

        $current = MessageWallet::of($tenant->id);
        $next = array_merge([
            'auto_topup' => (bool) $current->auto_topup, 'auto_below' => $current->auto_below, 'auto_amount' => $current->auto_amount, 'auto_month_max' => $current->auto_month_max,
        ], $values);

        if ($next['auto_topup']) {
            foreach (['auto_below' => 'Escribe desde qué monto se recarga sola.', 'auto_amount' => 'Escribe cuánto se recarga cada vez.', 'auto_month_max' => 'Escribe el tope de cada mes.'] as $field => $message) {
                if ($next[$field] === null) {
                    throw ValidationException::withMessages([$field => $message]);
                }
            }

            $amount = WalletTopups::assertAmount(bcadd((string) $next['auto_amount'], '0', 2), 'auto_amount');

            if (bccomp(bcadd((string) $next['auto_month_max'], '0', 2), $amount, 2) < 0) {
                throw ValidationException::withMessages(['auto_month_max' => 'El tope del mes no puede ser menor que una recarga.']);
            }

            if (!PlanBilling::savedCard($this->subscription($request))) {
                throw ValidationException::withMessages(['auto_topup' => 'Para recargar solo necesitas una tarjeta guardada. Guárdala primero en Tu plan.']);
            }
        }

        $after = MessageWallet::settings($tenant->id, $values);
        [$before, $changed] = Audit::changed(
            array_map(fn ($key) => $current->$key, array_combine(array_keys($values), array_keys($values))),
            array_map(fn ($key) => $after->$key, array_combine(array_keys($values), array_keys($values))),
        );
        Audit::log($request, 'wallet.settings_changed', ['tenant' => $tenant->id, 'entity_type' => 'wallet', 'before' => $before ?: null, 'after' => $changed ?: null]);

        return response()->json($this->payload($request));
    }

    public function topup(Request $request)
    {
        $this->tenant($request);
        $this->own($request);

        if (!$request->header(Idempotency::HEADER)) {
            return response()->json(['message' => 'Falta la clave para no cobrar dos veces. Recarga la página e inténtalo de nuevo.', 'code' => 'IDEMPOTENCY_KEY_REQUIRED'], 400);
        }

        $values = $request->validate([
            'amount'           => 'required',
            'method'           => 'required|in:link,card,transfer',
            'method_id'        => 'required_if:method,transfer|nullable|string|max:40',
            'operation_number' => 'required_if:method,transfer|nullable|string|max:60',
            'paid_on'          => 'required_if:method,transfer|nullable|date|before_or_equal:today|after:' . now()->subDays(60)->toDateString(),
            'voucher'          => 'required_if:method,transfer|nullable|string',
        ], [
            'amount.required'              => 'Elige cuánto vas a recargar.',
            'method.required'              => 'Elige cómo vas a pagar.',
            'method_id.required_if'        => 'Elige a dónde pagaste.',
            'operation_number.required_if' => 'Escribe el número de operación que aparece en tu comprobante.',
            'paid_on.required_if'          => 'Escribe la fecha en que pagaste.',
            'paid_on.before_or_equal'      => 'La fecha no puede ser de un día que todavía no llega.',
            'paid_on.after'                => 'La fecha es muy antigua.',
            'voucher.required_if'          => 'Sube la foto o captura del comprobante.',
        ]);
        $subscription = $this->subscription($request);

        if ($values['method'] === 'transfer') {
            $row = WalletTopups::transfer($subscription, $request->user(), $values['amount'], $values);
            $result = ['payment_id' => $row->id, 'status' => 'review', 'checkout_url' => null, 'message' => 'Recibimos tu comprobante. Lo revisaremos en ' . PlanTransfers::config()['review_text'] . ' y te avisaremos cuando el saldo esté listo.'];
        } else {
            $result = WalletTopups::checkout($subscription, $request->user(), $values['amount'], $values['method']);
            $result['message'] = $result['status'] === 'paid' ? 'Listo: sumamos la recarga a tu saldo. Tu plan sigue igual.' : null;
        }

        Audit::log($request, 'wallet.topup_started', ['tenant' => $subscription->tenant_id, 'entity_type' => 'wallet', 'entity_id' => $result['payment_id'], 'after' => ['amount' => (float) $values['amount'], 'method' => ['link' => 'Pago en línea', 'card' => 'Tarjeta guardada', 'transfer' => 'Yape, Plin o transferencia'][$values['method']]]]);

        return response()->json($result, 201);
    }

    public function confirm(Request $request, string $payment)
    {
        $this->tenant($request);
        $this->own($request);
        $token = $request->validate(['token' => ['required', 'string', 'max:120', 'regex:/^(tkn|ype)_[A-Za-z0-9_]+$/']], ['token.regex' => 'Culqi no devolvió una tarjeta válida. Inténtalo de nuevo.'])['token'];
        $subscription = $this->subscription($request);
        abort_unless(DB::table('plan_payments')->where('id', $payment)->where('subscription_id', $subscription->id)->where('intent', WalletTopups::INTENT)->exists(), 404, 'Esta recarga no existe.');

        return response()->json(PlanBilling::confirmPay($subscription, $payment, $token, $request->user()));
    }

    public function transferOptions(Request $request)
    {
        $this->tenant($request);
        abort_unless(PlanTransfers::enabled(), 404, 'La plataforma no recibe pagos por transferencia por ahora.');
        $config = PlanTransfers::config();

        return response()->json([
            'review_text' => $config['review_text'],
            'accounts'    => collect($config['accounts'])->filter(fn ($account) => ($account['currency'] ?? MessageRates::CURRENCY) === MessageRates::CURRENCY)
                ->map(fn ($account) => $account + ['label' => PlanTransfers::label($account)])->values(),
        ]);
    }

    public function quote(Request $request)
    {
        $tenant = $this->tenant($request);
        $values = $request->validate([
            'channel'  => ['required', Rule::in(array_keys(MessageRates::CHANNELS))],
            'category' => ['required', Rule::in(['marketing', 'utility', 'service', 'authentication'])],
            'count'    => 'required|integer|min:1|max:1000000',
        ]);

        return response()->json(array_diff_key(MessageWallet::quote($tenant, $values['channel'], $values['category'], (int) $values['count']), ['rate_id' => 1]));
    }
}
