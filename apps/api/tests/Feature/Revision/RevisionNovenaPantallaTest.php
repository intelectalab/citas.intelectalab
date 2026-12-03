<?php

use App\Models\User;
use App\Support\Access;
use App\Support\Campaigns;
use Illuminate\Support\Facades\DB;

describe('revisión en pantalla del 1 de diciembre (noche)', function () {
    it('quien no ve la agenda no recibe citas, pacientes ni movimientos en el inicio', function () {
        $co = $this->company();
        $customer = $this->customer($co->tenant, 'Rebeca', 'Quispe');
        $pro = $this->professional($co);
        $service = $this->service($co->tenant);
        $this->as($co->owner)->book($co, $customer, $service, $pro, now($co->tenant->zone())->addHours(2)->format('Y-m-d\TH:i'));

        $marketing = $this->staff($co, 'marketing');
        $home = $this->as($marketing)->getJson('/api/dashboard')->assertOk();

        expect($home->json('agenda'))->toBeFalse()
            ->and($home->json('today.upcoming'))->toBe([])
            ->and($home->json('activity'))->toBe([])
            ->and(collect($home->json('pending'))->pluck('key')->intersect(['to_confirm', 'unclosed', 'blocked', 'recalls', 'waitlist'])->all())->toBe([]);

        $owner = $this->as($co->owner)->getJson('/api/dashboard')->assertOk();
        expect($owner->json('agenda'))->toBeTrue()
            ->and(collect($owner->json('pending'))->pluck('key'))->toContain('to_confirm');
    });

    it('un usuario nuevo con contraseña temporal tiene que crear la suya al entrar', function () {
        $co = $this->company();

        $id = $this->as($co->owner)->postJson('/api/access/users', [
            'first_name' => 'Mara', 'last_name' => 'Campos', 'email' => 'mara.' . uniqid() . '@prueba.test',
            'role_id' => DB::table('roles')->where('tenant_id', $co->tenant->id)->where('slug', 'marketing')->value('id'),
        ])->assertCreated()->json('id');

        $user = User::find($id);
        expect((bool) $user->must_change_password)->toBeTrue();

        $this->as($user)->getJson('/api/dashboard')->assertStatus(403);
    });

    it('los grupos de clientes usan el vocabulario del rubro', function () {
        $co = $this->company(['business' => 'medical']);
        $labels = collect(Campaigns::groups($co->tenant))->pluck('label');

        expect($labels)->toContain('Pacientes frecuentes')
            ->and($labels)->toContain('Todos los pacientes')
            ->and($labels->implode(' '))->not->toContain('Clientes');
    });

    it('los permisos de Encuestas dependen de su módulo', function () {
        expect(Access::CATALOG['surveys']['module'])->toBe('surveys');
    });
});
