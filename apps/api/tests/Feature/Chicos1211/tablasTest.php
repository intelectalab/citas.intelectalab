<?php

use App\Support\Notifier;
use App\Support\RuleCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
});

it('las tarjetas de hombres y mujeres no cambian al filtrar por sexo', function () {
    foreach ([['Ana', 'F'], ['Bea', 'F'], ['Carlos', 'M']] as [$name, $sex]) {
        $customer = $this->customer($this->co->tenant, $name, 'Prueba');
        DB::table('customers')->where('id', $customer->id)->update(['biological_sex' => $sex]);
    }

    $all = $this->as($this->co->owner)->getJson('/api/customers?per_page=50')->assertOk();
    $women = $this->as($this->co->owner)->getJson('/api/customers?per_page=50&biological_sex=F')->assertOk();

    expect($women->json('total'))->toBe(2)
        ->and($women->json('sex_counts'))->toBe($all->json('sex_counts'))
        ->and($women->json('sex_counts.F'))->toBe(2)
        ->and($women->json('sex_counts.M'))->toBe(1);
});

it('el puesto de la lista de espera es el de toda la lista aunque se filtre', function () {
    $service = $this->service($this->co->tenant);
    $other = $this->servicePriced($this->co->tenant, 50, 'Otro servicio');
    $ids = [];

    foreach ([[$service->id, 'Primera'], [$other->id, 'Segunda'], [$service->id, 'Tercera']] as $index => [$serviceId, $name]) {
        $customer = $this->customer($this->co->tenant, $name, 'Espera');
        $ids[$name] = (string) Str::uuid();
        DB::table('waitlist_entries')->insert([
            'id' => $ids[$name], 'tenant_id' => $this->co->tenant->id, 'branch_id' => $this->co->branch->id,
            'customer_id' => $customer->id, 'service_id' => $serviceId, 'date_from' => now()->addDay()->toDateString(),
            'created_at' => now()->subMinutes(10 - $index), 'updated_at' => now(),
        ]);
    }

    $rows = collect($this->as($this->co->owner)->getJson("/api/waitlist?service_id={$service->id}")->assertOk()->json())->keyBy('id');

    expect($rows)->toHaveCount(2)
        ->and($rows[$ids['Primera']]['position'])->toBe(1)
        ->and($rows[$ids['Tercera']]['position'])->toBe(3);
});

it('el inicio acepta el periodo y la sede, y da la ocupación por profesional', function () {
    $ana = $this->professional($this->co, 'Ana Torres');
    $this->professional($this->co, 'Beto Ríos');

    $data = $this->as($this->co->owner)->getJson('/api/dashboard?days=7&branch_id=' . $this->co->branch->id)->assertOk();

    expect($data->json('period_days'))->toBe(7)
        ->and($data->json('branch_id'))->toBe($this->co->branch->id)
        ->and(collect($data->json('today.occupancy_by_professional'))->pluck('name')->all())->toContain('Ana Torres', 'Beto Ríos');

    $fallback = $this->as($this->co->owner)->getJson('/api/dashboard?days=45&branch_id=' . Str::uuid())->assertOk();

    expect($fallback->json('period_days'))->toBe(30)
        ->and($fallback->json('branch_id'))->toBeNull();
});

it('borra los avisos leídos de hace más de 90 días y los no leídos de más de 180', function () {
    $row = fn (string $title, int $days, bool $read) => [
        'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'user_id' => $this->co->owner->id,
        'type' => 'test', 'title' => $title, 'created_at' => now()->subDays($days), 'read_at' => $read ? now()->subDays($days) : null,
    ];

    DB::table('user_notifications')->insert([
        $row('Leído viejo', 100, true),
        $row('Leído reciente', 30, true),
        $row('Sin leer de 100 días', 100, false),
        $row('Sin leer viejo', 200, false),
    ]);

    expect(Notifier::prune())->toBe(2);

    expect(DB::table('user_notifications')->where('type', 'test')->orderBy('title')->pluck('title')->all())
        ->toBe(['Leído reciente', 'Sin leer de 100 días']);
});

it('el editor del rubro ofrece qué pasa si no se confirma y lo valida', function () {
    $keys = collect(RuleCatalog::templateCatalog())->keyBy('key');

    expect($keys)->toHaveKey('confirm.on_miss')
        ->and(collect($keys['confirm.on_miss']['options'])->pluck('value')->all())->toBe(['notify', 'notify_release', 'release']);

    expect(RuleCatalog::validateTemplate(['confirm.on_miss' => 'release', 'confirm.release_hours' => 4]))
        ->toBe(['confirm.on_miss' => 'release', 'confirm.release_hours' => 4]);

    expect(fn () => RuleCatalog::validateTemplate(['confirm.on_miss' => 'borrar']))
        ->toThrow(\Illuminate\Validation\ValidationException::class);
});

it('la configuración cuenta las citas próximas sin confirmar y la sesión trae la zona horaria', function () {
    $pro = $this->professional($this->co, 'Ana Torres');
    $customer = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    $this->book($this->co, $customer, $this->service($this->co->tenant), $pro, $this->at($this->co->tenant, '10:00'))->assertCreated();
    DB::table('appointments')->where('tenant_id', $this->co->tenant->id)->update(['status' => 'pending']);

    expect($this->as($this->co->owner)->getJson('/api/tenant-settings')->assertOk()->json('booking_rules.pending_upcoming'))->toBe(1);
    expect($this->as($this->co->owner)->getJson('/api/user')->assertOk()->json('tenant.timezone'))->toBe('America/Lima');
});
