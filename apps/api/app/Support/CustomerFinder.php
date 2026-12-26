<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\CustomerDependent;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerFinder
{
    public const LIMIT = 6;
    public const RECENT = 5;
    public const MIN_LETTERS = 2;
    public const MIN_DIGITS = 3;

    private const GROUPS = ['vip', 'frequent', 'new', 'at_risk', 'inactive', 'no_visits'];

    public static function searchable(string $search): bool
    {
        $search = trim($search);

        return preg_match('/^[\d\s+()\-]+$/', $search) === 1
            ? strlen(Phones::digits($search)) >= self::MIN_DIGITS
            : mb_strlen($search) >= self::MIN_LETTERS;
    }

    public static function find(Tenant $tenant, User $user, string $search): array
    {
        $ids = self::searchable($search) ? self::matching($tenant, trim($search)) : self::recent($tenant, $user);

        return self::rows($tenant, $user, $ids);
    }

    private static function recent(Tenant $tenant, User $user): array
    {
        $found = [];
        $before = now();

        while (count($found) < self::RECENT) {
            $rows = DB::table('appointments')
                ->where('tenant_id', $tenant->id)
                ->where('status', AppointmentFlow::COMPLETED)
                ->where('starts_at', '<', $before->toIso8601String())
                ->orderByDesc('starts_at')
                ->limit(100)
                ->get(['customer_id', 'starts_at']);

            $ids = $rows->pluck('customer_id')->filter()->unique()->values();
            $visible = Customer::visibleTo($user)->whereIn('customers.id', $ids)->pluck('customers.id')->flip();

            foreach ($ids as $id) {
                if (isset($visible[$id]) && !in_array($id, $found, true)) {
                    $found[] = $id;
                }
            }

            if ($rows->count() < 100 || $before->lt(now()->subYear())) {
                break;
            }

            $before = Carbon::parse($rows->last()->starts_at);
        }

        return array_slice($found, 0, self::RECENT);
    }

    private static function matching(Tenant $tenant, string $search): array
    {
        $name = "coalesce(customers.first_name, '') || ' ' || coalesce(customers.last_name, '')";
        $phone = "regexp_replace(coalesce(customers.phone, ''), '[^0-9]', '', 'g')";
        $digits = Phones::digits($search);
        $numeric = preg_match('/^[\d\s+()\-]+$/', $search) === 1;
        $prefix = Phones::prefixFor($tenant);
        $numbers = $numeric ? (Phones::searchVariants($search, $prefix) ?: [$digits]) : [];
        $dependents = (bool) $tenant->dependents()['enabled'];

        $pattern = Search::pattern($search);
        $like = '%' . addcslashes($search, '%_\\') . '%';

        $matches = Customer::where('customers.tenant_id', $tenant->id)->where(function ($q) use ($name, $phone, $search, $numeric, $numbers, $dependents, $tenant, $pattern, $like) {
            if ($numeric) {
                foreach ($numbers as $number) {
                    $q->orWhereRaw("{$phone} like ?", ['%' . $number . '%']);
                }

                $q->orWhereRaw('customers.document_number like ?', ['%' . preg_replace('/\s+/', '', $like) . '%'])
                    ->orWhereRaw('customers.code like ?', [$like]);
            } else {
                $q->where(function ($words) use ($name, $search) {
                    foreach (preg_split('/\s+/', $search) ?: [] as $word) {
                        $words->whereRaw("{$name} ~* ?", [Search::pattern($word)]);
                    }
                });

                foreach (['document_number', 'code', 'email'] as $column) {
                    $q->orWhereRaw("customers.{$column} ilike ?", [$like]);
                }
            }

            if ($dependents && !$numeric) {
                $q->orWhereIn('customers.id', DB::table('customer_dependents as cd')->select('cd.customer_id')
                    ->where('cd.tenant_id', $tenant->id)->whereNull('cd.deleted_at')->whereRaw('cd.name ~* ?', [$pattern]));
            }
        });

        if ($numeric) {
            $local = "regexp_replace({$phone}, '^' || ?, '')";
            $number = collect($numbers)->sortBy(fn (string $n) => strlen($n))->first();
            $rank = "CASE WHEN {$local} like ? OR {$phone} like ? OR customers.document_number like ? THEN 0 ELSE 1 END";
            $bindings = [$prefix, $number . '%', $digits . '%', $digits . '%'];
        } else {
            $rank = "CASE WHEN {$name} ~* ? OR customers.last_name ~* ? THEN 0 ELSE 1 END";
            $bindings = ['^' . $pattern, '^' . $pattern];
        }

        return $matches
            ->orderByRaw($rank, $bindings)
            ->orderByRaw('(SELECT max(lv.starts_at) FROM appointments lv WHERE lv.tenant_id = customers.tenant_id AND lv.customer_id = customers.id AND lv.status = ?) DESC NULLS LAST', [AppointmentFlow::COMPLETED])
            ->orderBy('customers.first_name')
            ->orderBy('customers.last_name')
            ->limit(self::LIMIT)
            ->pluck('customers.id')
            ->all();
    }

    private static function rows(Tenant $tenant, User $user, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $dependents = (bool) $tenant->dependents()['enabled'];
        $customers = Customer::where('tenant_id', $tenant->id)->whereIn('id', $ids)->get()->keyBy('id');
        $visible = Customer::visibleTo($user)->whereIn('customers.id', $ids)->pluck('customers.id')->all();
        $pets = $dependents
            ? CustomerDependent::where('tenant_id', $tenant->id)->whereIn('customer_id', $ids)->where('status', 'active')->orderBy('name')->get(['id', 'customer_id', 'name', 'species'])->groupBy('customer_id')
            : collect();
        $groups = self::groups($tenant, $visible);
        $last = self::lastVisits($tenant, $user, $visible);

        return collect($ids)->filter(fn (string $id) => isset($customers[$id]))->map(fn (string $id) => [
            'id'              => $id,
            'code'            => $customers[$id]->code,
            'first_name'      => $customers[$id]->first_name,
            'last_name'       => $customers[$id]->last_name,
            'document_number' => $customers[$id]->document_number,
            'phone'           => $customers[$id]->phone,
            'last_visit_at'   => $last[$id]['at'] ?? null,
            'group'           => $groups[$id] ?? null,
            'last_service'    => $last[$id]['service'] ?? null,
        ] + ($dependents ? ['dependents' => ($pets[$id] ?? collect())->map(fn (CustomerDependent $d) => ['id' => $d->id, 'name' => $d->name, 'species' => $d->species])->values()->all()] : []))->values()->all();
    }

    private static function groups(Tenant $tenant, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $labels = collect(Campaigns::groups($tenant))->pluck('label', 'key');
        $found = [];

        foreach (self::GROUPS as $key) {
            $pending = array_values(array_diff($ids, array_keys($found)));

            if ($pending === []) {
                break;
            }

            foreach (Campaigns::customers($tenant, ['group' => $key, 'only_ids' => $pending])->pluck('c.id') as $id) {
                $found[$id] = ['key' => $key, 'label' => $labels[$key] ?? $key];
            }
        }

        return $found;
    }

    private static function lastVisits(Tenant $tenant, User $user, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $visits = DB::table('appointments')
            ->where('tenant_id', $tenant->id)
            ->whereIn('customer_id', $ids)
            ->where('status', AppointmentFlow::COMPLETED)
            ->selectRaw('DISTINCT ON (customer_id) customer_id, starts_at, service_id, professional_id, branch_id, customer_dependent_id')
            ->orderBy('customer_id')
            ->orderByDesc('starts_at')
            ->get();

        $services = Inactive::skip(\App\Models\Service::where('tenant_id', $tenant->id)->whereIn('id', $visits->pluck('service_id')->filter()))->get()
            ->where('kind', \App\Models\Service::KIND_INDIVIDUAL)->keyBy('id');
        $professionals = \App\Models\Professional::where('tenant_id', $tenant->id)->whereIn('id', $visits->pluck('professional_id')->filter())->with('status')->get()
            ->reject(Inactive::is(...))->keyBy('id');
        $assigned = DB::table('service_professionals')->where('tenant_id', $tenant->id)->whereIn('service_id', $services->keys())->get(['service_id', 'professional_id'])->groupBy('service_id');
        $own = Access::ownProfessionalId($user);
        $branch = Access::branchLimit($user);

        return $visits->mapWithKeys(function (object $visit) use ($tenant, $services, $professionals, $assigned, $own, $branch) {
            $service = $services[$visit->service_id] ?? null;
            $professional = $professionals[$visit->professional_id] ?? null;
            $does = $service && $professional
                && (!isset($assigned[$service->id]) || $assigned[$service->id]->contains('professional_id', $professional->id))
                && ($own === null || $own === $professional->id)
                && ($branch === null || $branch === $visit->branch_id)
                && (!$service->branch_ids || in_array($visit->branch_id, $service->branch_ids, true));

            return [$visit->customer_id => [
                'at'      => Carbon::parse($visit->starts_at)->setTimezone($tenant->zone())->format('Y-m-d\TH:i:s'),
                'service' => $does ? [
                    'service_id'        => $service->id,
                    'service_name'      => $service->name,
                    'professional_id'   => $professional->id,
                    'professional_name' => $professional->display_name,
                    'branch_id'         => $visit->branch_id,
                    'dependent_id'      => $visit->customer_dependent_id,
                ] : null,
            ]];
        })->all();
    }

    public static function newCustomerRules(): array
    {
        return [
            'new_customer'                => 'required_without:customer_id|array',
            'new_customer.first_name'     => 'required_with:new_customer|string|max:150',
            'new_customer.last_name'      => 'nullable|string|max:150',
            'new_customer.phone'          => 'required_with:new_customer|string|max:50',
            'new_customer.dependent_name' => 'nullable|string|max:150',
            'new_customer.same_phone'     => 'nullable|boolean',
        ];
    }

    public static function register(Request $request, Tenant $tenant, array $data): Customer
    {
        $phone = Phones::normalize($data['phone'], Phones::prefixFor($tenant));

        if ($phone === null) {
            throw ValidationException::withMessages(['new_customer.phone' => 'El celular no parece un número: escribe entre 6 y 15 números.']);
        }

        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["customer-phone:{$tenant->id}:{$phone}"]);

        if (empty($data['same_phone']) && ($known = self::withPhone($tenant, $phone))) {
            throw new HttpResponseException(response()->json([
                'message'  => 'Ese celular ya es de ' . Person::name($known) . '.',
                'code'     => 'CUSTOMER_PHONE_TAKEN',
                'customer' => self::rows($tenant, $request->user(), [$known->id])[0] ?? null,
            ], 409));
        }

        $customer = Customer::create([
            'tenant_id'  => $tenant->id,
            'code'       => Customer::nextCode($tenant->id),
            'first_name' => trim($data['first_name']),
            'last_name'  => trim((string) ($data['last_name'] ?? '')),
            'phone'      => $phone,
        ]);
        $customer->syncPortalPassword();
        $dependent = trim((string) ($data['dependent_name'] ?? ''));

        if ($dependent !== '' && $tenant->dependents()['enabled']) {
            $customer->dependents()->create(['tenant_id' => $tenant->id, 'name' => $dependent, 'kind' => $tenant->dependents()['kind']]);
        }

        Audit::log($request, 'customer.created', [
            'tenant'       => $tenant->id,
            'entity_type'  => 'customer',
            'entity_id'    => $customer->id,
            'entity_label' => Person::name($customer),
            'after'        => ['code' => $customer->code, 'name' => Person::name($customer), 'phone' => $customer->phone],
        ]);

        return $customer;
    }

    private static function withPhone(Tenant $tenant, string $phone): ?Customer
    {
        return Customer::where('tenant_id', $tenant->id)
            ->whereRaw("regexp_replace(coalesce(phone, ''), '[^0-9]', '', 'g') in (?, ?)", [Phones::digits($phone), substr(Phones::digits($phone), strlen(Phones::prefixFor($tenant)))])
            ->orderByDesc('created_at')
            ->first();
    }
}
