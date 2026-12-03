<?php

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Holiday;
use App\Models\Role;
use App\Models\Scopes\TenantScope;
use App\Models\User;
use App\Platform\AllTenants;
use App\Support\Rls;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Rls/helpers.php';

afterEach(function () {
    superRole();
    Rls::clear();
});

it('un modelo de empresa nunca devuelve filas de otra', function () {
    $a = $this->company();
    $b = $this->company();
    $ana = $this->customer($a->tenant, 'Ana');
    $beto = $this->customer($b->tenant, 'Beto');

    Rls::tenant($a->tenant->id);

    expect(Customer::pluck('tenant_id')->unique()->all())->toBe([$a->tenant->id])
        ->and(Customer::find($beto->id))->toBeNull()
        ->and(Customer::find($ana->id)?->id)->toBe($ana->id)
        ->and(Customer::where('tenant_id', $b->tenant->id)->count())->toBe(0)
        ->and(Branch::pluck('tenant_id')->unique()->all())->toBe([$a->tenant->id])
        ->and(User::where('email', $b->owner->email)->first())->toBeNull()
        ->and(Role::where('tenant_id', $b->tenant->id)->count())->toBe(0)
        ->and(Role::where('tenant_id', $a->tenant->id)->count())->toBeGreaterThan(0)
        ->and($a->tenant->fresh()->users()->count())->toBeGreaterThan(0)
        ->and($b->tenant->fresh()->users()->count())->toBe(0);

    $shared = Rls::bypass(fn () => Role::whereNull('tenant_id')->count());
    expect(Role::whereNull('tenant_id')->count())->toBe($shared);
});

it('crear un registro asigna la empresa actual', function () {
    $a = $this->company();

    Rls::tenant($a->tenant->id);
    $holiday = Holiday::forceCreate(['id' => (string) Str::uuid(), 'date' => now()->addMonths(2)->toDateString(), 'name' => 'Aniversario']);
    $customer = Customer::forceCreate(['id' => (string) Str::uuid(), 'code' => 'CLI-' . Str::upper(Str::random(6)), 'first_name' => 'Rosa', 'last_name' => 'Huamán']);
    Rls::platform();

    expect(DB::table('holidays')->where('id', $holiday->id)->value('tenant_id'))->toBe($a->tenant->id)
        ->and(DB::table('customers')->where('id', $customer->id)->value('tenant_id'))->toBe($a->tenant->id);
});

it('la plataforma ve todas las empresas solo de forma explícita', function () {
    $a = $this->company();
    $b = $this->company();
    $this->customer($a->tenant, 'Ana');
    $this->customer($b->tenant, 'Beto');
    $both = fn () => Customer::whereIn('tenant_id', [$a->tenant->id, $b->tenant->id])->count();

    Rls::platform();
    expect($both())->toBe(2);

    Rls::tenant($a->tenant->id);
    expect($both())->toBe(1)
        ->and(Rls::bypass($both))->toBe(2)
        ->and(AllTenants::query(Customer::class, fn ($query) => $query->whereIn('tenant_id', [$a->tenant->id, $b->tenant->id])->count()))->toBe(2)
        ->and($both())->toBe(1);
});

it('con el usuario de base del servidor el modelo y la base coinciden', function () {
    $a = $this->company();
    $b = $this->company();
    $this->customer($a->tenant, 'Ana');
    $beto = $this->customer($b->tenant, 'Beto');

    appRole();
    Rls::tenant($a->tenant->id);

    expect(Customer::find($beto->id))->toBeNull()
        ->and(Customer::pluck('tenant_id')->unique()->all())->toBe([$a->tenant->id]);

    $created = Customer::forceCreate(['id' => (string) Str::uuid(), 'code' => 'CLI-' . Str::upper(Str::random(6)), 'first_name' => 'Carla', 'last_name' => 'Prueba']);
    expect($created->tenant_id)->toBe($a->tenant->id);
});

it('todo modelo cuya tabla tiene empresa usa BelongsToTenant', function () {
    $missing = [];

    foreach (glob(app_path('Models/*.php')) as $file) {
        $class = 'App\\Models\\' . basename($file, '.php');

        if (!is_subclass_of($class, Model::class)) {
            continue;
        }

        $table = (new $class())->getTable();

        if (Schema::hasColumn($table, 'tenant_id') && !in_array(\App\Models\Concerns\BelongsToTenant::class, class_uses_recursive($class), true)) {
            $missing[] = $class;
        }

        if (Schema::hasColumn($table, 'tenant_id')) {
            expect((new $class())->getGlobalScopes())->toHaveKey(TenantScope::class);
        }
    }

    expect($missing)->toBe([]);
});
