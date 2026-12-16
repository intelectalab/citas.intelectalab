<?php

use App\Models\User;
use App\Support\CustomerTransfers;
use App\Support\MessageQuota;
use App\Support\Messaging;
use App\Support\RuleCatalog;
use App\Support\Sms;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function pcCsv(string $content): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'pc');
    file_put_contents($path, $content);

    return new UploadedFile($path, 'clientes.csv', 'text/csv', null, true);
}

function pcAdmin(): User
{
    return User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Admin', 'last_name' => 'Consola', 'email' => 'pc.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
}

function pcPlanLimits(object $co, array $limits): void
{
    $planId = $co->tenant->activeSubscription->plan_id;
    $current = json_decode((string) DB::table('saas_plans')->where('id', $planId)->value('limits'), true) ?: [];
    DB::table('saas_plans')->where('id', $planId)->update(['limits' => json_encode(array_merge($current, $limits))]);
    $co->tenant->unsetRelations();
}

beforeEach(function () {
    $this->co = $this->company(['modules_off' => []]);
});

describe('importar clientes con etiquetas, sede y profesional', function () {
    it('asigna etiquetas (crea las que faltan), sede preferida y profesional preferido', function () {
        $pro = $this->professional($this->co, 'Ana Torres');
        DB::table('customer_tags')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'name' => 'VIP', 'color' => '#022340', 'created_at' => now(), 'updated_at' => now()]);
        $sede = DB::table('branches')->where('id', $this->co->branch->id)->value('name');

        $csv = "Nombres,Apellidos,Etiquetas,Sede preferida,Profesional preferido\n"
            . "Rosa,Ríos,\"vip, Prefiere mañanas\",{$sede},ana torres\n"
            . "Pedro,Soto,,Sede Inventada,\n";

        $vista = $this->as($this->co->owner)->post('/api/customers/import/preview', ['file' => pcCsv($csv), 'mode' => 'skip'], ['Accept' => 'application/json'])->assertOk()->json();

        expect($vista['rows'][0]['action'])->toBe('create')
            ->and($vista['rows'][1]['action'])->toBe('error')
            ->and(implode(' ', $vista['rows'][1]['errors']))->toContain('Sede Inventada');

        $this->as($this->co->owner)->post('/api/customers/import', ['file' => pcCsv($csv), 'mode' => 'skip'], ['Accept' => 'application/json'])->assertOk();

        $rosa = DB::table('customers')->where('tenant_id', $this->co->tenant->id)->where('first_name', 'Rosa')->first();
        $etiquetas = DB::table('customer_tag_assignments as a')->join('customer_tags as t', 't.id', '=', 'a.customer_tag_id')->where('a.customer_id', $rosa->id)->orderBy('t.name')->pluck('t.name')->all();

        expect($rosa->home_branch_id)->toBe($this->co->branch->id)
            ->and($rosa->preferred_professional_id)->toBe($pro->id)
            ->and($etiquetas)->toBe(['Prefiere mañanas', 'VIP'])
            ->and(DB::table('customer_tags')->where('tenant_id', $this->co->tenant->id)->where('name', 'VIP')->count())->toBe(1);
    });

    it('reconoce al profesional sin su título y el documento como se escribe en un Excel', function () {
        $pro = $this->professional($this->co, 'Dra. Patricia Núñez');
        DB::table('type_documents')->updateOrInsert(['name' => 'L.E / DNI'], ['id' => DB::table('type_documents')->where('name', 'L.E / DNI')->value('id') ?? (string) Str::uuid()]);
        DB::table('type_documents')->updateOrInsert(['name' => 'CARNET DE EXTRANJERIA'], ['id' => DB::table('type_documents')->where('name', 'CARNET DE EXTRANJERIA')->value('id') ?? (string) Str::uuid()]);

        $csv = "Nombres,Apellidos,Tipo de documento,Número de documento,Profesional preferido\n"
            . "Mario,Quispe,DNI,41236587,Patricia Nunez\n"
            . "Ana,Lima,Carné de extranjería,001234567,dra. patricia núñez\n"
            . "Luis,Paz,Licencia,99887766,\n";

        $vista = $this->as($this->co->owner)->post('/api/customers/import/preview', ['file' => pcCsv($csv), 'mode' => 'skip'], ['Accept' => 'application/json'])->assertOk()->json();

        expect($vista['rows'][0]['action'])->toBe('create')
            ->and($vista['rows'][1]['action'])->toBe('create')
            ->and($vista['rows'][2]['action'])->toBe('error');

        $this->as($this->co->owner)->post('/api/customers/import', ['file' => pcCsv($csv), 'mode' => 'skip'], ['Accept' => 'application/json'])->assertOk();

        $mario = DB::table('customers')->where('tenant_id', $this->co->tenant->id)->where('first_name', 'Mario')->first();
        expect($mario->preferred_professional_id)->toBe($pro->id)
            ->and(DB::table('type_documents')->where('id', $mario->type_document_id)->value('name'))->toBe('L.E / DNI');
    });

    it('la plantilla trae las columnas nuevas y explica cómo llenarlas', function () {
        $plantilla = $this->as($this->co->owner)->getJson('/api/customers/import/template')->assertOk()->json();

        expect(collect($plantilla['columns'])->pluck('header')->all())->toContain('Etiquetas', 'Sede preferida', 'Profesional preferido')
            ->and(implode(' ', $plantilla['notes']))->toContain('separa varias con coma');
    });
});

describe('kiosko con celulares de otros países', function () {
    it('acepta un celular con código de otro país y lo reconoce la segunda vez', function () {
        $this->travelTo($this->workday($this->co->tenant, 1)->setTime(9, 0));
        $servicio = $this->servicePriced($this->co->tenant, 50, 'Corte');
        DB::table('services')->where('id', $servicio->id)->update(['duration_minutes' => 30]);
        $this->professional($this->co, 'Ana Kiosko');
        $code = $this->co->tenant->code;

        $this->postJson("/api/kiosk/{$code}/lookup", ['phone' => '+57 300 123 4567'])->assertOk()->assertJsonPath('found', false);
        $this->postJson("/api/kiosk/{$code}/queue", ['phone' => '+57 300 123 4567', 'name' => 'Camila Gómez', 'service_id' => $servicio->id])->assertSuccessful();

        $clienta = DB::table('customers')->where('tenant_id', $this->co->tenant->id)->where('first_name', 'Camila')->first();
        expect(preg_replace('/\D/', '', $clienta->phone))->toBe('573001234567');

        $this->postJson("/api/kiosk/{$code}/lookup", ['phone' => '+573001234567'])->assertOk()->assertJsonPath('found', true);
        $this->postJson("/api/kiosk/{$code}/lookup", ['phone' => '987654321'])->assertOk()->assertJsonPath('found', false);
    });

    it('rechaza un número incompleto con un mensaje claro', function () {
        $code = $this->co->tenant->code;

        $this->postJson("/api/kiosk/{$code}/lookup", ['phone' => '98765'])->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->postJson("/api/kiosk/{$code}/lookup", ['phone' => 'abc987654321'])->assertStatus(422);
    });
});

describe('aviso al cliente cuando se revisa su transferencia', function () {
    beforeEach(function () {
        Storage::fake('local');
        $this->servicio = $this->servicePriced($this->co->tenant, 80, 'Manicure');
        DB::table('services')->where('id', $this->servicio->id)->update(['duration_minutes' => 60, 'online_booking' => true, 'requires_deposit' => true, 'deposit_type' => 'percent', 'deposit_value' => 30]);
        $this->ana = $this->professional($this->co, 'Ana Torres');
        $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
        CustomerTransfers::save($this->co->tenant->id, ['enabled' => true, 'accounts' => [['bank' => 'BCP', 'holder' => 'Empresa SAC', 'account_number' => '191-1234567-0-11']], 'yape_phone' => '987654321', 'hold_hours' => 24]);
        Tests\TestCase::forgetCaches();

        $token = $this->as($this->clienta)->postJson('/api/portal/appointments', [
            'service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'professional_id' => $this->ana->id, 'starts_at' => $this->at($this->co->tenant, '10:00'),
        ])->assertStatus(202)->json('deposit.token');
        $this->postJson("/api/pay/{$token}/voucher", [
            'method_id' => 'yape', 'operation_number' => '12345678', 'paid_on' => now()->format('Y-m-d'),
            'voucher' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==',
        ])->assertOk();
        $this->voucher = DB::table('payment_vouchers')->where('tenant_id', $this->co->tenant->id)->first();
    });

    it('al aprobar le llega «Transferencia aprobada» con el monto', function () {
        $this->as($this->co->owner)->postJson("/api/payment-vouchers/{$this->voucher->id}/approve")->assertOk();

        $aviso = DB::table('messages')->where('tenant_id', $this->co->tenant->id)->where('kind', 'transfer_approved')->first();

        expect($aviso)->not->toBeNull()
            ->and($aviso->customer_id)->toBe($this->clienta->id)
            ->and($aviso->subject)->toContain('24');
    });

    it('al rechazar le llega el motivo y el link para volver a enviarlo', function () {
        $this->as($this->co->owner)->postJson("/api/payment-vouchers/{$this->voucher->id}/reject", ['reason' => 'No encontramos el abono en la cuenta.'])->assertOk();

        $aviso = DB::table('messages')->where('tenant_id', $this->co->tenant->id)->where('kind', 'transfer_rejected')->first();

        expect($aviso)->not->toBeNull()
            ->and($aviso->body)->toContain('No encontramos el abono en la cuenta.')
            ->and($aviso->body)->toContain('/pay/');
    });

    it('las dos plantillas se pueden editar como las demás', function () {
        $ajustes = Messaging::settings($this->co->tenant->id);

        expect($ajustes)->toHaveKeys(['transfer_approved', 'transfer_rejected'])
            ->and(collect($ajustes['transfer_rejected']['variables'])->pluck('token')->all())->toContain('[Motivo]', '[Link]');
    });
});

describe('reenviar un presupuesto', function () {
    beforeEach(function () {
        $this->clienta = $this->customer($this->co->tenant, 'Paciente', 'Reenvío');
        $this->servicio = $this->servicePriced($this->co->tenant, 100, 'Limpieza dental');
        $this->as($this->co->owner)->postJson('/api/quotes', [
            'customer_id' => $this->clienta->id, 'branch_id' => $this->co->branch->id, 'title' => 'Plan de limpieza', 'status' => 'sent',
            'items' => [['item_type' => 'service', 'reference_id' => $this->servicio->id, 'description' => 'Limpieza', 'quantity' => 1, 'unit_price' => 100, 'discount' => 0]],
        ])->assertOk();
        $this->quote = DB::table('quotes')->where('tenant_id', $this->co->tenant->id)->first();
        DB::table('tenant_integrations')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'kind' => 'email', 'provider' => 'simulated', 'settings' => json_encode(['from_email' => 'citas@empresa.test', 'from_name' => 'Empresa']), 'created_at' => now(), 'updated_at' => now()]);
    });

    it('vuelve a mandar el aviso y lo anota en el historial', function () {
        $antes = DB::table('messages')->where('tenant_id', $this->co->tenant->id)->where('kind', 'quote_sent')->count();

        $respuesta = $this->as($this->co->owner)->postJson("/api/quotes/{$this->quote->id}/resend")->assertOk()->assertJsonPath('sent', true)->json();
        $this->assertContrato($respuesta, 'presupuestos', 'QuoteResent');

        expect(DB::table('messages')->where('tenant_id', $this->co->tenant->id)->where('kind', 'quote_sent')->count())->toBe($antes + 1)
            ->and(DB::table('quote_status_history')->where('quote_id', $this->quote->id)->where('note', 'Presupuesto reenviado al cliente.')->exists())->toBeTrue();
    });

    it('un borrador no se reenvía', function () {
        DB::table('quotes')->where('id', $this->quote->id)->update(['status' => 'draft']);

        $this->as($this->co->owner)->postJson("/api/quotes/{$this->quote->id}/resend")->assertStatus(422)->assertJsonValidationErrors('quote');
    });

    it('recepción sin permiso de editar presupuestos no puede reenviar', function () {
        $caja = $this->staff($this->co, 'cashier');

        $this->as($caja)->postJson("/api/quotes/{$this->quote->id}/resend")->assertForbidden();
    });
});

describe('reglas del rubro desde el catálogo', function () {
    it('la consola recibe el catálogo completo, con las reglas propias del rubro', function () {
        $catalogo = $this->as(pcAdmin())->getJson('/api/admin/business-type-rules')->assertOk()->json();
        $claves = collect($catalogo['rules'])->pluck('key');

        expect($claves->count())->toBeGreaterThan(90)
            ->and($claves->all())->toContain('customers.clinical_fields', 'booking.require_deposit', 'loyalty.points_enabled', 'waitlist.enabled')
            ->and($claves->duplicates()->all())->toBe([]);

        $this->as($this->co->owner)->getJson('/api/admin/business-type-rules')->assertForbidden();
    });

    it('rechaza una regla que no existe o un valor fuera de rango y guarda las válidas', function () {
        $admin = pcAdmin();
        $type = DB::table('business_types')->first();

        $this->as($admin)->putJson("/api/admin/business-types/{$type->id}", ['default_rules' => ['inventada.regla' => true]])->assertStatus(422)->assertJsonValidationErrors('default_rules.inventada.regla');
        $this->as($admin)->putJson("/api/admin/business-types/{$type->id}", ['default_rules' => ['cancel.window_hours' => -5]])->assertStatus(422);

        $this->as($admin)->putJson("/api/admin/business-types/{$type->id}", ['default_rules' => ['customers.clinical_fields' => true, 'agenda.waitlist_auto' => false, 'cancel.window_hours' => 12]])->assertOk();

        $guardadas = json_decode((string) DB::table('business_types')->where('id', $type->id)->value('default_rules'), true);
        expect($guardadas)->toMatchArray(['customers.clinical_fields' => true, 'waitlist.enabled' => false, 'cancel.window_hours' => 12]);
    });

    it('las reglas de todos los rubros de fábrica pasan la validación del catálogo', function () {
        foreach (DB::table('business_types')->get(['slug', 'default_rules']) as $type) {
            $reglas = json_decode((string) $type->default_rules, true) ?: [];
            $esperadas = collect($reglas)->filter(fn ($v) => $v !== null && $v !== '')->mapWithKeys(fn ($v, $k) => [RuleCatalog::storedKey($k) => $v])->all();
            expect(RuleCatalog::validateTemplate($reglas))->toEqual($esperadas);
        }
    });
});

describe('aviso al programar o anular el borrado de una empresa', function () {
    it('la dueña recibe el aviso en su panel con la fecha y cómo anularlo, y otro al anularlo', function () {
        $admin = pcAdmin();
        DB::table('platform_settings')->updateOrInsert(['key' => 'support_email'], ['value' => json_encode('soporte@plataforma.test'), 'updated_at' => now(), 'created_at' => now()]);
        Tests\TestCase::forgetCaches();

        $this->as($admin)->deleteJson("/api/tenants/{$this->co->tenant->id}", ['reason' => 'Lo pidió la dueña por correo', 'confirm_name' => $this->co->tenant->name])->assertOk();

        $aviso = DB::table('user_notifications')->where('user_id', $this->co->owner->id)->where('type', 'tenant.deletion_scheduled')->first();
        expect($aviso)->not->toBeNull()->and($aviso->body)->toContain('soporte@plataforma.test')->and($aviso->body)->toContain('anulamos el borrado');

        $this->as($admin)->postJson("/api/tenants/{$this->co->tenant->id}/deletion/cancel", ['reason' => 'Se arrepintió y quiere seguir'])->assertOk();

        expect(DB::table('user_notifications')->where('user_id', $this->co->owner->id)->where('type', 'tenant.deletion_canceled')->exists())->toBeTrue();
    });
});

describe('tope de SMS por plan', function () {
    beforeEach(function () {
        Sms::forget();
        DB::table('tenant_integrations')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'kind' => 'sms', 'provider' => 'simulated', 'mode' => 'simulated',
            'settings' => json_encode([]), 'created_at' => now(), 'updated_at' => now(),
        ]);
        Sms::forget();
        $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
        DB::table('customers')->where('id', $this->clienta->id)->update(['phone' => '+51987654321', 'email' => null]);
        DB::table('customer_consents')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'customer_id' => $this->clienta->id, 'channel' => 'sms', 'granted' => true, 'source' => 'prueba', 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->clienta->refresh();
        $this->aviso = fn () => Messaging::store($this->co->tenant, ['kind' => 'reminder', 'customer' => $this->clienta, 'subject' => 'Recordatorio', 'body' => '<p>Hola</p>', 'dedupe_key' => 'pc:' . Str::random(6), 'user' => null]);
    });

    it('con el tope de fábrica (0) no sale ningún SMS', function () {
        expect(MessageQuota::limit($this->co->tenant, 'sms'))->toBe(0)
            ->and(($this->aviso)()->channel)->toBe('email');
    })->skip(fn () => !Sms::ready(), 'Falta la tabla de integraciones con SMS');

    it('al llegar al tope deja de mandar SMS y avisa a la empresa', function () {
        pcPlanLimits($this->co, ['sms_month' => 1]);

        $primero = ($this->aviso)();
        expect($primero->channel)->toBe('sms');
        Messaging::process($this->co->tenant->id);

        expect(($this->aviso)()->channel)->toBe('email')
            ->and(DB::table('user_notifications')->where('user_id', $this->co->owner->id)->where('type', 'plan.limit')->where('title', 'like', '%SMS%')->exists())->toBeTrue();
    })->skip(fn () => !Sms::ready(), 'Falta la tabla de integraciones con SMS');

    it('un plan nuevo de la consola nace con 0 SMS y se puede cambiar', function () {
        $admin = pcAdmin();
        $nombre = 'Plan SMS ' . Str::random(4);
        $this->as($admin)->postJson('/api/saas-plans', [
            'name' => $nombre, 'price_monthly' => 10, 'price_yearly' => 100, 'currency' => 'PEN', 'status' => 'active', 'limits' => ['users' => 2],
        ])->assertCreated();
        $plan = (array) DB::table('saas_plans')->where('name', $nombre)->first();

        expect(json_decode((string) $plan['limits'], true)['sms_month'])->toBe(0);

        $this->as($admin)->putJson("/api/saas-plans/{$plan['id']}", ['limits' => ['users' => 2, 'sms_month' => 300]])->assertOk();
        expect(json_decode((string) DB::table('saas_plans')->where('id', $plan['id'])->value('limits'), true)['sms_month'])->toBe(300);

        $this->as($admin)->putJson("/api/saas-plans/{$plan['id']}", ['limits' => ['sms_month' => -3]])->assertStatus(422);
    });
});

describe('observaciones del cliente según el rubro', function () {
    beforeEach(function () {
        $this->clienta = $this->customer($this->co->tenant, 'Toby', 'Pérez');
        DB::table('customers')->where('id', $this->clienta->id)->update(['medical_notes' => 'Muerde al cortarle las uñas']);
    });

    it('en un rubro sin datos clínicos recepción y caja ven y editan las observaciones', function (string $rol) {
        $this->setRules($this->co->tenant, ['customers.clinical_fields' => false]);
        $persona = $this->staff($this->co, $rol);

        $this->as($persona)->getJson("/api/customers/{$this->clienta->id}")->assertOk()->assertJsonPath('customer.medical_notes', 'Muerde al cortarle las uñas');
    })->with(['reception', 'cashier']);

    it('en un rubro de salud recepción no las ve', function () {
        $this->setRules($this->co->tenant, ['customers.clinical_fields' => true]);
        $recep = $this->staff($this->co, 'reception');

        expect($this->as($recep)->getJson("/api/customers/{$this->clienta->id}")->assertOk()->json('customer'))->not->toHaveKey('medical_notes');
    });

    it('en un rubro sin datos clínicos recepción puede cambiarlas', function () {
        $this->setRules($this->co->tenant, ['customers.clinical_fields' => false]);
        $recep = $this->staff($this->co, 'reception');

        $this->as($recep)->putJson("/api/customers/{$this->clienta->id}", ['first_name' => 'Toby', 'last_name' => 'Pérez', 'medical_notes' => 'Muerde; usar bozal'])->assertOk();

        expect(DB::table('customers')->where('id', $this->clienta->id)->value('medical_notes'))->toBe('Muerde; usar bozal');
    });
});
