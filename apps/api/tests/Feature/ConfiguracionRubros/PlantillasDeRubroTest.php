<?php

use App\Models\BusinessType;
use App\Models\User;
use App\Support\Inventory;
use App\Support\SampleData;
use App\Support\TemplateSchema;
use App\Support\TenantStates;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function rubroAdmin(): User
{
    return User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Admin', 'last_name' => 'Rubros', 'email' => 'rubros.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
}

describe('plantillas de rubro con esquema', function () {
    it('las 16 plantillas cumplen el esquema', function () {
        $types = DB::table('business_types')->get(['slug', 'template']);

        expect($types)->toHaveCount(16);

        foreach ($types as $type) {
            expect(TemplateSchema::errors(json_decode((string) $type->template, true)))->toBe([], "La plantilla {$type->slug} no cumple el esquema");
        }

        expect(TemplateSchema::checkAll())->toBe([]);
    });

    it('rechaza una plantilla con datos que no cumplen el esquema', function () {
        $errors = TemplateSchema::errors([
            'categories' => [
                ['name' => 'Cabello', 'services' => [
                    ['name' => 'Corte', 'code' => 'A1', 'duration_minutes' => 0, 'price' => 10],
                    ['name' => 'Otro', 'code' => 'A1', 'duration_minutes' => 30, 'price' => -5, 'color' => 'rojo'],
                ]],
            ],
            'packages' => [['name' => 'Pack', 'price' => 10, 'validity_days' => 30, 'items' => [['code' => 'ZZ', 'sessions' => 2]]]],
            'record_template' => ['name' => 'Ficha', 'fields' => [['key' => 'a', 'label' => 'A', 'type' => 'select']]],
            'extra' => true,
        ]);

        $text = implode("\n", $errors);
        expect($text)->toContain('duración')->toContain('repetido')->toContain('precio')->toContain('«color»')->toContain('«ZZ»')->toContain('opciones')->toContain('«extra»');
    });

    it('la consola no guarda una plantilla que no cumple el esquema', function () {
        $type = BusinessType::where('slug', 'salon')->first()->makeVisible('template');
        $template = $type->template;
        $template['packages'] = [['name' => 'Malo', 'price' => 10, 'validity_days' => 30, 'items' => [['code' => 'NO-EXISTE', 'sessions' => 1]]]];

        $this->as(rubroAdmin())->putJson("/api/admin/business-types/{$type->id}", ['template' => $template])->assertStatus(422)->assertJsonValidationErrors('template');
    });
});

describe('versiones de la plantilla de rubro', function () {
    it('guarda una versión al cambiar, la muestra y se puede volver a una anterior', function () {
        $admin = rubroAdmin();
        $type = BusinessType::where('slug', 'salon')->first()->makeVisible('template');
        $original = $type->template;

        $versions = $this->as($admin)->getJson("/api/admin/business-types/{$type->id}/versions")->assertOk()->json('versions');
        expect($versions)->toHaveCount(1)->and($versions[0]['current'])->toBeTrue();

        $changed = $original;
        $changed['categories'][0]['services'][0]['price'] = 999;
        $this->as($admin)->putJson("/api/admin/business-types/{$type->id}", ['template' => $changed])->assertOk();

        $versions = $this->as($admin)->getJson("/api/admin/business-types/{$type->id}/versions")->assertOk()->json('versions');
        expect($versions)->toHaveCount(2)->and($versions[0]['number'])->toBe(2)->and($versions[0]['current'])->toBeTrue()->and($versions[1]['current'])->toBeFalse();

        $old = $this->as($admin)->getJson("/api/admin/business-types/{$type->id}/versions/1")->assertOk()->json('snapshot');
        expect($old['template']['categories'][0]['services'][0]['price'])->toBe($original['categories'][0]['services'][0]['price']);

        $this->as($admin)->postJson("/api/admin/business-types/{$type->id}/versions/1/restore")->assertOk();

        expect(BusinessType::find($type->id)->template['categories'][0]['services'][0]['price'])->toBe($original['categories'][0]['services'][0]['price']);

        $versions = $this->as($admin)->getJson("/api/admin/business-types/{$type->id}/versions")->assertOk()->json('versions');
        expect($versions)->toHaveCount(3)->and($versions[0]['reason'])->toBe('restored')->and($versions[0]['restored_from'])->toBe(1);
    });
});

describe('cambiar el rubro de una empresa con resumen previo', function () {
    it('muestra los nombres, módulos, reglas y catálogo que cambian sin aplicar nada', function () {
        $co = $this->company(['business' => 'salon']);
        $vet = BusinessType::where('slug', 'veterinaria')->first() ?? BusinessType::where('slug', '!=', 'salon')->first();

        $preview = $this->as(rubroAdmin())->getJson("/api/tenants/{$co->tenant->id}/business-type/preview?business_type_id={$vet->id}&install_template=1")->assertOk()->json();

        expect($preview['to'])->toBe($vet->name)
            ->and($preview)->toHaveKeys(['words', 'modules', 'rules', 'catalog', 'untouched'])
            ->and($preview['catalog']['services'])->toBeGreaterThan(0);

        expect($co->tenant->fresh()->business_type_id)->not->toBe($vet->id);
    });
});

describe('datos de ejemplo solo al empezar', function () {
    it('no deja cargar datos de ejemplo si la empresa ya tiene clientes propios', function () {
        $co = $this->company();

        $status = $this->as($co->owner)->getJson('/api/tenant/sample-data')->assertOk()->json();
        expect($status['available'])->toBeTrue();

        $this->customer($co->tenant, 'Real', 'Clienta');

        expect(SampleData::hasRealData($co->tenant))->toBeTrue();
        $this->as($co->owner)->getJson('/api/tenant/sample-data')->assertOk()->assertJsonPath('available', false);
        $this->as($co->owner)->postJson('/api/tenant/sample-data')->assertStatus(409)->assertJsonPath('code', 'HAS_REAL_DATA');
    });
});

describe('estados del kit', function () {
    it('las órdenes de compra usan los estados del kit', function () {
        expect(Inventory::sentStatus())->toBe('sent');

        $def = DB::table('pg_constraint')->where('conname', 'purchase_orders_status_check')->selectRaw('pg_get_constraintdef(oid) as def')->value('def');
        foreach (['draft', 'sent', 'partial', 'received', 'cancelled'] as $state) {
            expect($def)->toContain("'{$state}'");
        }
        expect($def)->not->toContain("'ordered'");
    });

    it('la empresa tiene su estado con el nombre del kit', function () {
        $co = $this->company();

        expect(TenantStates::of($co->tenant)['key'])->toBe('active');

        $co->tenant->forceFill(['status' => 'suspended'])->save();
        expect(TenantStates::of($co->tenant->fresh())['key'])->toBe('suspended');

        $detail = $this->as(rubroAdmin())->getJson("/api/tenants/{$co->tenant->id}")->assertOk()->json();
        expect($detail['lifecycle']['key'])->toBe('suspended')->and($detail['lifecycle']['label'])->toBe('Suspendida');
    });
});
