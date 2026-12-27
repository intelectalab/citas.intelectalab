<?php

namespace App\Support;

use App\Models\Subscription;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WebLeads
{
    public const STAGES = [
        'new'       => 'Nuevo',
        'contacted' => 'Contactado',
        'demo'      => 'Demostración',
        'trial'     => 'En prueba',
        'paid'      => 'Pagó',
        'lost'      => 'Perdido',
    ];

    public const SOURCES = [
        'registro' => 'Registro en la web',
        'contacto' => 'Formulario «Te llamamos»',
        'manual'   => 'Agregado a mano',
        'chatbot'  => 'Chat del sitio',
        'demo'     => 'Página de demostración',
        'whatsapp' => 'WhatsApp',
    ];

    public const HEARD_FROM = [
        'google'    => 'Buscando en Google',
        'facebook'  => 'Facebook o Instagram',
        'tiktok'    => 'TikTok',
        'youtube'   => 'YouTube',
        'referido'  => 'Me lo recomendaron',
        'evento'    => 'En una feria o evento',
        'blog'      => 'Leyendo el blog',
        'otro'      => 'Otro',
    ];

    public const PAGES = ['home', 'pricing', 'business', 'blog', 'post', 'legal', 'signup', 'demo'];

    public static function cleanUtm(mixed $utm): array
    {
        $out = [];

        foreach (['source', 'medium', 'campaign', 'term', 'content'] as $key) {
            $value = is_array($utm) ? ($utm[$key] ?? $utm["utm_{$key}"] ?? null) : null;

            if (is_string($value) && trim($value) !== '') {
                $out[$key] = mb_substr(trim(strip_tags($value)), 0, 80);
            }
        }

        if (is_array($utm) && is_string($utm['post'] ?? null) && preg_match('/^[a-z0-9-]{1,90}$/', $utm['post'])) {
            $out['post'] = $utm['post'];
        }

        return $out;
    }

    public static function sourceOf(?string $utmSource, ?string $referrer, ?string $host = null): string
    {
        if ($utmSource) {
            return mb_substr(Str::slug($utmSource), 0, 40) ?: 'directo';
        }

        $domain = $referrer ? parse_url($referrer, PHP_URL_HOST) : null;

        if (!$domain || ($host && str_ends_with($domain, $host))) {
            return 'directo';
        }

        $domain = preg_replace('/^(www\.|m\.|l\.|lm\.)/', '', strtolower($domain));

        foreach (['google' => 'google', 'bing' => 'bing', 'facebook' => 'facebook', 'instagram' => 'instagram', 'tiktok' => 'tiktok', 'youtube' => 'youtube', 'linkedin' => 'linkedin', 'whatsapp' => 'whatsapp', 't.co' => 'x', 'twitter' => 'x'] as $needle => $name) {
            if (str_contains($domain, $needle)) {
                return $name;
            }
        }

        return mb_substr($domain, 0, 40);
    }

    public static function recordVisit(string $page, string $source, ?string $businessType = null): void
    {
        if (!in_array($page, self::PAGES, true)) {
            return;
        }

        DB::statement(
            'INSERT INTO web_visits (day, page, source, business_type, visits) VALUES (?, ?, ?, ?, 1)
             ON CONFLICT (day, page, source, business_type) DO UPDATE SET visits = web_visits.visits + 1',
            [Carbon::now('America/Lima')->toDateString(), $page, mb_substr($source, 0, 40), mb_substr((string) $businessType, 0, 50)]
        );
    }

    public static function create(array $values, ?object $user = null): string
    {
        return Rls::bypass(function () use ($values, $user) {
            $id = (string) Str::uuid();
            DB::table('web_leads')->insert([
                'id'            => $id,
                'tenant_id'     => $values['tenant_id'] ?? null,
                'name'          => mb_substr($values['name'], 0, 150),
                'email'         => isset($values['email']) ? mb_strtolower(trim($values['email'])) : null,
                'phone'         => $values['phone'] ?? null,
                'business'      => $values['business'] ?? null,
                'business_type' => $values['business_type'] ?? null,
                'professionals' => $values['professionals'] ?? null,
                'source'        => $values['source'],
                'utm'           => json_encode(self::cleanUtm($values['utm'] ?? [])),
                'stage'         => $values['stage'] ?? 'new',
                'coupon'        => $values['coupon'] ?? null,
                'trial_at'      => $values['trial_at'] ?? null,
                'owner_id'      => $values['owner_id'] ?? null,
                'plan_id'       => $values['plan_id'] ?? null,
                'monthly_value' => $values['monthly_value'] ?? (isset($values['plan_id']) ? DB::table('saas_plans')->where('id', $values['plan_id'])->value('price_monthly') : null),
                'demo_preferred_on'   => $values['demo_preferred_on'] ?? null,
                'demo_preferred_slot' => $values['demo_preferred_slot'] ?? null,
                'stage_since'   => now(),
                'created_at'    => now(),
                'updated_at'    => now(),
            ] + (!empty($values['heard_from']) ? ['heard_from' => $values['heard_from']] : []));
            self::event($id, 'stage', null, $values['stage'] ?? 'new', $values['note'] ?? null, $user);

            return $id;
        });
    }

    public static function event(string $leadId, string $kind, ?string $from, ?string $to, ?string $body, ?object $user = null, array $meta = []): void
    {
        DB::table('web_lead_events')->insert([
            'id'         => (string) Str::uuid(),
            'lead_id'    => $leadId,
            'kind'       => $kind,
            'from_stage' => $from,
            'to_stage'   => $to,
            'body'       => $body,
            'user_id'    => $user?->id,
            'user_name'  => $user ? Person::name($user) : null,
            'meta'       => json_encode((object) $meta),
            'created_at' => now()->format('Y-m-d H:i:s.uP'),
        ]);
    }

    public static function moves(object $lead): array
    {
        if ($lead->paid_at || $lead->stage === 'paid') {
            return [];
        }

        if ($lead->stage === 'trial') {
            return ['lost'];
        }

        if ($lead->tenant_id) {
            return $lead->stage === 'lost' && $lead->trial_at ? ['trial'] : array_values(array_diff(['lost'], [$lead->stage]));
        }

        return array_values(array_diff(['new', 'contacted', 'demo', 'lost'], [$lead->stage]));
    }

    public static function askedAgain(array $values): bool
    {
        return Rls::bypass(function () use ($values) {
            $lead = self::byPhone($values['phone'], LeadCrm::OPEN);

            if (!$lead) {
                return false;
            }

            DB::table('web_leads')->where('id', $lead->id)->update([
                'email'         => $lead->email ?: (isset($values['email']) ? mb_strtolower(trim($values['email'])) : null),
                'business'      => $lead->business ?: ($values['business'] ?? null),
                'business_type' => $lead->business_type ?: ($values['business_type'] ?? null),
                'professionals' => $lead->professionals ?: ($values['professionals'] ?? null),
                'updated_at'    => now(),
            ]);
            self::event($lead->id, 'note', null, null, 'Volvió a pedir que lo llamen desde el sitio web.');

            return true;
        });
    }

    public static function phoneKey(?string $phone): string
    {
        $digits = WhatsApp::phone($phone);

        return strlen($digits) === 11 && str_starts_with($digits, '51') ? substr($digits, 2) : $digits;
    }

    public static function byPhone(?string $phone, array $stages): ?object
    {
        $key = self::phoneKey($phone);

        if (strlen($key) < 8) {
            return null;
        }

        return DB::table('web_leads')->whereIn('stage', $stages)
            ->whereRaw("regexp_replace(coalesce(phone, ''), '\\D', '', 'g') in (?, ?)", [$key, strlen($key) === 9 ? "51{$key}" : $key])
            ->orderByDesc('created_at')->first();
    }

    private static function forSignup(string $email, ?string $phone, ?string $leadId): ?object
    {
        $stages = ['new', 'contacted', 'demo', 'lost'];
        $open = fn () => DB::table('web_leads')->whereNull('tenant_id')->whereIn('stage', $stages);
        $byPhone = self::byPhone($phone, $stages);

        return ($leadId ? $open()->where('id', $leadId)->first() : null)
            ?? $open()->where('email', $email)->orderByDesc('created_at')->first()
            ?? ($byPhone && !$byPhone->tenant_id ? $byPhone : null);
    }

    public static function fromSignup(Tenant $tenant, array $values): void
    {
        try {
            Rls::bypass(function () use ($tenant, $values) {
                $email = mb_strtolower(trim($values['email']));
                $existing = self::forSignup($email, $values['phone'] ?? null, $values['lead_id'] ?? null);
                $plan = !empty($values['plan_id']) ? DB::table('saas_plans')->where('id', $values['plan_id'])->first(['id', 'price_monthly', 'price_yearly']) : null;
                $monthly = $plan ? round(($values['cycle'] ?? 'monthly') === 'yearly' ? (float) $plan->price_yearly / 12 : (float) $plan->price_monthly, 2) : null;
                $businessType = $tenant->business_type_id ? DB::table('business_types')->where('id', $tenant->business_type_id)->value('slug') : null;

                if ($existing) {
                    DB::table('web_leads')->where('id', $existing->id)->update([
                        'tenant_id'     => $tenant->id,
                        'stage'         => 'trial',
                        'trial_at'      => now(),
                        'business'      => $existing->business ?: $tenant->name,
                        'business_type' => $existing->business_type ?: $businessType,
                        'coupon'        => $values['coupon'] ?? $existing->coupon,
                        'email'         => $existing->email ?: $email,
                        'phone'         => $existing->phone ?: ($values['phone'] ?? null),
                        'plan_id'       => $plan->id ?? $existing->plan_id,
                        'monthly_value' => $monthly ?? $existing->monthly_value,
                        'lost_reason'   => null,
                        'stage_since'   => now(),
                        'updated_at'    => now(),
                    ] + (!empty($values['heard_from']) ? ['heard_from' => $values['heard_from']] : []));
                    self::event($existing->id, 'stage', $existing->stage, 'trial', 'Se registró en la web y empezó su prueba.' . ($existing->email && $existing->email !== $email ? " Usó otro correo: {$email}." : ''));
                    LeadTasks::closeSystem($existing->id, [LeadTasks::CONFIRM_DEMO, LeadTasks::SET_DEMO, LeadTasks::DO_DEMO, LeadTasks::COME_BACK, LeadTasks::ASK_PROPOSAL]);

                    return;
                }

                self::create([
                    'tenant_id'     => $tenant->id,
                    'name'          => $values['name'],
                    'email'         => $email,
                    'phone'         => $values['phone'] ?? null,
                    'business'      => $tenant->name,
                    'business_type' => $businessType,
                    'source'        => 'registro',
                    'utm'           => $values['utm'] ?? [],
                    'stage'         => 'trial',
                    'coupon'        => $values['coupon'] ?? null,
                    'trial_at'      => now(),
                    'note'          => 'Se registró en la web y empezó su prueba.',
                    'heard_from'    => $values['heard_from'] ?? null,
                    'plan_id'       => $plan->id ?? null,
                    'monthly_value' => $monthly,
                ]);
            });
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function onPaid(Subscription $subscription): void
    {
        try {
            Rls::bypass(function () use ($subscription) {
                $leads = DB::table('web_leads')->where('tenant_id', $subscription->tenant_id)->whereNull('paid_at')->get(['id', 'stage']);
                $current = $leads->isEmpty() ? null : Subscriptions::latest($subscription->tenant_id);
                $value = Subscriptions::mrr($current);

                foreach ($leads as $lead) {
                    DB::table('web_leads')->where('id', $lead->id)->update(['stage' => 'paid', 'paid_at' => now(), 'stage_since' => now(), 'lost_reason' => null, 'updated_at' => now()] + ($value > 0 ? ['monthly_value' => $value, 'plan_id' => $current?->plan_id] : []));
                    self::event($lead->id, 'stage', $lead->stage, 'paid', 'Pagó su primer periodo.');
                }
            });
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function range(?string $from, ?string $to): array
    {
        $zone = 'America/Lima';
        $end = $to ? Carbon::parse($to, $zone)->endOfDay() : Carbon::now($zone)->endOfDay();
        $start = $from ? Carbon::parse($from, $zone)->startOfDay() : $end->copy()->subDays(29)->startOfDay();

        return [$start, $end];
    }

    public static function funnel(?string $from, ?string $to): array
    {
        [$start, $end] = self::range($from, $to);
        $leads = DB::table('web_leads')->whereBetween('created_at', [$start->copy()->utc(), $end->copy()->utc()])->get(['source', 'business_type', 'trial_at', 'paid_at', 'stage']);
        $visits = DB::table('web_visits')->whereBetween('day', [$start->toDateString(), $end->toDateString()]);
        $visitTotal = (int) (clone $visits)->sum('visits');
        $names = DB::table('business_types')->pluck('name', 'slug');

        $rate = fn (int $part, int $whole) => $whole > 0 ? round($part * 100 / $whole, 1) : null;
        $group = function (string $key, callable $label) use ($leads, $rate) {
            return $leads->groupBy(fn ($lead) => $lead->{$key} ?: '')->map(function ($rows, $value) use ($label, $rate) {
                $count = $rows->count();
                $trials = $rows->whereNotNull('trial_at')->count();
                $paid = $rows->whereNotNull('paid_at')->count();

                return ['key' => $value, 'label' => $label($value), 'leads' => $count, 'trials' => $trials, 'paid' => $paid, 'trial_rate' => $rate($trials, $count), 'paid_rate' => $rate($paid, $count)];
            })->sortByDesc('leads')->values();
        };

        $leadCount = $leads->count();
        $trialCount = $leads->whereNotNull('trial_at')->count();
        $paidCount = $leads->whereNotNull('paid_at')->count();

        return [
            'from'   => $start->toDateString(),
            'to'     => $end->toDateString(),
            'steps'  => [
                ['key' => 'visits', 'label' => 'Visitas', 'value' => $visitTotal, 'rate' => null],
                ['key' => 'leads', 'label' => 'Interesados', 'value' => $leadCount, 'rate' => $rate($leadCount, $visitTotal)],
                ['key' => 'trials', 'label' => 'Pruebas', 'value' => $trialCount, 'rate' => $rate($trialCount, $leadCount)],
                ['key' => 'paid', 'label' => 'Pagaron', 'value' => $paidCount, 'rate' => $rate($paidCount, $trialCount)],
            ],
            'lost'   => $leads->where('stage', 'lost')->count(),
            'by_source' => $group('source', fn ($value) => self::SOURCES[$value] ?? ($value ?: 'Sin fuente')),
            'by_business_type' => $group('business_type', fn ($value) => $names[$value] ?? 'Sin rubro'),
            'visits_by_source' => (clone $visits)->selectRaw('source, sum(visits) as visits')->groupBy('source')->orderByDesc('visits')->limit(12)->get()->map(fn ($row) => ['source' => $row->source, 'visits' => (int) $row->visits])->values(),
            'visits_by_page' => (clone $visits)->selectRaw('page, sum(visits) as visits')->groupBy('page')->orderByDesc('visits')->get()->map(fn ($row) => ['page' => $row->page, 'visits' => (int) $row->visits])->values(),
        ];
    }

    public static function present(object $lead, array $names = []): array
    {
        $utm = is_string($lead->utm) ? json_decode($lead->utm, true) : (array) $lead->utm;

        return [
            'id'                  => $lead->id,
            'name'                => $lead->name,
            'email'               => $lead->email,
            'phone'               => $lead->phone,
            'business'            => $lead->business,
            'business_type'       => $lead->business_type,
            'business_type_name'  => $lead->business_type ? ($names[$lead->business_type] ?? $lead->business_type) : null,
            'professionals'       => $lead->professionals,
            'source'              => $lead->source,
            'source_label'        => self::SOURCES[$lead->source] ?? $lead->source,
            'utm'                 => $utm ?: [],
            'stage'               => $lead->stage,
            'stage_label'         => self::STAGES[$lead->stage] ?? $lead->stage,
            'coupon'              => $lead->coupon,
            'heard_from_label'    => isset($lead->heard_from) && $lead->heard_from ? (self::HEARD_FROM[$lead->heard_from] ?? $lead->heard_from) : null,
            'lost_reason'         => $lead->lost_reason,
            'tenant_id'           => $lead->tenant_id,
            'tenant_name'         => $lead->tenant_name ?? null,
            'trial_at'            => $lead->trial_at,
            'paid_at'             => $lead->paid_at,
            'created_at'          => $lead->created_at,
        ];
    }
}
