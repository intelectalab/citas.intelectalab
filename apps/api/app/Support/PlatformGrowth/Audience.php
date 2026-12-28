<?php

namespace App\Support\PlatformGrowth;

use App\Models\SaaSPlan;
use App\Models\SaasModule;
use App\Support\EmailBounces;
use App\Support\LeadCrm;
use App\Support\PlatformInbox\Consents;
use App\Support\Subscriptions;
use App\Support\TenantHealth;
use App\Support\WebLeads;
use App\Support\WhatsApp;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Audience
{
    public const GROUPS = [
        'trial'  => ['label' => 'Negocios en prueba', 'about' => 'tenant'],
        'active' => ['label' => 'Negocios activos', 'about' => 'tenant'],
        'idle'   => ['label' => 'Negocios que no entran hace 7 días o más', 'about' => 'tenant'],
        'leads'  => ['label' => 'Interesados abiertos', 'about' => 'lead'],
    ];

    public const IDLE_DAYS = 7;

    public const MAX_CONDITIONS = 5;

    public const RECENT_DAYS = [7, 15, 30, 60];

    private const NUMBER = ['gte' => 'es o pasa de', 'lte' => 'es como máximo'];

    private const CHOICE = ['is' => 'es', 'is_not' => 'no es'];

    public const UNUSED = [
        'marketing' => 'marketing_campaigns', 'automations' => 'automation_rules', 'packages' => 'customer_packages', 'memberships' => 'memberships', 'loyalty' => 'gift_cards',
        'quotes' => 'quotes', 'inventory' => 'products', 'surveys' => 'surveys', 'classes' => 'class_sessions', 'records' => 'care_records',
    ];

    public static function fields(): array
    {
        $options = fn (iterable $list) => collect($list)->map(fn ($label, $value) => ['key' => (string) $value, 'label' => $label])->values()->all();
        $ops = fn (array $list) => collect($list)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values()->all();
        $types = $options(DB::table('business_types')->orderBy('name')->pluck('name', 'slug'));
        $field = fn (string $key, string $label, string $about, string $kind, array $choices = [], ?string $unit = null) => [
            'key' => $key, 'label' => $label, 'about' => $about, 'kind' => $kind, 'ops' => $ops($kind === 'number' ? self::NUMBER : self::CHOICE), 'options' => $choices, 'unit' => $unit,
        ];

        return [
            $field('stage', 'Etapa', 'lead', 'choice', $options(array_diff_key(WebLeads::STAGES, ['trial' => 1, 'paid' => 1]))),
            $field('lead_type', 'Rubro', 'lead', 'choice', $types),
            $field('age_days', 'Días desde que llegó', 'lead', 'number', unit: 'días'),
            $field('days_away', 'Días sin entrar', 'tenant', 'number', unit: 'días'),
            $field('tenant_type', 'Rubro', 'tenant', 'choice', $types),
            $field('plan', 'Plan', 'tenant', 'choice', $options(SaaSPlan::orderBy('presentation_order')->pluck('name', 'id'))),
            $field('cycle', 'Forma de pago', 'tenant', 'choice', $options(['monthly' => 'Pago mensual', 'yearly' => 'Pago anual'])),
            $field('risk', 'Riesgo de irse', 'tenant', 'choice', $options(['high' => 'Alto', 'medium' => 'Medio', 'low' => 'Bajo'])),
            $field('trial_left', 'Días de prueba que le quedan', 'tenant', 'number', unit: 'días'),
            $field('unused', 'Módulo que tiene y no usa', 'tenant', 'choice', $options(SaasModule::whereIn('key', array_keys(self::UNUSED))->orderBy('name')->pluck('name', 'key'))),
        ];
    }

    public static function conditions(array $list, string $about, string $path = 'conditions', int $max = self::MAX_CONDITIONS): array
    {
        $fields = collect(self::fields())->where('about', $about)->keyBy('key');

        if (count($list) > $max) {
            throw ValidationException::withMessages([$path => "Puedes poner hasta {$max} condiciones."]);
        }

        return array_map(function ($one, $i) use ($fields, $path) {
            $field = $fields->get(is_array($one) ? (string) ($one['field'] ?? '') : '');
            $value = is_array($one) ? ($one['value'] ?? null) : null;
            $op = is_array($one) ? ($one['op'] ?? null) : null;
            $ok = $field && in_array($op, array_column($field['ops'], 'key'), true)
                && ($field['kind'] === 'number' ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3650]]) !== false : in_array((string) $value, array_column($field['options'], 'key'), true));

            if (!$ok) {
                throw ValidationException::withMessages(["{$path}.{$i}" => 'Completa esta condición con una opción de la lista.']);
            }

            return ['field' => $field['key'], 'op' => $op, 'value' => $field['kind'] === 'number' ? (int) $value : (string) $value];
        }, array_values($list), array_keys(array_values($list)));
    }

    private static function leads(?array $ids = null): Collection
    {
        return DB::table('web_leads')->when($ids !== null, fn ($q) => $q->whereIn('id', $ids), fn ($q) => $q->whereNull('tenant_id')->whereIn('stage', ['new', 'contacted', 'demo']))
            ->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (object $lead): object => (object) [
                'key' => "lead:{$lead->id}", 'type' => 'lead', 'id' => $lead->id, 'lead_id' => $lead->id, 'tenant_ref' => $lead->tenant_id,
                'name' => $lead->name, 'first_name' => strtok(trim($lead->name), ' ') ?: $lead->name, 'business' => $lead->business, 'email' => Consents::address('email', $lead->email), 'phone' => WhatsApp::phone($lead->phone),
                'plan' => null, 'ends_at' => null, 'demo_at' => $lead->demo_at, 'user_id' => null,
                'facts' => ['stage' => $lead->stage, 'lead_type' => $lead->business_type, 'age_days' => (int) Carbon::parse($lead->created_at)->diffInDays(now(), true)],
            ]);
    }

    public static function tenants(?array $ids = null): Collection
    {
        $tenants = DB::table('tenants')->whereNull('deleted_at')->where('is_demo', false)->when($ids !== null, fn ($q) => $q->whereIn('id', $ids), fn ($q) => $q->where('status', 'active'))->orderBy('created_at')->orderBy('id')->get(['id', 'name', 'business_type_id']);
        $ids = $tenants->pluck('id')->all();
        $owners = DB::table('users')->whereIn('tenant_id', $ids)->where('status', 'active')
            ->where(fn ($q) => $q->where('is_owner', true)->orWhereExists(fn ($w) => $w->selectRaw('1')->from('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')->whereColumn('ur.user_id', 'users.id')->whereIn('r.slug', ['owner', 'admin'])))
            ->orderByDesc('is_owner')->orderBy('created_at')->get(['id', 'tenant_id', 'first_name', 'last_name', 'email', 'phone'])->unique('tenant_id')->keyBy('tenant_id');
        $away = DB::table('users')->whereIn('tenant_id', $ids)->groupBy('tenant_id')->selectRaw('tenant_id, max(last_login_at) AS at')->pluck('at', 'tenant_id');
        $types = DB::table('business_types')->pluck('slug', 'id');
        $leads = DB::table('web_leads')->whereIn('tenant_id', $ids)->pluck('id', 'tenant_id');

        return $tenants->filter(fn ($tenant) => isset($owners[$tenant->id]))->map(function (object $tenant) use ($owners, $away, $types, $leads): object {
            $owner = $owners[$tenant->id];
            $subscription = Subscriptions::latest($tenant->id);
            $state = Subscriptions::state($tenant->id);
            $end = $subscription ? Subscriptions::endOf($subscription) : null;

            return (object) [
                'key' => "tenant:{$tenant->id}", 'type' => 'tenant', 'id' => $tenant->id, 'lead_id' => $leads[$tenant->id] ?? null, 'tenant_ref' => $tenant->id,
                'name' => trim($owner->first_name . ' ' . $owner->last_name), 'first_name' => $owner->first_name, 'business' => $tenant->name, 'email' => Consents::address('email', $owner->email), 'phone' => WhatsApp::phone($owner->phone),
                'plan' => $subscription?->plan?->getAttribute('name'), 'ends_at' => $end?->toIso8601String(), 'demo_at' => null, 'user_id' => $owner->id,
                'facts' => [
                    'state' => $state['state'], 'days_away' => ($away[$tenant->id] ?? null) ? (int) floor(Carbon::parse($away[$tenant->id])->diffInDays(now(), true)) : null,
                    'tenant_type' => $types[$tenant->business_type_id] ?? null, 'plan' => $subscription?->plan_id, 'cycle' => $subscription ? (string) $subscription->getRawOriginal('billing_cycle') : null,
                    'trial_left' => $state['state'] === 'trial' && $end ? max(0, (int) ceil(now()->diffInSeconds($end, false) / 86400)) : null,
                ],
            ];
        })->values();
    }

    public static function subject(string $type, string $id): ?object
    {
        return ($type === 'lead' ? self::leads([$id]) : self::tenants([$id]))->first();
    }

    public static function meets(object $person, array $condition, ?array $risk = null): bool
    {
        $value = match ($condition['field']) {
            'risk'   => ($risk ?? self::risks())[$person->id] ?? null,
            'unused' => self::unused($person->id, (string) $condition['value']) ? (string) $condition['value'] : null,
            default  => $person->facts[$condition['field']] ?? null,
        };

        return match ($condition['op']) {
            'gte'    => $value !== null && $value >= (int) $condition['value'],
            'lte'    => $value !== null && $value <= (int) $condition['value'],
            'is_not' => $condition['field'] === 'unused' ? $value === null : (string) $value !== (string) $condition['value'],
            default  => $value !== null && (string) $value === (string) $condition['value'],
        };
    }

    private static function risks(): array
    {
        return collect(TenantHealth::report()['rows'])->pluck('level', 'id')->all();
    }

    private static function unused(string $tenantId, string $module): bool
    {
        $tenant = \App\Models\Tenant::with('settings')->find($tenantId);

        return $tenant && isset(self::UNUSED[$module]) && $tenant->hasModule($module) && !DB::table(self::UNUSED[$module])->where('tenant_id', $tenantId)
            ->when($module === 'automations', fn ($q) => $q->where('is_active', true))->exists();
    }

    public static function people(string $group, array $conditions = []): Collection
    {
        $about = self::GROUPS[$group]['about'] ?? null;

        if (!$about) {
            return collect();
        }

        $people = $about === 'lead' ? self::leads() : self::tenants()->filter(fn ($one) => match ($group) {
            'trial' => $one->facts['state'] === 'trial',
            'idle'  => in_array($one->facts['state'], ['trial', 'active', 'grace'], true) && ($one->facts['days_away'] ?? self::IDLE_DAYS) >= self::IDLE_DAYS,
            default => in_array($one->facts['state'], ['active', 'grace'], true),
        });
        $risk = in_array('risk', array_column($conditions, 'field'), true) ? self::risks() : null;

        return $people->filter(fn ($one) => !array_filter($conditions, fn ($condition) => !self::meets($one, $condition, $risk)))->values();
    }

    public static function split(Collection $people, string $channel, int $recentDays): array
    {
        $address = fn (object $one) => $channel === 'whatsapp' ? $one->phone : $one->email;
        $granted = Consents::map($channel, $people->map($address)->all());
        $recent = DB::table('platform_messages')->where('direction', 'out')->where('category', 'marketing')->whereIn('status', ['queued', 'sent', 'simulated', 'delivered', 'read'])
            ->whereRaw('coalesce(sent_at, scheduled_at, created_at) >= ?', [now()->subDays($recentDays)->toIso8601String()])->get(['channel', 'to_address', 'lead_id', 'tenant_ref']);
        $written = $recent->flatMap(fn ($m) => array_filter([$m->to_address, $m->lead_id, $m->tenant_ref]))->flip();
        $seen = [];
        $eligible = [];
        $skipped = [];

        foreach ($people as $one) {
            $to = $address($one);
            $why = match (true) {
                $to === ''                                                                => $channel === 'whatsapp' ? 'No tiene un celular que sirva para WhatsApp.' : 'No tiene correo.',
                $channel === 'email' && !filter_var($to, FILTER_VALIDATE_EMAIL)           => 'Su correo está mal escrito.',
                isset($seen[$to])                                                         => 'Está repetido: ya se le escribe a esa misma dirección.',
                !isset($granted[$to])                                                     => Consents::NO_PERMISSION[$channel],
                $channel === 'email' && EmailBounces::suppressed(null, $to)               => 'Su correo rebota: no le llegan los mensajes.',
                isset($written[$to]) || isset($written[$one->lead_id ?? '-']) || isset($written[$one->tenant_ref ?? '-']) => "Ya recibió una promoción en los últimos {$recentDays} días.",
                default                                                                   => null,
            };
            $seen[$to] = true;
            $why === null ? $eligible[] = $one : $skipped[] = [$one, $why];
        }

        return ['eligible' => $eligible, 'skipped' => $skipped];
    }

    public static function zone(): string
    {
        return LeadCrm::ZONE;
    }
}
