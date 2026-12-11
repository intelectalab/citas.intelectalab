<?php

use App\Models\Appointment;
use App\Models\BusinessType;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Access;
use App\Support\AppointmentFlow;
use App\Support\Notifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function mpAdmin(): User
{
    return User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Admin', 'last_name' => 'Consola', 'email' => 'mp.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
}

function mpAvisos(string $userId, ?string $type = null): int
{
    return DB::table('user_notifications')->where('user_id', $userId)->when($type, fn ($q, $t) => $q->where('type', $t))->count();
}

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
    $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Corte');
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
    DB::table('holidays')->where('tenant_id', $this->co->tenant->id)->delete();
});

describe('avisos: recepción y caja de la sede, y lo que elige cada persona', function () {
    it('recepción y caja de la sede reciben la reserva en línea; la de otra sede no', function () {
        $recepcion = $this->staff($this->co, 'reception', null, 'Rosa Recepción');
        $caja = $this->staff($this->co, 'cashier', null, 'Carla Caja');
        $otra = $this->staff($this->co, 'reception', $this->branch($this->co, 'Surco'), 'Olga Otra');

        $id = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '10:00'))->assertCreated()->json('id');
        Notifier::appointmentStep(Appointment::find($id), null, AppointmentFlow::PENDING, $this->clienta);

        expect(mpAvisos($recepcion->id, 'appointment.portal_booked'))->toBe(1)
            ->and(mpAvisos($caja->id, 'appointment.portal_booked'))->toBe(1)
            ->and(mpAvisos($otra->id, 'appointment.portal_booked'))->toBe(0);
    });

    it('la empresa puede apagar los avisos a recepción y caja', function () {
        $recepcion = $this->staff($this->co, 'reception', null, 'Rosa Recepción');
        $this->setRules($this->co->tenant, ['notices.front_desk' => false]);

        $id = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '11:00'))->assertCreated()->json('id');
        Notifier::appointmentStep(Appointment::find($id), null, AppointmentFlow::PENDING, $this->clienta);

        expect(mpAvisos($recepcion->id))->toBe(0)
            ->and(mpAvisos($this->ana->user->id, 'appointment.portal_booked'))->toBe(1);
    });

    it('cada persona apaga un tipo de aviso para sí misma y vuelve a lo de la empresa', function () {
        $ajustes = $this->as($this->ana->user)->getJson('/api/notifications/settings')->assertOk()->json();
        $this->assertContrato($ajustes, 'accesos', 'NoticeSettings');
        expect(collect($ajustes['categories'])->firstWhere('key', 'appointments')['on'])->toBeTrue();

        $this->as($this->ana->user)->putJson('/api/notifications/settings', ['categories' => ['appointments' => false], 'absence_days' => 7])
            ->assertOk()->assertJsonPath('absence_days', 7);

        $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '12:00'))->assertCreated();
        expect(mpAvisos($this->ana->user->id, 'appointment.booked'))->toBe(0);

        $this->as($this->ana->user)->putJson('/api/notifications/settings', ['categories' => ['appointments' => null]])->assertOk();
        $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '14:00'))->assertCreated();
        expect(mpAvisos($this->ana->user->id, 'appointment.booked'))->toBe(1);
    });

    it('la empresa pone el valor con el que empieza cada persona y los días de las ausencias', function () {
        $this->setRules($this->co->tenant, ['notices.appointments' => false, 'notices.absence_days' => 10]);

        $ajustes = $this->as($this->ana->user)->getJson('/api/notifications/settings')->assertOk()->json();
        expect(collect($ajustes['categories'])->firstWhere('key', 'appointments')['on'])->toBeFalse()
            ->and($ajustes['absence_days'])->toBe(10);

        DB::table('availability_blocks')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'professional_id' => $this->ana->id, 'kind' => 'vacation',
            'starts_at' => now()->addDays(8), 'ends_at' => now()->addDays(9), 'created_at' => now(),
        ]);
        Notifier::upcomingAbsences(Tenant::find($this->co->tenant->id));

        expect(mpAvisos($this->co->owner->id, 'block.soon'))->toBe(1);

        $this->as($this->co->owner)->putJson('/api/notifications/settings', ['absence_days' => 3])->assertOk();
        DB::table('user_notifications')->where('user_id', $this->co->owner->id)->delete();
        Notifier::upcomingAbsences(Tenant::find($this->co->tenant->id));

        expect(mpAvisos($this->co->owner->id, 'block.soon'))->toBe(0);
    });
});

describe('una persona en dos sedes', function () {
    it('el gerente con dos sedes trabaja en la que elige y no en otra', function () {
        $surco = $this->branch($this->co, 'Surco');
        $lima = $this->branch($this->co, 'Lima');
        $gerente = $this->staff($this->co, 'manager', null, 'Gina Gerente');

        $this->as($this->co->owner)->putJson("/api/access/users/{$gerente->id}/branches", ['extra_branch_ids' => [$surco->id]])->assertOk();
        $gerente->refresh();

        expect(Access::branchesOf($gerente))->toEqualCanonicalizing([$this->co->branch->id, $surco->id])
            ->and(Access::worksInBranch($gerente, $lima->id))->toBeFalse();

        $me = $this->as($gerente)->getJson('/api/user')->assertOk()->json();
        expect(collect($me['branch_choices'])->pluck('id')->all())->toEqualCanonicalizing([$this->co->branch->id, $surco->id])
            ->and($me['branch_required'])->toBeTrue();

        $pedido = fn (string $sede) => app()->instance('request', tap(\Illuminate\Http\Request::create('/api/appointments'), fn ($r) => $r->headers->set('X-Branch-Id', $sede)));
        $pedido($surco->id);
        expect(Access::ownBranchLimit($gerente))->toBe($surco->id);
        $pedido($lima->id);
        expect(Access::ownBranchLimit($gerente))->toBe($this->co->branch->id);
    });

    it('el gerente de las dos sedes recibe los avisos de ambas', function () {
        $surco = $this->branch($this->co, 'Surco');
        $gerente = $this->staff($this->co, 'manager', null, 'Gina Gerente');
        $gerente->forceFill(['extra_branch_ids' => [$surco->id]])->save();

        expect(Notifier::managerIds($this->co->tenant->id, $surco->id))->toContain($gerente->id)
            ->and(Notifier::managerIds($this->co->tenant->id, $this->co->branch->id))->toContain($gerente->id);
    });

    it('un gerente de sede no puede darse otra sede', function () {
        $surco = $this->branch($this->co, 'Surco');
        $gerente = $this->staff($this->co, 'manager', null, 'Gina Gerente');
        $recepcion = $this->staff($this->co, 'reception', null, 'Rosa Recepción');

        $this->as($gerente)->putJson("/api/access/users/{$recepcion->id}/branches", ['extra_branch_ids' => [$surco->id]])->assertStatus(403);
    });
});

describe('roles por rubro', function () {
    it('el rubro cambia permisos y nombre de un rol de fábrica y la empresa nueva nace así', function () {
        $rubro = BusinessType::where('slug', 'salon')->first();
        $template = $rubro->template ?? [];
        $template['roles'] = ['reception' => ['name' => 'Anfitriona', 'permissions' => ['agenda.view', 'agenda.create', 'customers.view']]];

        $this->as(mpAdmin())->getJson('/api/admin/business-type-roles')->assertOk()->assertJsonStructure(['roles', 'modules', 'scopes']);
        $this->as(mpAdmin())->putJson("/api/admin/business-types/{$rubro->id}", ['template' => $template])->assertOk();

        $nueva = $this->company();
        $rol = DB::table('roles')->where('tenant_id', $nueva->tenant->id)->where('slug', 'reception')->first();

        expect($rol->name)->toBe('Anfitriona')
            ->and(Access::rolePermissions($rol->id))->toEqualCanonicalizing(['agenda.view', 'agenda.create', 'customers.view']);
    });

    it('rechaza permisos que no existen y roles que no son de fábrica', function () {
        $rubro = BusinessType::where('slug', 'salon')->first();
        $template = $rubro->template ?? [];

        $template['roles'] = ['reception' => ['permissions' => ['agenda.volar']]];
        $this->as(mpAdmin())->putJson("/api/admin/business-types/{$rubro->id}", ['template' => $template])->assertStatus(422);

        $template['roles'] = ['owner' => ['permissions' => []]];
        $this->as(mpAdmin())->putJson("/api/admin/business-types/{$rubro->id}", ['template' => $template])->assertStatus(422);
    });
});

describe('deshacer el cambio del rubro', function () {
    it('vuelve el vocabulario a como estaba antes de aplicar y avisa', function () {
        $rubro = BusinessType::find($this->co->tenant->business_type_id);
        $antes = $this->co->tenant->business_profile;
        $vocabulario = array_merge((array) $rubro->vocabulary, ['client' => 'Socia']);
        $this->as(mpAdmin())->putJson("/api/admin/business-types/{$rubro->id}", ['vocabulary' => $vocabulario])->assertOk();
        $this->as(mpAdmin())->postJson("/api/admin/business-types/{$rubro->id}/apply", ['tenant_ids' => [$this->co->tenant->id]])->assertOk()->assertJsonPath('applied', 1);

        expect(Tenant::find($this->co->tenant->id)->vocabulary()['client'])->toBe('Socia');

        $cambio = $this->as(mpAdmin())->getJson("/api/tenants/{$this->co->tenant->id}/business-type/last-change")->assertOk()->json('change');
        expect($cambio['action'])->toBe('applied');

        $this->as(mpAdmin())->postJson("/api/tenants/{$this->co->tenant->id}/business-type/undo")->assertOk()->assertJsonPath('change', null);

        expect(Tenant::find($this->co->tenant->id)->business_profile)->toEqual($antes)
            ->and(mpAvisos($this->co->owner->id, 'business_type.applied'))->toBe(2);

        $this->as(mpAdmin())->postJson("/api/tenants/{$this->co->tenant->id}/business-type/undo")->assertStatus(422);
    });

    it('deshace un cambio de rubro y devuelve los módulos', function () {
        $antes = $this->co->tenant->business_type_id;
        $otro = BusinessType::where('id', '!=', $antes)->where('status', 'active')->first();

        $this->as(mpAdmin())->putJson("/api/tenants/{$this->co->tenant->id}/business-type", ['business_type_id' => $otro->id])->assertOk();
        expect(Tenant::find($this->co->tenant->id)->business_type_id)->toBe($otro->id);

        $this->as(mpAdmin())->postJson("/api/tenants/{$this->co->tenant->id}/business-type/undo")->assertOk();
        expect(Tenant::find($this->co->tenant->id)->business_type_id)->toBe($antes);
    });
});

describe('odontograma por caras y dientes de leche', function () {
    it('guarda caras del diente y piezas de niño, y descarta lo que no existe', function () {
        $limpio = \App\Support\RecordFields::teeth([
            '16' => ['O' => 'caries', 'M' => 'restored', 'X' => 'caries'],
            '55' => 'crown',
            '59' => 'caries',
            '21' => 'missing',
            '11' => ['O' => 'crown'],
        ]);

        expect($limpio)->toBe(['16' => ['O' => 'caries', 'M' => 'restored'], '55' => 'crown', '21' => 'missing']);
    });
});

describe('responder correos desde la bandeja', function () {
    beforeEach(function () {
        DB::table('tenant_integrations')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'kind' => 'email', 'provider' => 'simulated', 'mode' => 'simulated',
            'settings' => json_encode(['from_address' => 'citas@empresa.test', 'from_name' => 'Empresa']), 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    });

    it('sin buzón de respuestas, escribe el correo y lo deja en la bandeja', function () {
        $bandeja = $this->as($this->co->owner)->getJson('/api/whatsapp/conversations')->assertOk()->json();
        expect($bandeja['email'])->toBe(['ready' => true, 'outbound' => true, 'inbound' => false]);

        $hilo = $this->as($this->co->owner)->postJson('/api/whatsapp/email', ['customer_id' => $this->clienta->id, 'subject' => 'Tu próxima cita', 'body' => 'Hola Lucía'])->assertOk()->json();

        expect($hilo['conversation']['channel'])->toBe('email')
            ->and($hilo['conversation']['email'])->toBe($this->clienta->email)
            ->and($hilo['messages'][0]['subject'])->toBe('Tu próxima cita')
            ->and($hilo['messages'][0]['status'])->toBe('simulated');

        $this->as($this->co->owner)->postJson("/api/whatsapp/conversations/{$hilo['conversation']['id']}/reply", ['body' => 'Te esperamos'])
            ->assertOk()->assertJsonPath('messages.1.subject', 'Re: Tu próxima cita');
    });

    it('con buzón de respuestas, la respuesta del cliente llega a la bandeja y avisa', function () {
        config(['services.inbound_mail.domain' => 'respuestas.test', 'services.inbound_mail.secret' => 'secreto-123']);
        $para = \App\Support\EmailInbox::address($this->co->tenant->id);

        $this->postJson('/api/webhooks/inbound-mail/otro', ['to' => $para, 'from' => $this->clienta->email, 'text' => 'Hola'])->assertNotFound();

        $this->postJson('/api/webhooks/inbound-mail/secreto-123', [
            'to' => $para, 'from' => "Lucía <{$this->clienta->email}>", 'subject' => 'Re: Tu cita', 'text' => "Sí voy\n\nEl lunes, Empresa escribió:\n> Te esperamos",
        ])->assertOk();

        $conversacion = DB::table('whatsapp_conversations')->where('tenant_id', $this->co->tenant->id)->where('channel', 'email')->first();
        $mensaje = DB::table('whatsapp_messages')->where('conversation_id', $conversacion->id)->first();

        expect($conversacion->customer_id)->toBe($this->clienta->id)
            ->and($conversacion->status)->toBe('needs_human')
            ->and($mensaje->body)->toBe('Sí voy')
            ->and(mpAvisos($this->co->owner->id, 'inbox.email'))->toBe(1);
    });
});
