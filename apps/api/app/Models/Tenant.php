<?php

namespace App\Models;

use App\Enums\SubscriptionStatus;
use App\Enums\AppointmentStatus;
use App\Support\Inactive;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Tenant extends Model
{
    use HasFactory;

    public const CODE_LENGTH = 8;

    public const WITHOUT_DEMOS = 'sin-negocios-de-ejemplo';

    public const DEFAULT_VOCABULARY = [
        'client'     => 'Cliente',
        'clients'    => 'Clientes',
        'pro'        => 'Profesional',
        'pros'       => 'Profesionales',
        'dependent'  => 'Dependiente',
        'dependents' => 'Dependientes',
    ];

    protected $keyType = 'string';
    public $incrementing = false;

    private ?array $resolvedModules = null;

    protected $fillable = [
        'id',
        'name',
        'slug',
        'code',
        'business_type_id',
        'timezone',
        'status',
        'suspension_reason',
        'modules_off',
        'business_profile',
        'business_profile_synced_at',
        'subdomain',
        'subdomain_changed_at',
    ];

    protected $casts = [
        'modules_off' => 'array',
        'billing' => 'array',
        'business_profile' => 'array',
        'business_profile_synced_at' => 'datetime',
        'subdomain_changed_at' => 'datetime',
        'demo_expires_at' => 'datetime',
    ];

    public const PROFILE_PARTS = ['vocabulary', 'default_rules', 'dependents'];

    protected static function booted(): void
    {
        static::addGlobalScope(self::WITHOUT_DEMOS, function (\Illuminate\Database\Eloquent\Builder $query) {
            $current = \App\Support\Rls::current()['tenant'];
            $query->where(fn ($q) => $q->whereRaw('tenants.status is distinct from ?', [\App\Support\DemoBusinesses::STATUS])->when($current, fn ($q) => $q->orWhere('tenants.id', $current)));
        });

        static::creating(function (Tenant $tenant) {
            if (empty($tenant->code)) {
                $tenant->code = static::generateCode();
            }

            if (empty($tenant->subdomain) && \App\Support\TenantSites::ready()) {
                $tenant->subdomain = \App\Support\TenantSites::suggestFor((string) $tenant->name);
            }

            if ($tenant->business_type_id && is_null($tenant->business_profile)) {
                $tenant->fillBusinessProfile();
            }
        });
    }

    public static function generateCode(): string
    {
        do {
            $code = str_pad((string) random_int(0, 10 ** static::CODE_LENGTH - 1), static::CODE_LENGTH, '0', STR_PAD_LEFT);
        } while (static::where('code', $code)->exists());

        return $code;
    }

    public static function profileFromType(?BusinessType $type): array
    {
        return [
            'vocabulary'    => $type?->vocabulary ?? [],
            'default_rules' => $type?->default_rules ?? [],
            'dependents'    => $type?->dependents ?? [],
        ];
    }

    public static function startingModulesOff(?BusinessType $type): array
    {
        return array_values($type?->modules_off ?? []);
    }

    public function businessProfile(string $part): array
    {
        if (is_array($this->business_profile)) {
            return $this->business_profile[$part] ?? [];
        }

        return static::profileFromType($this->businessType)[$part] ?? [];
    }

    public function fillBusinessProfile(?array $parts = null): static
    {
        $type = $this->business_type_id ? BusinessType::find($this->business_type_id) : null;
        $fresh = static::profileFromType($type);
        $profile = is_array($this->business_profile) ? $this->business_profile : [];

        foreach ($parts ?? static::PROFILE_PARTS as $part) {
            $profile[$part] = $fresh[$part];
        }

        $this->business_profile = $profile;
        $this->business_profile_synced_at = now();
        $this->resolvedModules = null;

        return $this;
    }

    public function outdatedProfileParts(?BusinessType $type = null): array
    {
        $current = static::profileFromType($type ?? $this->businessType);
        $normalize = function (array $value) {
            ksort($value);
            return $value;
        };

        return array_values(array_filter(
            static::PROFILE_PARTS,
            fn ($part) => $normalize($this->businessProfile($part)) != $normalize($current[$part]),
        ));
    }

    public const GENDERED = ['client', 'pro', 'dependent'];

    public static function suggestGender(string $word): string
    {
        $first = mb_strtolower(trim(explode(' ', trim($word))[0] ?? ''));

        if (preg_match('/(ista|iatra|euta|cida)$/u', $first)) {
            return 'm';
        }

        return preg_match('/(a|ión|dad|triz)$/u', $first) ? 'f' : 'm';
    }

    public static function withGenders(array $words, array $genders = []): array
    {
        foreach (static::GENDERED as $key) {
            $gender = $genders["{$key}_gender"] ?? null;
            $words["{$key}_gender"] = in_array($gender, ['m', 'f'], true) ? $gender : static::suggestGender((string) ($words[$key] ?? ''));
        }

        return $words;
    }

    public function vocabulary(): array
    {
        $profile = $this->businessProfile('vocabulary');
        $own = $this->settings?->vocabulary ?? [];
        $words = array_merge(
            static::DEFAULT_VOCABULARY,
            array_intersect_key($profile, static::DEFAULT_VOCABULARY),
            array_intersect_key($own, static::DEFAULT_VOCABULARY),
        );
        $genders = [];

        foreach (static::GENDERED as $key) {
            $field = "{$key}_gender";
            $genders[$field] = $own[$field] ?? (isset($own[$key]) ? null : ($profile[$field] ?? null));
        }

        return static::withGenders($words, $genders);
    }

    public function forgetModules(): void
    {
        $this->resolvedModules = null;
    }

    private function planInUse(): ?SaaSPlan
    {
        if (\App\Support\DemoBusinesses::is($this)) {
            return \App\Support\DemoBusinesses::plan();
        }

        $plan = $this->activeSubscription?->plan ?? \App\Support\Subscriptions::latest($this->id)?->plan;

        return $plan instanceof SaaSPlan ? $plan : null;
    }

    public function granted(): array
    {
        $plan = $this->planInUse();

        return $plan ? array_values(array_diff(array_merge($plan->moduleKeys(), \App\Support\Addons::moduleKeys($this->id)), $this->modules_off ?? [])) : [];
    }

    public function modules(): array
    {
        if ($this->resolvedModules !== null) {
            return $this->resolvedModules;
        }

        if (!$this->planInUse()) {
            return $this->resolvedModules = [];
        }

        $core = SaasModule::coreKeys();
        $optional = array_diff($this->granted(), $this->settings?->modules_off ?? []);

        return $this->resolvedModules = array_values(array_unique(array_merge($core, $optional)));
    }

    public function planLimits(): array
    {
        $subscription = $this->activeSubscription;

        $plan = $subscription instanceof Subscription ? $subscription->plan : null;

        return \App\Support\Addons::extend($this->id, $plan instanceof SaaSPlan ? $plan->limits : null);
    }

    public function zone(): string
    {
        return $this->timezone ?: 'America/Lima';
    }

    public function hasModule(string $key): bool
    {
        return (bool) array_intersect(explode('|', $key), $this->modules());
    }

    public function toggleableModules(): array
    {
        $plan = $this->activeSubscription?->plan;

        if (!$plan) {
            return [];
        }

        return array_values(array_diff(
            $plan->moduleKeys(),
            $this->modules_off ?? [],
            SaasModule::coreKeys(),
        ));
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function usage(): array
    {
        $monthStart = Carbon::now($this->zone())->startOfMonth();
        $monthEnd = $monthStart->copy()->addMonth();

        return [
            'users'              => DB::table('users')->where('tenant_id', $this->id)->where('is_owner', false)->where('status', 'active')->count(),
            'branches'           => DB::table('branches')->where('tenant_id', $this->id)->where('status', 'active')->count(),
            'professionals'      => DB::table('professionals')->where('tenant_id', $this->id)
                ->tap(fn ($q) => Inactive::skip($q, 'status_id'))
                ->count(),
            'appointments_month' => DB::table('appointments')->where('tenant_id', $this->id)->where('starts_at', '>=', $monthStart->toIso8601String())->where('starts_at', '<', $monthEnd->toIso8601String())
                ->where('status', '!=', AppointmentStatus::Cancelled)
                ->count(),
            'whatsapp_month'        => \App\Support\MessageQuota::used($this, 'whatsapp'),
            'campaign_emails_month' => \App\Support\MessageQuota::used($this, 'campaign_email'),
            'sms_month'             => \App\Support\MessageQuota::used($this, 'sms'),
        ];
    }

    public function rules(): array
    {
        return array_merge(
            $this->businessProfile('default_rules'),
            $this->settings?->rules ?? [],
        );
    }

    public function dependents(): array
    {
        $saved = $this->settings?->rules ?? [];
        $overrides = [];

        foreach (['enabled', 'required'] as $field) {
            if (array_key_exists("dependents.{$field}", $saved)) {
                $overrides[$field] = (bool) $saved["dependents.{$field}"];
            }
        }

        $result = array_merge(
            ['enabled' => false, 'kind' => null, 'required' => false],
            $this->businessProfile('dependents'),
            $overrides,
        );

        if (!$result['enabled']) {
            $result['required'] = false;
        }

        return $result;
    }

    public const TEMPLATE_RULE_ALIASES = [
        'loyalty.enabled' => 'loyalty.points_enabled',
    ];

    public function applyTemplateRules(): array
    {
        $template = $this->businessProfile('default_rules');
        $applied = [];

        foreach (self::TEMPLATE_RULE_ALIASES as $from => $to) {
            if (array_key_exists($from, $template) && !array_key_exists($to, $template)) {
                $applied[$to] = $template[$from];
            }
        }

        if ($applied) {
            $settings = $this->settings()->first();

            if ($settings) {
                $settings->rules = array_merge($applied, $settings->rules ?? []);
                $settings->save();
                $this->unsetRelation('settings');
            }
        }

        $hours = $template['reminders.hours_before'] ?? null;

        if (is_numeric($hours) && (int) $hours >= 1 && (int) $hours <= 168) {
            DB::table('message_settings')->insertOrIgnore([
                'id'         => (string) Str::uuid(),
                'tenant_id'  => $this->id,
                'kind'       => 'reminder',
                'enabled'    => true,
                'options'    => json_encode(['hours' => (int) $hours]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $applied['reminders.hours_before'] = (int) $hours;
        }

        return $applied;
    }

    public function installBusinessTemplate(): array
    {
        $installed = ['categories' => 0, 'services' => 0, 'record_templates' => 0];
        $template = $this->businessType?->template ?? [];

        if (empty($template)
            || DB::table('service_categories')->where('tenant_id', $this->id)->exists()
            || DB::table('services')->where('tenant_id', $this->id)->exists()) {
            return $installed;
        }

        $activeStatusId = Status::whereHas('module', fn ($q) => $q->where('name', 'services'))
            ->whereNull('tenant_id')
            ->where('is_default', true)
            ->value('id');

        $inactiveStatusId = Status::whereHas('module', fn ($q) => $q->where('name', 'services'))
            ->whereNull('tenant_id')
            ->where('slug', 'inactive')
            ->value('id');

        $now = now();
        $recordServiceIds = [];
        $serviceIdsByCode = [];
        $recallServiceCodes = [];

        foreach ($template['categories'] ?? [] as $category) {
            $categoryId = (string) Str::uuid();

            DB::table('service_categories')->insert([
                'id'         => $categoryId,
                'tenant_id'  => $this->id,
                'name'       => $category['name'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $installed['categories']++;

            foreach ($category['services'] ?? [] as $service) {
                $serviceId = (string) Str::uuid();

                DB::table('services')->insert([
                    'id'                   => $serviceId,
                    'tenant_id'            => $this->id,
                    'category_id'          => $categoryId,
                    'name'                 => $service['name'],
                    'code'                 => $service['code'] ?? null,
                    'duration_minutes'     => $service['duration_minutes'],
                    'buffer_after_minutes' => $service['buffer_after_minutes'] ?? 0,
                    'price'                => $service['price'] ?? 0,
                    'requires_deposit'     => $service['requires_deposit'] ?? false,
                    'deposit_value'        => (float) ($this->rules()['booking.deposit_percent'] ?? 30),
                    'online_booking'       => $service['online_booking'] ?? true,
                    'is_virtual'           => $service['is_virtual'] ?? false,
                    'kind'                 => $service['kind'] ?? Service::KIND_INDIVIDUAL,
                    'capacity'             => $service['capacity'] ?? 1,
                    'recall_label'         => $service['recall']['label'] ?? null,
                    'recall_days'          => $service['recall']['days'] ?? null,
                    'status_id'            => ($service['active'] ?? true) === false && $inactiveStatusId ? $inactiveStatusId : $activeStatusId,
                    'created_at'           => $now,
                    'updated_at'           => $now,
                ]);
                $installed['services']++;

                if (!empty($service['code'])) {
                    $serviceIdsByCode[$service['code']] = $serviceId;
                }

                if (!empty($service['recall']['service_code'])) {
                    $recallServiceCodes[$serviceId] = $service['recall']['service_code'];
                }

                if (!empty($service['uses_record'])) {
                    $recordServiceIds[] = $serviceId;
                }
            }
        }

        foreach ($recallServiceCodes as $serviceId => $code) {
            if (isset($serviceIdsByCode[$code])) {
                DB::table('services')->where('id', $serviceId)->update(['recall_service_id' => $serviceIdsByCode[$code]]);
            }
        }

        $record = $template['record_template'] ?? null;

        if ($record) {
            $recordTemplateId = (string) Str::uuid();

            DB::table('record_templates')->insert([
                'id'              => $recordTemplateId,
                'tenant_id'       => $this->id,
                'name'            => $record['name'],
                'fields'          => json_encode($record['fields'] ?? [], JSON_UNESCAPED_UNICODE),
                'consent_text'    => $record['consent_text'] ?? null,
                'require_consent' => $record['require_consent'] ?? false,
                'is_default'      => true,
                'created_at'      => $now,
                'updated_at'      => $now,
            ]);
            $installed['record_templates']++;

            foreach ($recordServiceIds as $serviceId) {
                DB::table('record_template_services')->insert([
                    'tenant_id'          => $this->id,
                    'record_template_id' => $recordTemplateId,
                    'service_id'         => $serviceId,
                ]);
            }
        }

        return $installed;
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function subscription()
    {
        return $this->hasOne(Subscription::class);
    }

    public function activeSubscription(): HasOne
    {
        return $this->hasOne(Subscription::class)
            ->whereIn('status', [SubscriptionStatus::Active, SubscriptionStatus::Trialing])
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhereRaw(\App\Support\Subscriptions::graceSql()))
            ->latest('starts_at');
    }

    public function company()
    {
        return $this->hasOne(Company::class, 'tenant_id');
    }

    public function businessType(): BelongsTo
    {
        return $this->belongsTo(BusinessType::class, 'business_type_id');
    }

    public function settings(): HasOne
    {
        return $this->hasOne(TenantSetting::class, 'tenant_id');
    }

    public function allowsCustomerSignup(): bool
    {
        $settings = $this->settings;

        return !$settings instanceof TenantSetting || $settings->allow_customer_signup !== false;
    }
}
