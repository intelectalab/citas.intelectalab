<?php

use App\Models\BusinessType;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function decimaAdmin(): User
{
    return User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Ana', 'last_name' => 'Consola', 'email' => 'dec.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
}

function decimaRuc(string $start = '20'): string
{
    $body = $start . random_int(10000000, 99999999);
    $sum = 0;
    foreach ([5, 4, 3, 2, 7, 6, 5, 4, 3, 2] as $i => $weight) {
        $sum += (int) $body[$i] * $weight;
    }

    return $body . ((11 - $sum % 11) % 10);
}

function decimaBase(): array
{
    return [
        'name' => 'Barbería Décima ' . Str::random(4), 'timezone' => 'America/Lima', 'status' => 'active',
        'business_type_id' => BusinessType::where('slug', 'salon')->value('id'), 'plan_id' => \Tests\TestCase::PLAN_ESENCIAL,
        'legal_name' => 'Barbería Décima SAC', 'tax_id' => decimaRuc(), 'branch_name' => 'Sede Surco',
        'address' => 'Av. Primavera 120', 'district' => 'Surco',
        'admin_first_name' => 'Luis', 'admin_last_name' => 'Prueba', 'admin_email' => 'luis.' . Str::lower(Str::random(5)) . '@prueba.test',
    ];
}

function decimaCsv(string $content): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'imp');
    file_put_contents($path, $content);

    return new UploadedFile($path, 'clientes.csv', 'text/csv', null, true);
}

function decimaKey(object $test, object $co): string
{
    return (fn () => $this->as($co->owner))->call($test)
        ->postJson('/api/integrations/api/keys', ['name' => 'Web', 'scopes' => ['customers' => 'write']])->assertCreated()->json('plain');
}

describe('crear una empresa desde la consola', function () {
    it('rechaza un RUC cuyo último número no cuadra y acepta uno correcto', function () {
        $admin = decimaAdmin();
        $good = decimaRuc();
        $bad = substr($good, 0, 10) . (((int) $good[10] + 1) % 10);

        $this->as($admin)->postJson('/api/tenants', ['tax_id' => $bad, 'preview' => true] + decimaBase())
            ->assertStatus(422)->assertJsonValidationErrors('tax_id');
        expect($this->as($admin)->postJson('/api/tenants', ['tax_id' => $bad, 'preview' => true] + decimaBase())->json('errors.tax_id.0'))->toContain('último número');

        $this->as($admin)->postJson('/api/tenants', ['tax_id' => $good, 'preview' => true] + decimaBase())->assertOk();
    });

    it('la vista previa muestra cómo quedará sin crear nada', function () {
        $admin = decimaAdmin();
        $data = decimaBase() + [
            'preview' => true, 'load_sample' => true,
            'hours' => ['days' => [0, 1, 2, 3, 4, 5], 'opens' => '10:00', 'closes' => '20:00'],
            'setup' => ['cash' => true, 'warehouse' => false, 'series' => true, 'booking' => true],
        ];
        $before = DB::table('tenants')->count();

        $preview = $this->as($admin)->postJson('/api/tenants', $data)->assertOk()->json('preview');

        expect(DB::table('tenants')->count())->toBe($before)
            ->and($preview['company']['tax_id'])->toBe($data['tax_id'])
            ->and($preview['branch']['name'])->toBe('Sede Surco')
            ->and($preview['branch']['address'])->toBe('Av. Primavera 120, Surco')
            ->and($preview['branch']['hours']['days'])->toBe(['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Domingo'])
            ->and($preview['business_type']['services'])->toBeGreaterThan(0)
            ->and($preview['plan']['start'])->toStartWith('Prueba de')
            ->and($preview['owner']['email'])->toBe($data['admin_email'])
            ->and($preview['duplicates'])->toBe([])
            ->and(collect($preview['setup'])->implode(' | '))->toContain('Caja')->toContain('B001')->toContain('Reserva en línea encendida')->toContain('Datos de ejemplo')
            ->and(collect($preview['setup'])->implode(' | '))->not->toContain('Almacén');
    });

    it('la vista previa avisa si el RUC, el correo o el nombre ya existen', function () {
        $existing = $this->company();
        $ruc = decimaRuc();
        DB::table('companies')->where('tenant_id', $existing->tenant->id)->update(['tax_id' => $ruc]);
        $admin = decimaAdmin();

        $preview = $this->as($admin)->postJson('/api/tenants', [
            'tax_id' => $ruc, 'admin_email' => $existing->owner->email, 'name' => $existing->tenant->name, 'preview' => true,
        ] + decimaBase())->assertOk()->json('preview');

        expect($preview['duplicates'])->toHaveCount(3)
            ->and(implode(' ', $preview['duplicates']))->toContain($ruc)->toContain($existing->owner->email);
    });

    it('después de la vista previa crea la empresa completa', function () {
        $admin = decimaAdmin();
        $data = decimaBase() + ['hours' => ['days' => [1, 2, 3], 'opens' => '09:00', 'closes' => '18:00'], 'setup' => ['cash' => true, 'warehouse' => true, 'series' => true, 'booking' => true]];

        $this->as($admin)->postJson('/api/tenants', $data + ['preview' => true])->assertOk();
        $tenantId = $this->as($admin)->postJson('/api/tenants', $data)->assertCreated()->json('data.id');

        expect(DB::table('cash_registers')->where('tenant_id', $tenantId)->count())->toBe(1)
            ->and(DB::table('warehouses')->where('tenant_id', $tenantId)->count())->toBe(1)
            ->and(DB::table('invoice_series')->where('tenant_id', $tenantId)->pluck('serie')->sort()->values()->all())->toBe(['B001', 'BC01', 'F001', 'FC01'])
            ->and(DB::table('companies')->where('tenant_id', $tenantId)->value('tax_id'))->toBe($data['tax_id']);
    });
});

describe('«Cómo nos conoció» en la API pública', function () {
    it('se guarda al registrar un cliente y se lee en la lista y en la ficha', function () {
        $co = $this->company(['modules_off' => []]);
        $key = decimaKey($this, $co);
        $call = fn (string $method, string $url, array $data = []) => $this->withHeader('Authorization', 'Bearer ' . $key)->json($method, $url, $data);

        $id = $call('POST', '/api/v1/customers', ['first_name' => 'Rosa', 'last_name' => 'Api', 'heard_from' => 'Instagram'])
            ->assertCreated()->assertJsonPath('data.heard_from', 'Instagram')->json('data.id');
        $call('POST', '/api/v1/customers', ['first_name' => 'Pedro', 'last_name' => 'Api'])->assertCreated()->assertJsonPath('data.heard_from', null);

        expect(DB::table('customers')->where('id', $id)->value('heard_from'))->toBe('Instagram');
        $call('GET', "/api/v1/customers/{$id}")->assertOk()->assertJsonPath('data.heard_from', 'Instagram');
        $call('GET', '/api/v1/customers?heard_from=Instagram')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $id);
    });

    it('rechaza una opción que la empresa no tiene', function () {
        $co = $this->company(['modules_off' => []]);
        $key = decimaKey($this, $co);

        $this->withHeader('Authorization', 'Bearer ' . $key)
            ->postJson('/api/v1/customers', ['first_name' => 'Rosa', 'last_name' => 'Api', 'heard_from' => 'Volante'])
            ->assertStatus(422)->assertJsonValidationErrors('heard_from');
    });
});

describe('«Cómo nos conoció» al importar clientes', function () {
    it('la plantilla trae la columna y las opciones de la empresa', function () {
        $co = $this->company();
        $this->setRules($co->tenant, ['crm.heard_from_options' => ['Volante', 'Instagram']]);

        $template = $this->as($co->owner)->getJson('/api/customers/import/template')->assertOk()->json();
        $column = collect($template['columns'])->firstWhere('header', 'Cómo nos conoció');

        expect($column['example'])->toBe('Volante')
            ->and(implode(' ', $template['notes']))->toContain('Volante, Instagram');
    });

    it('guarda la opción aunque venga sin tildes o en minúsculas y marca error si no existe', function () {
        $co = $this->company();
        $this->setRules($co->tenant, ['crm.heard_from_options' => ['Pasaba por aquí', 'Instagram']]);
        $csv = "Nombres,Apellidos,Celular,Como nos conocio\nAna,Uno,987111001,pasaba por aqui\nBeto,Dos,987111002,\nCarla,Tres,987111003,Volante\n";

        $preview = $this->as($co->owner)->post('/api/customers/import/preview', ['file' => decimaCsv($csv), 'mode' => 'skip'], ['Accept' => 'application/json'])->assertOk()->json();
        $rows = collect($preview['rows'])->keyBy('name');

        expect($rows['Ana Uno']['action'])->toBe('create')
            ->and($rows['Beto Dos']['action'])->toBe('create')
            ->and($rows['Carla Tres']['action'])->toBe('error')
            ->and(implode(' ', $rows['Carla Tres']['errors']))->toContain('Volante')->toContain('Pasaba por aquí, Instagram');

        $this->as($co->owner)->post('/api/customers/import', ['file' => decimaCsv($csv), 'mode' => 'skip'], ['Accept' => 'application/json'])->assertOk();

        expect(DB::table('customers')->where('tenant_id', $co->tenant->id)->where('first_name', 'Ana')->value('heard_from'))->toBe('Pasaba por aquí')
            ->and(DB::table('customers')->where('tenant_id', $co->tenant->id)->where('first_name', 'Beto')->value('heard_from'))->toBeNull()
            ->and(DB::table('customers')->where('tenant_id', $co->tenant->id)->where('first_name', 'Carla')->exists())->toBeFalse();
    });

    it('al actualizar no borra el dato si la celda viene vacía', function () {
        $co = $this->company();
        $client = $this->customer($co->tenant, 'Dora', 'Cuatro');
        DB::table('customers')->where('id', $client->id)->update(['phone' => '+51987111004', 'heard_from' => 'Google']);

        $this->as($co->owner)->post('/api/customers/import', ['file' => decimaCsv("Nombres,Apellidos,Celular,Cómo nos conoció\nDora,Cuatro,987111004,\n"), 'mode' => 'update'], ['Accept' => 'application/json'])->assertOk();

        expect(DB::table('customers')->where('id', $client->id)->value('heard_from'))->toBe('Google');
    });
});
