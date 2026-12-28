<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Support\Audit;
use App\Support\MessageRates;
use App\Support\MessageWallet;
use App\Support\Rls;
use App\Support\WalletTopups;
use App\Support\OnlineGiftCards;
use App\Support\WhatsAppBrake;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PlatformWalletController extends Controller
{
    private const MONEY = 'regex:/^\d{1,5}(\.\d{1,6})?$/';

    public function rates()
    {
        return response()->json([
            'current'     => MessageRates::currentAll()->map(fn ($rate) => MessageRates::present($rate))->values(),
            'history'     => MessageRates::history()->map(fn ($rate) => MessageRates::present($rate))->values(),
            'tax_rate'    => \App\Support\PlanInvoices::TAX_RATE,
            'notice_days' => MessageRates::NOTICE_DAYS,
            'settings'    => $this->settingsPayload(),
        ]);
    }

    private function settingsPayload(): array
    {
        return ['enabled' => MessageWallet::enabled()] + WalletTopups::config();
    }

    public function storeRate(Request $request)
    {
        $values = $request->validate([
            'channel'     => ['required', Rule::in(array_keys(MessageRates::CHANNELS))],
            'category'    => 'required|string|max:20',
            'cost'        => ['required', self::MONEY],
            'price'       => ['required_if:channel,email', 'nullable', 'regex:/^\d{1,5}(\.\d{1,4})?$/'],
            'valid_from'  => 'nullable|date',
            'accept_loss' => 'boolean',
            'note'        => 'nullable|string|max:200',
        ], [
            'cost.required'     => 'Escribe cuánto te cuesta.',
            'cost.regex'        => 'Escribe el costo con números y hasta 6 decimales.',
            'price.required_if' => 'Escribe cuánto cobras por cada correo.',
            'price.regex'       => 'Escribe el precio con números y hasta 4 decimales.',
        ]);

        $before = MessageRates::current($values['channel'], $values['category']);
        $rate = MessageRates::save($values, $request->user()->id);
        $label = MessageRates::LABELS[$rate->channel][$rate->category];
        Audit::log($request, 'platform.message_rate_saved', [
            'entity_type'  => 'message_rate',
            'entity_id'    => $rate->id,
            'entity_label' => $label,
            'before'       => $before ? ['cost' => (string) $before->cost, 'price' => (string) $before->price] : null,
            'after'        => ['cost' => (string) $rate->cost, 'price' => (string) $rate->price, 'valid_from' => (string) $rate->valid_from],
        ]);

        return response()->json(MessageRates::present($rate), 201);
    }

    public function settings(Request $request)
    {
        $values = $request->validate([
            'enabled' => 'required|boolean',
            'quick'   => 'required|array|min:1|max:4',
            'quick.*' => 'required|integer|min:1|max:99999|distinct',
            'min'     => 'required|integer|min:1|max:99999',
            'max'     => 'required|integer|gte:min|max:99999',
        ], ['max.gte' => 'El máximo no puede ser menor que el mínimo.', 'quick.*.distinct' => 'Los montos sugeridos no se repiten.']);

        if (collect($values['quick'])->contains(fn ($amount) => $amount < $values['min'] || $amount > $values['max'])) {
            throw ValidationException::withMessages(['quick' => 'Los montos sugeridos deben estar entre el mínimo y el máximo.']);
        }

        $before = $this->settingsPayload();
        sort($values['quick']);
        PlatformSetting::put([
            MessageWallet::SWITCH => (bool) $values['enabled'],
            WalletTopups::SETTING => ['quick' => array_map('intval', $values['quick']), 'min' => (int) $values['min'], 'max' => (int) $values['max']],
        ]);
        $after = $this->settingsPayload();
        $flat = fn (array $v) => ['enabled' => $v['enabled'], 'text' => 'Recargas de ' . $v['min'] . ' a ' . $v['max'] . '; sugeridas: ' . implode(', ', $v['quick'])];
        [$b, $a] = Audit::changed($flat($before), $flat($after));
        Audit::log($request, 'platform.wallet_settings_changed', ['before' => $b ?: null, 'after' => $a ?: null]);

        return response()->json($after);
    }

    public function giftCardLimits()
    {
        return response()->json(OnlineGiftCards::limits());
    }

    public function saveGiftCardLimits(Request $request)
    {
        $values = $request->validate([
            'max_amount' => 'required|integer|min:20|max:100000',
            'max_daily'  => 'required|integer|gte:max_amount|max:500000',
            'hold_hours' => 'required|integer|min:0|max:168',
        ], [
            'max_daily.gte'  => 'El tope por día no puede ser menor que el de una tarjeta.',
            'max_amount.min' => 'El tope por tarjeta debe ser de 20 o más.',
            'hold_hours.max' => 'La espera puede ser de hasta 168 horas (una semana).',
        ]);

        $before = OnlineGiftCards::limits();
        [$old, $new] = Audit::changed($this->limitNames($before), $this->limitNames(OnlineGiftCards::saveLimits($values)));
        Audit::log($request, 'platform.gift_card_limits_changed', ['before' => $old ?: null, 'after' => $new ?: null]);

        return $this->giftCardLimits();
    }

    private function limitNames(array $limits): array
    {
        return ['gift_max' => $limits['max_amount'], 'gift_daily' => $limits['max_daily'], 'hold_hours' => $limits['hold_hours']];
    }

    public function brake()
    {
        return response()->json(WhatsAppBrake::present());
    }

    public function saveBrake(Request $request)
    {
        $limit = (int) $this->brakeLimit($request, 'required');
        $before = WhatsAppBrake::general();
        WhatsAppBrake::saveGeneral($limit);
        Audit::log($request, 'platform.whatsapp_brake_changed', ['before' => ['limit_day' => $before], 'after' => ['limit_day' => $limit]]);

        return $this->brake();
    }

    public function saveTenantBrake(Request $request, string $tenant)
    {
        $tenant = Tenant::findOrFail($tenant);
        $limit = $this->brakeLimit($request, 'present');
        $before = WhatsAppBrake::limit($tenant->id);
        WhatsAppBrake::saveFor($tenant->id, $limit);
        Audit::log($request, 'platform.whatsapp_brake_changed', ['tenant' => $tenant->id, 'entity_type' => 'tenant', 'entity_id' => $tenant->id, 'entity_label' => $tenant->name, 'before' => ['limit_day' => $before], 'after' => ['limit_day' => WhatsAppBrake::limit($tenant->id)]]);

        return $this->brake();
    }

    private function brakeLimit(Request $request, string $rule): ?int
    {
        $value = $request->validate(['limit' => [$rule, 'nullable', 'integer', 'min:1', 'max:' . WhatsAppBrake::MAX]], [
            'limit.required' => 'Escribe cuántos mensajes pueden salir por día.',
            'limit.integer'  => 'Escribe un número entero.',
            'limit.min'      => 'Escribe 1 o más.',
            'limit.max'      => 'El número es demasiado grande.',
        ])['limit'];

        abort_if($rule === 'required' && $value === null, 422, 'Escribe cuántos mensajes pueden salir por día.');

        return $value === null ? null : (int) $value;
    }

    public function wallets(Request $request)
    {
        $search = trim((string) ($request->validate(['search' => 'nullable|string|max:80'])['search'] ?? ''));

        return response()->json(Rls::bypass(function () use ($search) {
            $rows = DB::table('tenants as t')->leftJoin('message_wallets as w', 'w.tenant_id', '=', 't.id')
                ->whereNull('t.deleted_at')->where('t.is_demo', false)
                ->when($search !== '', fn ($q) => $q->where('t.name', 'ilike', '%' . addcslashes($search, '%_\\') . '%'), fn ($q) => $q->whereNotNull('w.tenant_id'))
                ->orderByRaw('w.balance desc nulls last')->orderBy('t.name')->limit(200)
                ->get(['t.id', 't.name', 'w.currency', 'w.balance', 'w.reserved', 'w.paused', 'w.auto_topup']);

            return [
                'items'     => $rows->map(fn ($row) => [
                    'id'         => $row->id,
                    'name'       => $row->name,
                    'currency'   => trim((string) ($row->currency ?? MessageRates::CURRENCY)),
                    'balance'    => (string) ($row->balance ?? '0.0000'),
                    'reserved'   => (string) ($row->reserved ?? '0.0000'),
                    'available'  => bcsub((string) ($row->balance ?? '0'), (string) ($row->reserved ?? '0'), MessageWallet::SCALE),
                    'paused'     => (bool) $row->paused,
                    'auto_topup' => (bool) $row->auto_topup,
                ])->values(),
                'liability' => (string) (DB::table('message_wallets')->sum('balance') ?: '0.0000'),
            ];
        }));
    }

    public function wallet(Request $request, string $tenant)
    {
        $tenant = Tenant::findOrFail($tenant);
        $filters = $request->validate(['cursor' => 'nullable|integer|min:1']);

        return response()->json(MessageWallet::present($tenant) + ['tenant' => ['id' => $tenant->id, 'name' => $tenant->name], 'moves' => MessageWallet::moves($tenant, $filters, 20)]);
    }

    public function adjust(Request $request, string $tenant)
    {
        $tenant = Tenant::findOrFail($tenant);
        $values = $request->validate([
            'kind'   => 'required|in:bonus,adjust',
            'amount' => ['required', 'regex:/^-?\d{1,6}(\.\d{1,4})?$/'],
            'note'   => 'required|string|min:5|max:200',
        ], [
            'amount.required' => 'Escribe el monto.',
            'amount.regex'    => 'Escribe el monto con números.',
            'note.required'   => 'Escribe el motivo.',
            'note.min'        => 'Escribe el motivo, con al menos 5 letras.',
        ]);

        MessageWallet::adjust($tenant->id, $values['kind'], (string) $values['amount'], $values['note'], $request->user()->id);
        Audit::log($request, 'wallet.adjusted', ['tenant' => $tenant->id, 'entity_type' => 'wallet', 'entity_label' => $tenant->name, 'after' => ['amount' => (string) $values['amount'], 'type' => MessageWallet::MOVES[$values['kind']], 'reason' => $values['note']]]);

        return response()->json(MessageWallet::present($tenant->fresh()) + ['tenant' => ['id' => $tenant->id, 'name' => $tenant->name], 'moves' => MessageWallet::moves($tenant, [], 20)]);
    }
}
