<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SaasModule;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Support\AppointmentFlow;
use App\Support\Audit;
use App\Support\Confirmations;
use App\Support\Inventory;
use App\Support\Loyalty;
use App\Support\OnlineBooking;
use App\Support\Commissions;
use App\Support\Quotes;
use App\Support\Sales;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TenantSettingController extends Controller
{
    private const AUDIT_ON_MISS = [
        'notify'         => 'Solo avisar',
        'notify_release' => 'Avisar y luego liberar',
        'release'        => 'Liberar de inmediato',
    ];

    private const AUDIT_MISS_ACTIONS = [
        'none'  => 'No pasa nada',
        'note'  => 'Dejar una nota',
        'block' => 'Nota y dejar de reservar en línea',
        'deposit' => 'Nota y pedir adelanto para reservar en línea',
    ];

    private const AUDIT_EQUIPMENT_DOWN = [
        'none'    => 'No pasa nada',
        'observe' => 'Mostrarlo como observación',
        'disable' => 'Dejar la sala fuera de uso',
    ];

    private const AUDIT_CANCEL_POLICIES = [
        'unused_quote'  => 'Lo usado al precio del presupuesto',
        'unused_normal' => 'Lo usado a precio normal',
        'none'          => 'No se devuelve dinero',
    ];

    private function tenant(Request $request): Tenant
    {
        $user = $request->user();

        abort_unless($user->allows('settings.view'), 403, 'Tu cuenta no tiene permiso para ver la configuración de la empresa.');

        return $user->tenant->load(['businessType', 'settings', 'activeSubscription.plan']);
    }

    public function show(Request $request)
    {
        return response()->json($this->payload($this->tenant($request)));
    }

    public function update(Request $request)
    {
        $tenant = $this->tenant($request);
        $toggleable = $tenant->toggleableModules();

        $validated = $request->validate([
            'modules_off'   => 'sometimes|array',
            'modules_off.*' => ['string', 'distinct', Rule::in($toggleable)],
            'vocabulary'    => 'sometimes|array',
            'appointment_statuses' => 'sometimes|array',
            'booking_rules' => 'sometimes|array',
            'booking_rules.confirm_deadline_hours' => 'required_with:booking_rules|integer|min:0|max:168',
            'booking_rules.confirm_on_miss'        => ['required_with:booking_rules', Rule::in(Confirmations::MODES)],
            'booking_rules.confirm_release_hours'  => 'required_with:booking_rules|integer|min:0|max:168',
            'booking_rules.cancel_window_hours'    => 'required_with:booking_rules|integer|min:0|max:168',
            'equipment_down' => ['sometimes', Rule::in(['none', 'observe', 'disable'])],
            'sales_rules' => 'sometimes|array',
            'sales_rules.prices_include_tax' => 'required_with:sales_rules|boolean',
            'sales_rules.tax_rate'           => 'required_with:sales_rules|numeric|min:0|max:100',
            'sales_rules.require_open_cash'  => 'required_with:sales_rules|boolean',
            'sales_rules.partial_payments'   => 'required_with:sales_rules|boolean',
            'sales_rules.cash_tolerance'     => 'required_with:sales_rules|numeric|min:0|max:9999',
            'sales_rules.auto_register'      => 'sometimes|boolean',
            'sales_rules.refund_days'        => 'sometimes|integer|min:0|max:365',
            'sales_rules.pay_before_service' => 'sometimes|boolean',
            'sales_rules.arrive_minutes'     => 'sometimes|integer|min:0|max:240',
            'sales_rules.cash_review_over'   => 'sometimes|numeric|min:0|max:9999999',
            'sales_rules.refund_approval_over' => 'sometimes|numeric|min:0|max:9999999',
            'sales_rules.tips_enabled'     => 'sometimes|boolean',
            'sales_rules.max_discount'     => 'sometimes|numeric|min:0|max:100',
            'payment_rules' => 'sometimes|array',
            'payment_rules.require_deposit'      => 'required_with:payment_rules|boolean',
            'payment_rules.deposit_minutes'      => 'required_with:payment_rules|integer|min:5|max:1440',
            'payment_rules.deposit_refund_hours' => 'required_with:payment_rules|integer|min:0|max:720',
            'payment_rules.deposit_on_cancel'    => ['sometimes', Rule::in(['credit', 'refund'])],
            'payment_rules.link_hours'           => 'required_with:payment_rules|integer|min:1|max:720',
            'booking_misses' => 'sometimes|array',
            'booking_misses.action'     => ['required_with:booking_misses', Rule::in(['none', 'note', 'block', 'deposit'])],
            'booking_misses.deposit_percent' => 'sometimes|integer|min:1|max:100',
            'booking_misses.limit'      => 'required_with:booking_misses|integer|min:1|max:20',
            'booking_misses.block_days' => 'required_with:booking_misses|integer|min:0|max:3650',
            'booking_misses.count_late_cancel' => 'sometimes|boolean',
            'session_idle_minutes' => 'sometimes|integer|min:5|max:1440',
            'session_idle_roles'   => 'sometimes|array',
            'session_idle_roles.*' => 'nullable|integer|min:5|max:1440',
            'mfa_admin' => ['sometimes', 'boolean', fn ($attribute, $value, $fail) => $request->user()->isTenantAdmin() ? null : $fail('Solo el administrador de la empresa puede cambiar el código al entrar.')],
            'lock_attempts' => ['sometimes', 'integer', 'min:' . \App\Support\AccountSecurity::MIN_LOCK_ATTEMPTS, 'max:' . \App\Support\AccountSecurity::MAX_LOCK_ATTEMPTS, fn ($attribute, $value, $fail) => $request->user()->isTenantAdmin() ? null : $fail('Solo el administrador de la empresa puede cambiar el bloqueo por intentos.')],
            'help_enabled' => ['sometimes', 'boolean', fn ($attribute, $value, $fail) => $request->user()->isTenantAdmin() ? null : $fail('Solo el administrador de la empresa puede encender o apagar la autoayuda.')],
            'customer_groups' => 'sometimes|array',
            'customer_groups.inactive_days'   => 'required_with:customer_groups|integer|min:15|max:730',
            'customer_groups.frequent_visits' => 'required_with:customer_groups|integer|min:2|max:60',
            'customer_groups.vip_spend'       => 'required_with:customer_groups|numeric|min:1|max:9999999',
            'customer_groups.manager_scope'   => ['sometimes', Rule::in(['branch', 'choose'])],
            'inventory_rules' => 'sometimes|array',
            'inventory_rules.allow_negative'     => 'required_with:inventory_rules|boolean',
            'inventory_rules.consume_on_service' => 'required_with:inventory_rules|boolean',
            'inventory_rules.transfer_two_step'  => 'required_with:inventory_rules|boolean',
            'inventory_rules.cost_method'        => ['required_with:inventory_rules', Rule::in(array_keys(Inventory::COST_METHODS))],
            'inventory_rules.alert_min_stock'    => 'required_with:inventory_rules|boolean',
            'loyalty_rules' => 'sometimes|array',
            'loyalty_rules.points_enabled'          => 'required_with:loyalty_rules|boolean',
            'loyalty_rules.amount_per_point'        => 'required_with:loyalty_rules|numeric|min:0.1|max:999999',
            'loyalty_rules.point_value'             => 'required_with:loyalty_rules|numeric|min:0.01|max:999999',
            'loyalty_rules.min_redeem_points'       => 'required_with:loyalty_rules|integer|min:1|max:999999',
            'loyalty_rules.points_validity_days'    => 'required_with:loyalty_rules|integer|min:0|max:3650',
            'loyalty_rules.gift_cards_enabled'      => 'required_with:loyalty_rules|boolean',
            'loyalty_rules.gift_card_validity_days' => 'required_with:loyalty_rules|integer|min:0|max:3650',
            'loyalty_rules.vip_multiplier'          => 'sometimes|numeric|min:1|max:5',
            'commission_rules' => 'sometimes|array',
            'commission_rules.base'           => 'required_with:commission_rules|in:net,gross',
            'commission_rules.on_products'    => 'required_with:commission_rules|boolean',
            'commission_rules.on_package_use' => 'required_with:commission_rules|boolean',
            'commission_rules.auto_approve'   => 'required_with:commission_rules|boolean',
            'quote_rules' => 'sometimes|array',
            'quote_rules.validity_days'        => 'required_with:quote_rules|integer|min:0|max:3650',
            'quote_rules.allow_installments'   => 'required_with:quote_rules|boolean',
            'quote_rules.auto_create_sale'     => 'required_with:quote_rules|boolean',
            'quote_rules.track_clinical_zones' => 'required_with:quote_rules|boolean',
            'quote_rules.plan_validity_days'   => 'required_with:quote_rules|integer|min:1|max:3650',
            'quote_rules.cancel_policy'        => ['required_with:quote_rules', Rule::in(array_keys(Quotes::CANCEL_POLICIES))],
            'quote_rules.portal_accept'        => 'sometimes|boolean',
            'penalty_rules' => 'sometimes|array',
            'penalty_rules.enabled'             => 'required_with:penalty_rules|boolean',
            'penalty_rules.no_show_percent'     => 'required_with:penalty_rules|numeric|min:0|max:100',
            'penalty_rules.late_cancel_percent' => 'required_with:penalty_rules|numeric|min:0|max:100',
            'membership_rules' => 'sometimes|array',
            'membership_rules.grace_days' => 'required_with:membership_rules|integer|min:0|max:60',
            'walkin_rules' => 'sometimes|array',
            'walkin_rules.self_checkin' => 'required_with:walkin_rules|boolean',
            'walkin_rules.max_wait'     => 'required_with:walkin_rules|integer|min:10|max:300',
            'classes_rules' => 'sometimes|array',
            'classes_rules.waitlist'           => 'required_with:classes_rules|boolean',
            'classes_rules.auto_promote'       => 'required_with:classes_rules|boolean',
            'classes_rules.portal_leave_hours' => 'required_with:classes_rules|integer|min:0|max:168',
            'waitlist_rules' => 'sometimes|array',
            'waitlist_rules.enabled'     => 'required_with:waitlist_rules|boolean',
            'waitlist_rules.notify_mode' => ['required_with:waitlist_rules', Rule::in(\App\Support\Waitlist::MODES)],
            'waitlist_rules.reply_hours' => 'required_with:waitlist_rules|integer|min:1|max:72',
            'session_portal_idle_minutes' => ['sometimes', 'integer', 'min:0', 'max:1440', fn ($attribute, $value, $fail) => $value > 0 && $value < 5 ? $fail('El tiempo sin actividad del portal va de 5 a 1440 minutos (24 horas).') : null],
        ] + collect(array_keys(Tenant::DEFAULT_VOCABULARY))
            ->mapWithKeys(fn ($key) => ["vocabulary.$key" => 'nullable|string|max:40'])
            ->all()
          + collect(Tenant::GENDERED)
            ->mapWithKeys(fn ($key) => ["vocabulary.{$key}_gender" => ['nullable', Rule::in(['m', 'f'])]])
            ->all()
          + collect(AppointmentFlow::keys())
            ->mapWithKeys(fn ($key) => ["appointment_statuses.$key" => 'nullable|string|max:30'])
            ->all(), [
            'modules_off.*.in' => 'Ese módulo no está disponible para tu plan.',
            'vocabulary.client_gender.in' => 'Elige si se dice "el" o "la".',
            'vocabulary.pro_gender.in' => 'Elige si se dice "el" o "la".',
            'vocabulary.dependent_gender.in' => 'Elige si se dice "el" o "la".',
            'booking_rules.*.integer' => 'Escribe las horas como un número entero.',
            'booking_rules.*.min'     => 'Las horas no pueden ser negativas.',
            'booking_rules.*.max'     => 'El plazo máximo es de 168 horas (una semana).',
            'sales_rules.tax_rate.*'       => 'Escribe el impuesto como un porcentaje entre 0 y 100.',
            'sales_rules.cash_tolerance.*' => 'Escribe la tolerancia como un monto entre 0 y 9999.',
            'payment_rules.deposit_minutes.*'      => 'El tiempo para pagar el adelanto va de 5 a 1440 minutos.',
            'payment_rules.deposit_refund_hours.*' => 'Las horas para devolver el adelanto van de 0 a 720.',
            'payment_rules.deposit_on_cancel.*'    => 'Elige si el adelanto queda como saldo a favor o se devuelve.',
            'payment_rules.link_hours.*'           => 'Un link de pago vence entre 1 y 720 horas después.',
            'session_idle_minutes.*'               => 'El tiempo sin actividad va de 5 a 1440 minutos (24 horas).',
            'session_idle_roles.*.*'               => 'El tiempo sin actividad de cada rol va de 5 a 1440 minutos (24 horas).',
            'customer_groups.inactive_days.*'      => 'Los días para considerar inactivo a un cliente van de 15 a 730.',
            'customer_groups.frequent_visits.*'    => 'Las visitas para ser frecuente van de 2 a 60.',
            'membership_rules.grace_days.*'        => 'Los días de gracia de las membresías van de 0 a 60.',
            'waitlist_rules.reply_hours.*'         => 'El plazo para responder va de 1 a 72 horas.',
            'customer_groups.vip_spend.*'          => 'Escribe el monto VIP como un número mayor que 0.',
            'session_portal_idle_minutes.integer'  => 'El tiempo sin actividad del portal va de 5 a 1440 minutos (24 horas).',
            'session_portal_idle_minutes.min'      => 'El tiempo sin actividad del portal va de 5 a 1440 minutos (24 horas).',
            'session_portal_idle_minutes.max'      => 'El tiempo sin actividad del portal va de 5 a 1440 minutos (24 horas).',
        ]);

        if (isset($validated['booking_rules'])) {
            $rules = $validated['booking_rules'];

            if ($rules['confirm_on_miss'] === Confirmations::NOTIFY_RELEASE && $rules['confirm_release_hours'] >= $rules['confirm_deadline_hours']) {
                throw ValidationException::withMessages([
                    'booking_rules.confirm_release_hours' => 'La cita debe liberarse más cerca de su hora que el plazo para confirmar: usa un número de horas menor.',
                ]);
            }
        }

        $auditBefore = rescue(fn () => $this->auditSnapshot($tenant), null);
        $roomsModeBefore = \App\Support\Rooms::mode($tenant);
        $settings = $tenant->settings ?? new TenantSetting(['tenant_id' => $tenant->id]);

        if (array_key_exists('modules_off', $validated)) {
            $outOfReach = array_diff($settings->modules_off ?? [], $toggleable);
            $settings->modules_off = array_values(array_unique(array_merge($outOfReach, $validated['modules_off'])));
        }

        if (array_key_exists('vocabulary', $validated)) {
            $before = $tenant->vocabulary();
            $settings->vocabulary = collect($validated['vocabulary'])
                ->only([...array_keys(Tenant::DEFAULT_VOCABULARY), ...array_map(fn ($key) => "{$key}_gender", Tenant::GENDERED)])
                ->map(fn ($value) => trim((string) $value))
                ->filter()
                ->all();
            $after = Tenant::withGenders(
                array_merge(Tenant::DEFAULT_VOCABULARY, array_intersect_key($tenant->businessProfile('vocabulary'), Tenant::DEFAULT_VOCABULARY), array_intersect_key($settings->vocabulary, Tenant::DEFAULT_VOCABULARY)),
                $settings->vocabulary + $tenant->businessProfile('vocabulary'),
            );
            $changedWords = array_keys(array_filter($after, fn ($value, $key) => ($before[$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH));
            if ($changedWords) {
                \App\Models\AuditEvent::record($request, 'tenant.vocabulary_changed', $tenant, array_intersect_key($before, array_flip($changedWords)), array_intersect_key($after, array_flip($changedWords)));
            }
        }

        if (array_key_exists('appointment_statuses', $validated) && Schema::hasColumn('tenant_settings', 'appointment_statuses')) {
            $settings->appointment_statuses = collect($validated['appointment_statuses'])
                ->only(AppointmentFlow::keys())
                ->map(fn ($value) => trim((string) $value))
                ->filter()
                ->all();
        }

        if (isset($validated['booking_rules'])) {
            $settings->rules = array_merge($settings->rules ?? [], [
                'confirm.deadline_hours' => (int) $validated['booking_rules']['confirm_deadline_hours'],
                'confirm.on_miss'        => $validated['booking_rules']['confirm_on_miss'],
                'confirm.release_hours'  => (int) $validated['booking_rules']['confirm_release_hours'],
                'cancel.window_hours'    => (int) $validated['booking_rules']['cancel_window_hours'],
            ]);
        }

        if (isset($validated['equipment_down'])) {
            $settings->rules = array_merge($settings->rules ?? [], ['resources.equipment_down' => $validated['equipment_down']]);
        }

        if (isset($validated['sales_rules'])) {
            $settings->rules = array_merge($settings->rules ?? [], [
                'pos.prices_include_tax' => (bool) $validated['sales_rules']['prices_include_tax'],
                'pos.tax_rate'           => round((float) $validated['sales_rules']['tax_rate'], 2),
                'pos.require_open_cash'  => (bool) $validated['sales_rules']['require_open_cash'],
                'pos.partial_payments'   => (bool) $validated['sales_rules']['partial_payments'],
                'cash.tolerance'         => round((float) $validated['sales_rules']['cash_tolerance'], 2),
            ] + (array_key_exists('auto_register', $validated['sales_rules']) ? ['cash.auto_register' => (bool) $validated['sales_rules']['auto_register']] : [])
              + (array_key_exists('refund_days', $validated['sales_rules']) ? ['pos.refund_days' => (int) $validated['sales_rules']['refund_days']] : [])
              + (array_key_exists('pay_before_service', $validated['sales_rules']) ? ['pos.pay_before_service' => (bool) $validated['sales_rules']['pay_before_service']] : [])
              + (array_key_exists('arrive_minutes', $validated['sales_rules']) ? ['pos.arrive_minutes' => (int) $validated['sales_rules']['arrive_minutes']] : [])
              + (array_key_exists('cash_review_over', $validated['sales_rules']) ? ['cash.review_over' => round((float) $validated['sales_rules']['cash_review_over'], 2)] : [])
              + (array_key_exists('refund_approval_over', $validated['sales_rules']) ? ['pos.refund_approval_over' => round((float) $validated['sales_rules']['refund_approval_over'], 2)] : [])
              + (array_key_exists('tips_enabled', $validated['sales_rules']) ? ['pos.tips_enabled' => (bool) $validated['sales_rules']['tips_enabled']] : [])
              + (array_key_exists('max_discount', $validated['sales_rules']) ? ['pos.max_discount' => round((float) $validated['sales_rules']['max_discount'], 2)] : []));
        }

        if (isset($validated['payment_rules'])) {
            $settings->rules = array_merge($settings->rules ?? [], [
                'booking.require_deposit'      => (bool) $validated['payment_rules']['require_deposit'],
                'booking.deposit_minutes'      => (int) $validated['payment_rules']['deposit_minutes'],
                'booking.deposit_refund_hours' => (int) $validated['payment_rules']['deposit_refund_hours'],
                'booking.deposit_on_cancel'    => ($validated['payment_rules']['deposit_on_cancel'] ?? AppointmentFlow::rule($tenant, 'booking.deposit_on_cancel')) === 'refund' ? 'refund' : 'credit',
                'payments.link_hours'          => (int) $validated['payment_rules']['link_hours'],
            ]);
        }

        if (isset($validated['booking_misses'])) {
            $settings->rules = array_merge($settings->rules ?? [], [
                'booking.miss_action' => $validated['booking_misses']['action'],
                'booking.miss_limit'  => (int) $validated['booking_misses']['limit'],
                'booking.block_days'  => (int) $validated['booking_misses']['block_days'],
            ] + (array_key_exists('count_late_cancel', $validated['booking_misses']) ? ['booking.count_late_cancel' => (bool) $validated['booking_misses']['count_late_cancel']] : [])
              + (array_key_exists('deposit_percent', $validated['booking_misses']) ? ['booking.miss_deposit_percent' => (int) $validated['booking_misses']['deposit_percent']] : []));
        }

        $security = (array_key_exists('mfa_admin', $validated) ? ['security.mfa_admin' => (bool) $validated['mfa_admin']] : [])
            + (array_key_exists('lock_attempts', $validated) ? ['security.lock_attempts' => (int) $validated['lock_attempts']] : []);

        if ($security) {
            $settings->rules = array_merge($settings->rules ?? [], $security);
        }

        if (array_key_exists('help_enabled', $validated)) {
            $settings->rules = array_merge($settings->rules ?? [], ['help.enabled' => (bool) $validated['help_enabled']]);
        }

        if (isset($validated['session_idle_minutes'])) {
            $settings->rules = array_merge($settings->rules ?? [], ['session.idle_minutes' => (int) $validated['session_idle_minutes']]);
        }

        if (isset($validated['customer_groups'])) {
            $settings->rules = array_merge($settings->rules ?? [], [
                'crm.inactive_days'   => (int) $validated['customer_groups']['inactive_days'],
                'crm.frequent_visits' => (int) $validated['customer_groups']['frequent_visits'],
                'crm.vip_spend'       => round((float) $validated['customer_groups']['vip_spend'], 2),
            ] + (isset($validated['customer_groups']['manager_scope']) ? ['campaigns.manager_scope' => $validated['customer_groups']['manager_scope']] : []));
        }

        if (isset($validated['session_idle_roles'])) {
            $roleIds = DB::table('roles')->where('tenant_id', $tenant->id)->pluck('id')->all();
            $settings->rules = array_merge($settings->rules ?? [], ['session.idle_by_role' => collect($validated['session_idle_roles'])
                ->filter(fn ($minutes, $roleId) => $minutes !== null && in_array($roleId, $roleIds, true))
                ->map(fn ($minutes) => (int) $minutes)->all()]);
        }

        if (isset($validated['session_portal_idle_minutes'])) {
            $settings->rules = array_merge($settings->rules ?? [], ['session.portal_idle_minutes' => (int) $validated['session_portal_idle_minutes']]);
        }

        if (isset($validated['inventory_rules'])) {
            $settings->rules = array_merge($settings->rules ?? [], [
                'inventory.allow_negative'     => (bool) $validated['inventory_rules']['allow_negative'],
                'inventory.consume_on_service' => (bool) $validated['inventory_rules']['consume_on_service'],
                'inventory.transfer_two_step'  => (bool) $validated['inventory_rules']['transfer_two_step'],
                'inventory.cost_method'        => (string) $validated['inventory_rules']['cost_method'],
                'inventory.alert_min_stock'    => (bool) $validated['inventory_rules']['alert_min_stock'],
            ]);
        }

        if (isset($validated['loyalty_rules'])) {
            $settings->rules = array_merge($settings->rules ?? [], [
                'loyalty.points_enabled'          => (bool) $validated['loyalty_rules']['points_enabled'],
                'loyalty.amount_per_point'        => round((float) $validated['loyalty_rules']['amount_per_point'], 2),
                'loyalty.point_value'             => round((float) $validated['loyalty_rules']['point_value'], 2),
                'loyalty.min_redeem_points'       => (int) $validated['loyalty_rules']['min_redeem_points'],
                'loyalty.points_validity_days'    => (int) $validated['loyalty_rules']['points_validity_days'],
                'loyalty.gift_cards_enabled'      => (bool) $validated['loyalty_rules']['gift_cards_enabled'],
                'loyalty.gift_card_validity_days' => (int) $validated['loyalty_rules']['gift_card_validity_days'],
            ], isset($validated['loyalty_rules']['vip_multiplier']) ? ['loyalty.vip_multiplier' => round((float) $validated['loyalty_rules']['vip_multiplier'], 2)] : []);
        }

        if (isset($validated['commission_rules'])) {
            $settings->rules = array_merge($settings->rules ?? [], [
                'commission.base'           => (string) $validated['commission_rules']['base'],
                'commission.on_products'    => (bool) $validated['commission_rules']['on_products'],
                'commission.on_package_use' => (bool) $validated['commission_rules']['on_package_use'],
                'commission.auto_approve'   => (bool) $validated['commission_rules']['auto_approve'],
            ]);
        }

        if (isset($validated['quote_rules'])) {
            $settings->rules = array_merge($settings->rules ?? [], [
                'quotes.validity_days'        => (int) $validated['quote_rules']['validity_days'],
                'quotes.allow_installments'   => (bool) $validated['quote_rules']['allow_installments'],
                'quotes.auto_create_sale'     => (bool) $validated['quote_rules']['auto_create_sale'],
                'quotes.track_clinical_zones' => (bool) $validated['quote_rules']['track_clinical_zones'],
                'quotes.plan_validity_days'   => (int) $validated['quote_rules']['plan_validity_days'],
                'quotes.cancel_policy'        => $validated['quote_rules']['cancel_policy'],
            ] + (array_key_exists('portal_accept', $validated['quote_rules']) ? ['quotes.portal_accept' => (bool) $validated['quote_rules']['portal_accept']] : []));
        }

        if (isset($validated['penalty_rules'])) {
            $settings->rules = array_merge($settings->rules ?? [], [
                'penalties.enabled'       => (bool) $validated['penalty_rules']['enabled'],
                'noshow.fee_percent'      => round((float) $validated['penalty_rules']['no_show_percent'], 2),
                'cancel.late_fee_percent' => round((float) $validated['penalty_rules']['late_cancel_percent'], 2),
            ]);
        }

        if (isset($validated['membership_rules'])) {
            $settings->rules = array_merge($settings->rules ?? [], [
                'membership.grace_days' => (int) $validated['membership_rules']['grace_days'],
            ]);
        }

        if (isset($validated['waitlist_rules'])) {
            $settings->rules = array_merge($settings->rules ?? [], [
                'waitlist.enabled'     => (bool) $validated['waitlist_rules']['enabled'],
                'waitlist.notify_mode' => $validated['waitlist_rules']['notify_mode'],
                'waitlist.reply_hours' => (int) $validated['waitlist_rules']['reply_hours'],
            ]);
        }

        if (isset($validated['walkin_rules'])) {
            $settings->rules = array_merge($settings->rules ?? [], [
                'walkin.self_checkin' => (bool) $validated['walkin_rules']['self_checkin'],
                'walkin.max_wait'     => (int) $validated['walkin_rules']['max_wait'],
            ]);
        }

        if (isset($validated['classes_rules'])) {
            $settings->rules = array_merge($settings->rules ?? [], [
                'classes.waitlist'           => (bool) $validated['classes_rules']['waitlist'],
                'classes.auto_promote'       => (bool) $validated['classes_rules']['auto_promote'],
                'classes.portal_leave_hours' => (int) $validated['classes_rules']['portal_leave_hours'],
            ]);
        }

        $settings->save();

        $fresh = $tenant->fresh(['businessType', 'settings', 'activeSubscription.plan']);
        \App\Support\Rooms::modeChanged($fresh, $roomsModeBefore);
        $auditAfter = $auditBefore === null ? [] : rescue(fn () => $this->auditSnapshot($fresh), []);

        foreach ($auditAfter as $section => $values) {
            [$from, $to] = Audit::changed($auditBefore[$section] ?? [], $values);
            if ($to) {
                Audit::log($request, 'settings.changed', [
                    'tenant'       => $tenant->id,
                    'entity_type'  => 'settings',
                    'entity_label' => $section,
                    'before'       => $from,
                    'after'        => $to,
                ]);
            }
        }

        return response()->json($this->payload($fresh));
    }

    private const FACTORY_KEYS = ['booking_rules', 'resources', 'sales_rules', 'inventory_rules', 'loyalty_rules', 'quote_rules', 'commission_rules', 'walkin_rules', 'classes_rules', 'waitlist_rules', 'membership_rules', 'penalty_rules', 'session_idle_minutes', 'help_enabled', 'mfa_admin', 'lock_attempts', 'session_portal_idle_minutes', 'customer_groups', 'booking_misses', 'payment_rules'];

    private function factory(Tenant $tenant): array
    {
        $copy = clone $tenant;
        $settings = $tenant->settings ? clone $tenant->settings : null;
        $settings?->forceFill(['rules' => []]);
        $copy->setRelation('settings', $settings);

        return array_intersect_key($this->payload($copy, false), array_flip(self::FACTORY_KEYS));
    }

    private function payload(Tenant $tenant, bool $withFactory = true): array
    {
        $plan = $tenant->activeSubscription?->plan;
        $planKeys = $plan?->moduleKeys() ?? [];
        $platformOff = $tenant->modules_off ?? [];
        $active = $tenant->modules();
        $toggleable = $tenant->toggleableModules();

        $modules = SaasModule::orderBy('sort_order')->get()->map(function (SaasModule $module) use ($plan, $planKeys, $platformOff, $active, $toggleable) {
            $locked = match (true) {
                !$plan                                  => 'no_subscription',
                $module->is_core                        => 'core',
                !in_array($module->key, $planKeys, true) => 'plan',
                in_array($module->key, $platformOff, true) => 'platform',
                default                                 => null,
            };

            return [
                'key'        => $module->key,
                'name'       => $module->name,
                'is_core'    => $module->is_core,
                'enabled'    => in_array($module->key, $active, true),
                'can_toggle' => in_array($module->key, $toggleable, true),
                'locked'     => $locked,
            ];
        });

        return [
            'tenant' => [
                'name'               => $tenant->name,
                'code'               => $tenant->code,
                'business_type_name' => $tenant->businessType?->name,
                'plan_name'          => $plan?->name,
                'allow_customer_signup' => !$tenant->settings instanceof TenantSetting || $tenant->settings->allow_customer_signup !== false,
            ],
            'modules' => $modules,
            'vocabulary' => [
                'defaults'  => Tenant::withGenders(array_merge(Tenant::DEFAULT_VOCABULARY, array_intersect_key($tenant->businessProfile('vocabulary'), Tenant::DEFAULT_VOCABULARY)), $tenant->businessProfile('vocabulary')),
                'overrides' => (object) ($tenant->settings?->vocabulary ?? []),
                'current'   => $tenant->vocabulary(),
            ],
            'dependents' => $tenant->dependents(),
            'appointment_statuses' => AppointmentFlow::forTenant($tenant),
            'booking_rules' => [
                'confirm_deadline_hours' => (int) AppointmentFlow::rule($tenant, 'confirm.deadline_hours'),
                'confirm_on_miss'        => Confirmations::mode($tenant),
                'confirm_release_hours'  => (int) AppointmentFlow::rule($tenant, 'confirm.release_hours'),
                'cancel_window_hours'    => (int) AppointmentFlow::rule($tenant, 'cancel.window_hours'),
                'uses_confirmation'      => (bool) AppointmentFlow::rule($tenant, 'agenda.require_confirmation'),
                'pending_upcoming'       => \App\Models\Appointment::where('tenant_id', $tenant->id)->where('status', AppointmentFlow::PENDING)->where('starts_at', '>', now())->count(),
            ],
            'resources' => $tenant->hasModule('resources')
                ? ['equipment_down' => in_array(AppointmentFlow::rule($tenant, 'resources.equipment_down'), ['observe', 'disable'], true) ? AppointmentFlow::rule($tenant, 'resources.equipment_down') : 'none']
                : null,
            'sales_rules' => $tenant->hasModule('pos') ? Sales::rules($tenant) : null,
            'inventory_rules' => Inventory::enabled($tenant) ? Inventory::rules($tenant) : null,
            'loyalty_rules' => Loyalty::enabled($tenant) ? Loyalty::rules($tenant) : null,
            'quote_rules' => Quotes::enabled($tenant) ? Quotes::rules($tenant) : null,
            'commission_rules' => Commissions::enabled($tenant) ? Commissions::rules($tenant) : null,
            'walkin_rules' => $tenant->hasModule('walkin') ? \App\Support\Walkin::rules($tenant) : null,
            'classes_rules' => $tenant->hasModule('classes') ? \App\Support\ClassSessions::rules($tenant) : null,
            'waitlist_rules' => $tenant->hasModule('agenda') ? \App\Support\Waitlist::rules($tenant) : null,
            'membership_rules' => \App\Support\Memberships::enabled($tenant) ? ['grace_days' => \App\Support\Memberships::graceDays($tenant)] : null,
            'penalty_rules' => $tenant->hasModule('pos') ? \App\Support\Penalties::rules($tenant) : null,
            'session_idle_minutes' => (int) AppointmentFlow::rule($tenant, 'session.idle_minutes'),
            'session_idle_roles'   => DB::table('roles')->where('tenant_id', $tenant->id)->orderBy('created_at')->get(['id', 'name'])
                ->map(fn ($role) => ['id' => $role->id, 'name' => $role->name, 'minutes' => ((array) AppointmentFlow::rule($tenant, 'session.idle_by_role'))[$role->id] ?? null])->values(),
            'help_enabled' => (bool) AppointmentFlow::rule($tenant, 'help.enabled'),
            'mfa_admin' => \App\Support\AccountSecurity::adminRule($tenant),
            'lock_attempts' => \App\Support\AccountSecurity::tenantAttempts($tenant),
            'mfa_ready' => \App\Support\PlatformMail::ready(),
            'session_portal_idle_minutes' => (int) AppointmentFlow::rule($tenant, 'session.portal_idle_minutes'),
            'customer_groups' => $tenant->hasModule('marketing') ? [
                'inactive_days'   => (int) AppointmentFlow::rule($tenant, 'crm.inactive_days'),
                'frequent_visits' => (int) AppointmentFlow::rule($tenant, 'crm.frequent_visits'),
                'vip_spend'       => (float) AppointmentFlow::rule($tenant, 'crm.vip_spend'),
                'manager_scope'   => AppointmentFlow::rule($tenant, 'campaigns.manager_scope') === 'choose' ? 'choose' : 'branch',
            ] : null,
            'booking_misses' => $tenant->hasModule('booking') ? \App\Support\OnlineBooking::policy($tenant) : null,
            'payment_rules' => $tenant->hasModule('pos') && \App\Support\PaymentLinks::ready() ? [
                'require_deposit'      => (bool) AppointmentFlow::rule($tenant, 'booking.require_deposit'),
                'deposit_minutes'      => (int) AppointmentFlow::rule($tenant, 'booking.deposit_minutes'),
                'deposit_refund_hours' => (int) AppointmentFlow::rule($tenant, 'booking.deposit_refund_hours'),
                'deposit_on_cancel'    => \App\Support\PaymentLinks::onCancel($tenant),
                'link_hours'           => (int) AppointmentFlow::rule($tenant, 'payments.link_hours'),
                'booking'              => $tenant->hasModule('booking'),
            ] : null,
        ] + ($withFactory ? ['factory' => $this->factory($tenant)] : []);
    }

    private function auditSnapshot(Tenant $tenant): array
    {
        $active = $tenant->modules();
        $sales = Sales::rules($tenant);
        $quotes = Quotes::rules($tenant);
        $inventory = Inventory::rules($tenant);
        $loyalty = Loyalty::rules($tenant);
        $misses = OnlineBooking::policy($tenant);
        $equipment = AppointmentFlow::rule($tenant, 'resources.equipment_down');
        $onMiss = Confirmations::mode($tenant);

        return [
            'Módulos' => SaasModule::orderBy('sort_order')->get(['key', 'name'])
                ->mapWithKeys(fn (SaasModule $module) => [$module->name => in_array($module->key, $active, true)])
                ->all(),
            'Fases de la cita' => collect(AppointmentFlow::STATUSES)
                ->mapWithKeys(fn (array $status, string $key) => [$status['name'] => AppointmentFlow::name($tenant, $key)])
                ->all(),
            'Reglas de reserva' => [
                'confirm_deadline_hours' => (int) AppointmentFlow::rule($tenant, 'confirm.deadline_hours'),
                'confirm_on_miss'        => self::AUDIT_ON_MISS[$onMiss] ?? $onMiss,
                'confirm_release_hours'  => (int) AppointmentFlow::rule($tenant, 'confirm.release_hours'),
                'cancel_window_hours'    => (int) AppointmentFlow::rule($tenant, 'cancel.window_hours'),
            ],
            'Penalidades' => [
                'Activas'                => \App\Support\Penalties::rules($tenant)['enabled'] ? 'Sí' : 'No',
                'Por no asistir (%)'     => \App\Support\Penalties::rules($tenant)['no_show_percent'],
                'Por cancelar tarde (%)' => \App\Support\Penalties::rules($tenant)['late_cancel_percent'],
            ],
            'Si reserva en línea y no asiste' => [
                'miss_action'     => self::AUDIT_MISS_ACTIONS[$misses['action']] ?? $misses['action'],
                'miss_limit'      => $misses['limit'],
                'miss_block_days' => $misses['block_days'],
            ],
            'Salas y equipos' => [
                'equipment_down' => self::AUDIT_EQUIPMENT_DOWN[$equipment] ?? self::AUDIT_EQUIPMENT_DOWN['none'],
            ],
            'Ventas y caja' => [
                'prices_include_tax' => $sales['prices_include_tax'],
                'tax_rate'           => $sales['tax_rate'],
                'require_open_cash'  => $sales['require_open_cash'],
                'partial_payments'   => $sales['partial_payments'],
                'cash_tolerance'     => $sales['cash_tolerance'],
                'auto_register'      => $sales['auto_register'],
                'refund_days'        => $sales['refund_days'],
                'pay_before_service' => $sales['pay_before_service'],
                'arrive_minutes'     => $sales['arrive_minutes'],
                'cash_review_over'   => $sales['cash_review_over'] ?? 0,
                'refund_approval_over' => $sales['refund_approval_over'] ?? 0,
                'tips_enabled'       => $sales['tips_enabled'] ?? false,
                'max_discount'       => $sales['max_discount'] ?? 0,
            ],
            'Presupuestos y planes' => [
                'quote_validity_days'  => $quotes['validity_days'],
                'allow_installments'   => $quotes['allow_installments'],
                'auto_create_sale'     => $quotes['auto_create_sale'],
                'track_clinical_zones' => $quotes['track_clinical_zones'],
                'plan_validity_days'   => $quotes['plan_validity_days'],
                'quote_cancel_policy'  => self::AUDIT_CANCEL_POLICIES[$quotes['cancel_policy']] ?? $quotes['cancel_policy'],
                'quote_portal_accept'  => $quotes['portal_accept'],
            ],
            'Inventario y almacenes' => [
                'allow_negative'     => $inventory['allow_negative'],
                'consume_on_service' => $inventory['consume_on_service'],
                'transfer_two_step'  => $inventory['transfer_two_step'],
                'cost_method'        => Inventory::COST_METHODS[$inventory['cost_method']] ?? $inventory['cost_method'],
                'alert_min_stock'    => $inventory['alert_min_stock'],
            ],
            'Puntos y gift cards' => [
                'points_enabled'          => $loyalty['points_enabled'],
                'amount_per_point'        => $loyalty['amount_per_point'],
                'point_value'             => $loyalty['point_value'],
                'min_redeem_points'       => $loyalty['min_redeem_points'],
                'points_validity_days'    => $loyalty['points_validity_days'],
                'gift_cards_enabled'      => $loyalty['gift_cards_enabled'],
                'gift_card_validity_days' => $loyalty['gift_card_validity_days'],
                'vip_multiplier'          => $loyalty['vip_multiplier'],
            ],
            'Comisiones' => [
                'commission_base'           => ($commissions = Commissions::rules($tenant))['base'] === 'gross' ? 'Precio de lista' : 'Neto',
                'commission_on_products'    => $commissions['on_products'],
                'commission_on_package_use' => $commissions['on_package_use'],
                'commission_auto_approve'   => $commissions['auto_approve'],
            ],
            'Adelantos y links de pago' => [
                'require_deposit'      => (bool) AppointmentFlow::rule($tenant, 'booking.require_deposit'),
                'deposit_minutes'      => (int) AppointmentFlow::rule($tenant, 'booking.deposit_minutes'),
                'deposit_refund_hours' => (int) AppointmentFlow::rule($tenant, 'booking.deposit_refund_hours'),
                'deposit_on_cancel'    => \App\Support\PaymentLinks::onCancel($tenant),
                'link_hours'           => (int) AppointmentFlow::rule($tenant, 'payments.link_hours'),
            ],
            'Membresías' => [
                'membership_grace_days' => \App\Support\Memberships::graceDays($tenant),
            ],
            'Lista de espera' => [
                'Encendida'             => \App\Support\Waitlist::enabled($tenant) ? 'Sí' : 'No',
                'A quién avisar'        => \App\Support\Waitlist::mode($tenant) === \App\Support\Waitlist::FIRST ? 'Solo al primero, en orden' : 'A todos los que encajan',
                'Plazo para responder (horas)' => \App\Support\Waitlist::replyHours($tenant),
            ],
            'Grupos de clientes' => [
                'inactive_days'   => (int) AppointmentFlow::rule($tenant, 'crm.inactive_days'),
                'frequent_visits' => (int) AppointmentFlow::rule($tenant, 'crm.frequent_visits'),
                'vip_spend'       => (float) AppointmentFlow::rule($tenant, 'crm.vip_spend'),
            ],
            'Cierre de sesión' => [
                'session_idle_minutes'        => (int) AppointmentFlow::rule($tenant, 'session.idle_minutes'),
                'session_idle_roles'          => DB::table('roles')->where('tenant_id', $tenant->id)->orderBy('name')->get(['id', 'name'])
                    ->map(fn ($role) => $role->name . ': ' . (((array) AppointmentFlow::rule($tenant, 'session.idle_by_role'))[$role->id] ?? 'como la empresa'))->implode(', '),
                'session_portal_idle_minutes' => (int) AppointmentFlow::rule($tenant, 'session.portal_idle_minutes'),
                'mfa_admin'                   => \App\Support\AccountSecurity::adminRule($tenant),
                'lock_attempts'               => \App\Support\AccountSecurity::tenantAttempts($tenant),
            ],
            'Autoayuda' => [
                'help_enabled' => (bool) AppointmentFlow::rule($tenant, 'help.enabled'),
            ],
        ];
    }
}
