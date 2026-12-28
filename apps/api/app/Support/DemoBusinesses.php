<?php

namespace App\Support;

use App\Models\Appointment;
use App\Models\Branch;
use App\Models\BusinessType;
use App\Models\Company;
use App\Models\Customer;
use App\Models\PlatformSetting;
use App\Models\Professional;
use App\Models\Role;
use App\Models\SaaSPlan;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final class DemoBusinesses
{
    public const STATUS = 'demo';

    public const SETTING = 'growth.demos';

    public const PREFIX = 'ejemplo--';

    public const LABEL = 'Negocio de ejemplo';

    public const ROLE = 'visita-de-ejemplo';

    public const TOKEN = 'panel-de-ejemplo';

    public const BLOCKED = 'Es un negocio de ejemplo: esta parte está apagada.';

    public const DEFAULTS = [
        'page'        => false,
        'panel'       => false,
        'minutes'     => 30,
        'max_open'    => 25,
        'per_hour'    => 3,
        'max_changes' => 80,
        'reviewed_at' => null,
        'reviewed_by' => null,
    ];

    public const PERMISSIONS = [
        'agenda.view', 'agenda.create', 'agenda.edit', 'agenda.confirm', 'agenda.checkin', 'agenda.start', 'agenda.complete', 'agenda.noshow', 'agenda.cancel',
        'customers.view', 'customers.create', 'customers.edit', 'services.view', 'professionals.view', 'schedules.view', 'packages.view', 'branches.view', 'holidays.view', 'blocks.view',
    ];

    private const TEAM = [
        ['Valeria Campos', 'Le gusta escuchar primero y explicar cada paso.'],
        ['Diego Salas', 'Puntual y detallista con cada atención.'],
    ];

    private static array $known = [];

    private static int $rehearsing = 0;

    private static ?SaaSPlan $plan = null;

    public static function settings(): array
    {
        $stored = PlatformSetting::value(self::SETTING);

        return array_merge(self::DEFAULTS, is_array($stored) ? array_intersect_key($stored, self::DEFAULTS) : []);
    }

    public static function save(array $values): array
    {
        PlatformSetting::put([self::SETTING => array_merge(self::settings(), array_intersect_key($values, self::DEFAULTS))]);

        return self::settings();
    }

    public static function is(Tenant|string|null $tenant): bool
    {
        if ($tenant === null || $tenant === '') {
            return false;
        }

        if ($tenant instanceof Tenant) {
            return $tenant->status === self::STATUS;
        }

        return self::$known[$tenant] ??= Str::isUuid($tenant) && DB::table('tenants')->where('id', $tenant)->where('status', self::STATUS)->exists();
    }

    public static function current(): bool
    {
        return self::$rehearsing > 0 || self::is(Rls::current()['tenant']);
    }

    public static function rehearsing(): bool
    {
        return self::$rehearsing > 0;
    }

    public static function rehearse(callable $callback): mixed
    {
        self::$rehearsing++;
        DB::beginTransaction();

        try {
            return $callback();
        } finally {
            DB::rollBack();
            self::$rehearsing--;
        }
    }

    public static function forget(): void
    {
        self::$known = [];
        self::$rehearsing = 0;
        self::$plan = null;
    }

    public static function plan(): ?SaaSPlan
    {
        return self::$plan ??= SaaSPlan::where('status', 'active')->get()->sortByDesc(fn (SaaSPlan $plan) => count($plan->moduleKeys()))->first();
    }

    public static function slugFor(string $type): string
    {
        return self::PREFIX . Str::slug($type);
    }

    public static function visible(string $slug): ?Tenant
    {
        if (!str_starts_with($slug, self::PREFIX) || !self::settings()['page']) {
            return null;
        }

        return self::query()->with(['settings', 'businessType'])->where('slug', $slug)->whereNull('demo_expires_at')->first();
    }

    public static function query()
    {
        return Tenant::withoutGlobalScope(Tenant::WITHOUT_DEMOS)->where('status', self::STATUS);
    }

    public static function types(): \Illuminate\Support\Collection
    {
        return BusinessType::where('status', 'active')->where('slug', '!=', RubroPalette::NEUTRAL)->orderBy('sort_order')->get();
    }

    public static function listed(): array
    {
        if (!self::settings()['page']) {
            return [];
        }

        $types = self::types()->keyBy('id');

        return self::query()->whereNull('demo_expires_at')->get(['id', 'name', 'slug', 'business_type_id'])
            ->filter(fn (Tenant $tenant) => $types->has($tenant->business_type_id))
            ->map(fn (Tenant $tenant) => ['rubro' => $types[$tenant->business_type_id]->slug, 'name' => $tenant->name, 'path' => '/reservar/' . $tenant->slug])
            ->sortBy('rubro')->values()->all();
    }

    public static function publicPayload(): array
    {
        $settings = self::settings();

        $panel = $settings['page'] && self::panelOn();

        return ['businesses' => self::listed(), 'panel' => $panel, 'minutes' => (int) $settings['minutes'], 'captcha_site_key' => $panel ? Captcha::siteKey('signup') : null];
    }

    public static function panelOn(): bool
    {
        $settings = self::settings();

        return $settings['panel'] && $settings['reviewed_at'] !== null && Captcha::on('signup');
    }

    public static function rebuild(?string $only = null): array
    {
        $built = [];
        $types = self::types()->when($only, fn ($all) => $all->where('slug', $only));

        foreach ($types as $type) {
            DB::transaction(function () use ($type) {
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['demo:' . $type->slug]);
                $previous = self::query()->where('slug', self::slugFor($type->slug))->value('id');

                if ($previous) {
                    self::remove($previous);
                }

                self::build($type, self::slugFor($type->slug));
            });
            $built[] = $type->slug;
        }

        if (!$only) {
            $slugs = $types->map(fn (BusinessType $type) => self::slugFor($type->slug))->all();
            self::query()->whereNull('demo_expires_at')->whereNotIn('slug', $slugs)->pluck('id')->each(fn ($id) => self::remove($id));
        }

        return $built;
    }

    public static function missing(): bool
    {
        $slugs = self::types()->map(fn (BusinessType $type) => self::slugFor($type->slug));

        return self::query()->whereIn('slug', $slugs)->count() < $slugs->count();
    }

    public static function open(BusinessType $type): array
    {
        $settings = self::settings();
        $lock = Cache::lock('demo-businesses:open', 30);

        try {
            $lock->block(10);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            self::refuse('Hay muchas personas abriendo un panel. Espera un momento y vuelve a intentar.', 'DEMO_BUSY', 503);
        }

        try {
            self::cleanup();

            if (self::query()->whereNotNull('demo_expires_at')->count() >= (int) $settings['max_open']) {
                self::refuse('Ahora mismo hay muchas personas probando. Vuelve a intentar en unos minutos.', 'DEMO_BUSY', 503);
            }

            $expires = now()->addMinutes(max(1, (int) $settings['minutes']));

            return DB::transaction(function () use ($type, $expires) {
                $tenant = self::build($type, self::slugFor($type->slug) . '-' . Str::lower(Str::random(12)), $expires);
                $user = Rls::asTenant($tenant->id, fn () => self::visitor($tenant));
                $token = $user->createToken(self::TOKEN, ['*'], $expires)->plainTextToken;

                return ['token' => $token, 'expires_at' => $expires->toIso8601String(), 'minutes' => (int) round(now()->diffInMinutes($expires)), 'name' => $tenant->name];
            });
        } finally {
            $lock->release();
        }
    }

    private static function refuse(string $message, string $code, int $status): never
    {
        throw new HttpResponseException(response()->json(['message' => $message, 'code' => $code], $status));
    }

    public static function cleanup(bool $all = false): int
    {
        $ids = self::query()->whereNotNull('demo_expires_at')->when(!$all, fn ($q) => $q->where('demo_expires_at', '<=', now()))->pluck('id');
        $ids->each(fn ($id) => self::remove($id));

        return $ids->count();
    }

    public static function removeAll(): int
    {
        $ids = self::query()->pluck('id');
        $ids->each(fn ($id) => self::remove($id));

        return $ids->count();
    }

    public static function remove(string $tenantId): void
    {
        abort_unless(DB::table('tenants')->where('id', $tenantId)->where('status', self::STATUS)->where('is_demo', true)->exists(), 409, 'Ese negocio no es de ejemplo.');

        Rls::bypass(fn () => DB::transaction(function () use ($tenantId) {
            TenantDeletion::closeSessions($tenantId);
            $pending = self::tables();

            do {
                $left = [];

                foreach ($pending as $table) {
                    try {
                        DB::transaction(fn () => DB::table($table)->where('tenant_id', $tenantId)->delete());
                    } catch (\Illuminate\Database\QueryException $error) {
                        if ($error->getCode() !== '23503' && $error->getCode() !== '23001') {
                            throw $error;
                        }

                        $left[] = $table;
                    }
                }

                $stuck = count($left) === count($pending);
                $pending = $left;
            } while ($pending && !$stuck);

            DB::table('tenants')->where('id', $tenantId)->where('is_demo', true)->delete();
        }));

        unset(self::$known[$tenantId]);
        Microsite::forget($tenantId);
    }

    private static function tables(): array
    {
        return array_column(DB::select(<<<'SQL'
            select c.table_name as name from information_schema.columns c
            join information_schema.tables t on t.table_schema = c.table_schema and t.table_name = c.table_name and t.table_type = 'BASE TABLE'
            where c.table_schema = 'public' and c.column_name = 'tenant_id' and c.table_name <> 'platform_audit_logs' order by c.table_name
        SQL), 'name');
    }

    private static function build(BusinessType $type, string $slug, ?Carbon $expires = null): Tenant
    {
        $id = (string) Str::uuid();
        self::$known[$id] = true;
        self::$plan = null;

        return Rls::asTenant($id, fn () => DB::transaction(function () use ($type, $slug, $expires, $id) {
            $label = $type->short_name ?: $type->name;
            $tenant = new Tenant(['id' => $id, 'name' => "{$label} de ejemplo", 'slug' => $slug, 'business_type_id' => $type->id, 'timezone' => 'America/Lima', 'status' => self::STATUS]);
            $tenant->forceFill(['is_demo' => true, 'demo_expires_at' => $expires])->save();
            $tenant->forceFill(['subdomain' => null])->saveQuietly();

            TenantSetting::create(['tenant_id' => $id, 'modules_off' => Tenant::startingModulesOff($type)]);
            $tenant->applyTemplateRules();
            $tenant->installBusinessTemplate();

            $company = Company::create(['id' => (string) Str::uuid(), 'tenant_id' => $id, 'legal_name' => $tenant->name, 'trade_name' => $tenant->name, 'department' => 'Lima', 'district' => 'Miraflores']);
            $branch = Branch::create([
                'id' => (string) Str::uuid(), 'tenant_id' => $id, 'company_id' => $company->id, 'name' => 'Sede de ejemplo', 'address' => 'Av. de Ejemplo 123',
                'district' => 'Miraflores', 'department' => 'Lima', 'timezone' => 'America/Lima', 'status' => 'active',
            ]);
            BusinessTemplates::installExtras($tenant, $branch->id);
            DB::table('services')->where('tenant_id', $id)->update(['requires_deposit' => false]);
            DB::table('package_plans')->where('tenant_id', $id)->update(['sell_online' => true]);

            $tenant = self::fresh($id);
            SampleData::create($tenant, new User(['tenant_id' => $id]));
            DB::table('sample_records')->where('tenant_id', $id)->delete();
            self::people($tenant);
            self::history($tenant, $branch);
            self::site($tenant);

            return self::fresh($id);
        }));
    }

    private static function fresh(string $id): Tenant
    {
        return self::query()->with(['settings', 'businessType'])->findOrFail($id);
    }

    private static function people(Tenant $tenant): void
    {
        foreach (Professional::where('tenant_id', $tenant->id)->orderBy('display_name')->get()->values() as $index => $professional) {
            [$name, $bio] = self::TEAM[$index % count(self::TEAM)];
            DB::table('professionals')->where('id', $professional->id)->update(['display_name' => $name, 'bio' => $bio]);
        }

        foreach (Customer::where('tenant_id', $tenant->id)->orderBy('code')->get()->values() as $index => $customer) {
            DB::table('customers')->where('id', $customer->id)->update(['phone' => sprintf('000000%03d', $index + 1), 'email' => "persona{$index}@ejemplo.test"]);
        }

        DB::table('appointments')->where('tenant_id', $tenant->id)->update(['notes' => null]);
        DB::table('customer_dependents')->where('tenant_id', $tenant->id)->update(['notes' => null]);
    }

    private static function history(Tenant $tenant, Branch $branch): void
    {
        $zone = $tenant->zone();
        $services = Service::where('tenant_id', $tenant->id)->where('kind', Service::KIND_INDIVIDUAL)->orderBy('code')->get()->values();
        $people = Professional::where('tenant_id', $tenant->id)->orderBy('display_name')->pluck('id')->values();
        $customers = Customer::where('tenant_id', $tenant->id)->orderBy('code')->pluck('id')->values();
        $dependents = DB::table('customer_dependents')->where('tenant_id', $tenant->id)->pluck('id', 'customer_id');

        if ($services->isEmpty() || $people->isEmpty() || $customers->isEmpty()) {
            return;
        }

        $turn = 0;

        foreach ([-6, -4, -3, -2, -1, 0] as $day) {
            foreach ([9, 12, 15] as $slot => $hour) {
                foreach ($people as $order => $professional) {
                    $service = $services[$turn % $services->count()];
                    $customer = $customers[$turn % $customers->count()];
                    $start = Carbon::now($zone)->startOfDay()->addDays($day)->setTime($hour + $order, 0);
                    $end = $start->copy()->addMinutes(min(120, (int) $service->duration_minutes));
                    $turn++;

                    if ($day < 0 && $slot === 2 && $order === 1) {
                        continue;
                    }

                    $status = $end->isPast() ? AppointmentFlow::COMPLETED : ($start->isPast() ? AppointmentFlow::IN_PROGRESS : AppointmentFlow::CONFIRMED);

                    try {
                        DB::transaction(fn () => Appointment::create([
                            'tenant_id' => $tenant->id, 'code' => Appointment::nextCode($tenant->id), 'branch_id' => $branch->id, 'customer_id' => $customer,
                            'customer_dependent_id' => $dependents[$customer] ?? null, 'service_id' => $service->id, 'professional_id' => $professional,
                            'starts_at' => $start->copy()->utc(), 'ends_at' => $end->copy()->utc(), 'status' => $status, 'source' => 'staff', 'price' => $service->priceAt($branch->id), 'confirmed_at' => now(),
                        ] + Currency::column($tenant)));
                    } catch (\Illuminate\Database\QueryException) {
                        continue;
                    }
                }
            }
        }
    }

    private static function site(Tenant $tenant): void
    {
        $words = $tenant->vocabulary();
        $on = ['about', 'team', 'packages', 'faq'];

        Microsite::writePage($tenant, fn (array $page) => array_merge($page, [
            'title'         => $tenant->name,
            'description'   => 'Así se ve la página de reservas de un negocio como el tuyo. Prueba a reservar: no se guarda nada.',
            'published'     => true,
            'show_policies' => true,
            'site'          => [
                'about'    => 'Este es un negocio de ejemplo. Los servicios, los precios y las personas son inventados para que veas cómo quedaría tu página.',
                'offer'    => ['on' => false],
                'sections' => array_map(fn (string $key) => ['key' => $key, 'on' => in_array($key, $on, true)], Microsite::SECTIONS),
                'faq'      => [
                    ['q' => '¿Puedo elegir con quién me atiendo?', 'a' => 'Sí. Al reservar eliges a tu ' . mb_strtolower($words['pro']) . ' o dejas que te toque quien esté libre.'],
                    ['q' => '¿Puedo cambiar mi cita?', 'a' => 'Sí. Desde tu cuenta puedes cambiarla o cancelarla según las reglas del negocio.'],
                    ['q' => '¿Esta reserva es real?', 'a' => 'No. Es un negocio de ejemplo: puedes probar todos los pasos y no se guarda ni se envía nada.'],
                ],
            ],
        ]));
    }

    private static function visitor(Tenant $tenant): User
    {
        $user = User::create([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'branch_id' => DB::table('branches')->where('tenant_id', $tenant->id)->value('id'),
            'first_name' => 'Visita', 'last_name' => 'de ejemplo', 'email' => 'visita.' . Str::lower(Str::random(16)) . '@ejemplo.test',
            'password_hash' => Hash::make(Str::random(48)), 'is_owner' => false, 'status' => 'active',
        ]);
        $role = Role::create([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'slug' => self::ROLE, 'name' => 'Visita', 'description' => 'Acceso corto a un negocio de ejemplo.',
            'is_system' => false, 'scope' => 'tenant', 'permissions_seeded_at' => now(), 'catalog_known' => Access::all(),
        ]);
        Access::setRolePermissions($role->id, self::PERMISSIONS);
        DB::table('user_roles')->insert(['tenant_id' => $tenant->id, 'user_id' => $user->id, 'role_id' => $role->id]);

        return $user;
    }
}
