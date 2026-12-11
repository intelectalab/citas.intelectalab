<?php

use App\Http\Controllers\Api\CareRecordController;
use App\Models\CareRecord;
use App\Models\Recall;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function clientes3Firma(int $ancho = 300, int $alto = 100): string
{
    $imagen = imagecreatetruecolor($ancho, $alto);
    imagefill($imagen, 0, 0, imagecolorallocate($imagen, 255, 255, 255));
    imageline($imagen, 10, 50, $ancho - 10, 60, imagecolorallocate($imagen, 0, 0, 0));
    ob_start();
    imagepng($imagen);

    return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
}

describe('141: firma del cliente en la ficha', function () {
    beforeEach(function () {
        $this->co = $this->company(['business' => 'medical']);
        $this->servicio = $this->servicePriced($this->co->tenant, 120, 'Consulta');
        $this->doctora = $this->professional($this->co, 'Elena Ruiz');
        $this->paciente = $this->customer($this->co->tenant, 'Mario', 'Salas');
        $this->plantilla = (string) Str::uuid();
        DB::table('record_templates')->insert([
            'id' => $this->plantilla, 'tenant_id' => $this->co->tenant->id, 'name' => 'Consulta general',
            'fields' => json_encode([['key' => 'motivo', 'label' => 'Motivo', 'type' => 'textarea', 'required' => false]]),
            'consent_text' => 'Acepto el tratamiento.',
        ]);
        DB::table('record_template_services')->insert(['tenant_id' => $this->co->tenant->id, 'record_template_id' => $this->plantilla, 'service_id' => $this->servicio->id]);
        $this->cita = $this->book($this->co, $this->paciente, $this->servicio, $this->doctora, $this->at($this->co->tenant, '09:00'))->assertCreated()->json('id');
        $this->ficha = $this->as($this->doctora->user)
            ->putJson("/api/appointments/{$this->cita}/record", ['data' => ['motivo' => 'Dolor'], 'consent_accepted' => true])
            ->assertOk()->json('id');
    });

    it('guarda la firma dibujada, se puede ver y sale en el PDF', function () {
        $this->as($this->doctora->user)->getJson("/api/appointments/{$this->cita}/record")
            ->assertJsonPath('record.can_customer_sign', true)
            ->assertJsonPath('record.customer_signed_at', null);

        $respuesta = $this->as($this->doctora->user)->putJson("/api/care-records/{$this->ficha}/customer-signature", ['signature' => clientes3Firma()])->assertOk();
        expect($respuesta->json('customer_signed_at'))->not->toBeNull();
        $this->assertContrato($respuesta->json(), 'fichas', 'CareRecord');

        $ficha = CareRecord::find($this->ficha);
        expect(\App\Support\Files::disk()->exists($ficha->customer_signature_path))->toBeTrue();
        expect(CareRecordController::customerSignatureImage($ficha))->toStartWith('data:image/png;base64,');

        $this->as($this->doctora->user)->get("/api/care-records/{$this->ficha}/customer-signature")->assertOk();
        $this->as($this->doctora->user)->get("/api/care-records/{$this->ficha}/pdf")->assertOk();

        $html = view('records._record', [
            'record' => $this->as($this->doctora->user)->getJson("/api/care-records/{$this->ficha}")->json(),
            'values' => ['motivo' => 'Dolor'],
            'signer' => ['image' => null, 'license' => null, 'customer_image' => CareRecordController::customerSignatureImage($ficha)],
            'client' => 'Paciente', 'pro' => 'Doctor', 'dependentLabel' => 'Dependiente', 'color' => '#000000', 'company' => 'Clínica', 'document' => \App\Support\Documents::forPdf($this->co->tenant),
        ])->render();
        expect($html)->toContain('data:image/png;base64,')->toContain('Firmó el');
    });

    it('rechaza lo que no es una firma', function () {
        $this->as($this->doctora->user)->putJson("/api/care-records/{$this->ficha}/customer-signature", ['signature' => 'hola'])
            ->assertStatus(422)->assertJsonValidationErrors('signature');
        $this->as($this->doctora->user)->putJson("/api/care-records/{$this->ficha}/customer-signature", ['signature' => clientes3Firma(10, 5)])
            ->assertStatus(422);
    });

    it('en borrador se puede quitar; con la ficha firmada ya no se cambia ni se quita', function () {
        $this->as($this->doctora->user)->putJson("/api/care-records/{$this->ficha}/customer-signature", ['signature' => clientes3Firma()])->assertOk();
        $ruta = CareRecord::find($this->ficha)->customer_signature_path;

        $this->as($this->doctora->user)->deleteJson("/api/care-records/{$this->ficha}/customer-signature")->assertOk()->assertJsonPath('customer_signed_at', null);
        expect(\App\Support\Files::disk()->exists($ruta))->toBeFalse();

        $this->as($this->doctora->user)->putJson("/api/care-records/{$this->ficha}/customer-signature", ['signature' => clientes3Firma()])->assertOk();
        $this->as($this->doctora->user)->putJson("/api/appointments/{$this->cita}/record", ['data' => ['motivo' => 'Dolor'], 'consent_accepted' => true, 'sign' => true])->assertOk();

        $this->as($this->doctora->user)->putJson("/api/care-records/{$this->ficha}/customer-signature", ['signature' => clientes3Firma()])->assertStatus(422);
        $this->as($this->doctora->user)->deleteJson("/api/care-records/{$this->ficha}/customer-signature")->assertStatus(422);
        expect(CareRecord::find($this->ficha)->customer_signature_path)->not->toBeNull();
    });
});

describe('205 y 330: controles cerrados con fecha de cierre y orden por dos criterios', function () {
    beforeEach(function () {
        $this->co = $this->company();
        $this->ana = $this->customer($this->co->tenant, 'Ana', 'Alva');
        $this->zoe = $this->customer($this->co->tenant, 'Zoe', 'Zapata');
        $this->control = fn (object $cliente, string $etiqueta, int $dias) => $this->as($this->co->owner)->postJson('/api/recalls', [
            'customer_id' => $cliente->id, 'label' => $etiqueta, 'due_date' => now()->addDays($dias)->format('Y-m-d'),
        ])->assertCreated()->json('id');
    });

    it('al cerrar guarda la fecha de cierre, al reabrir la quita y se filtra por ella', function () {
        $viejo = ($this->control)($this->ana, 'Control A', 10);
        $nuevo = ($this->control)($this->zoe, 'Control B', 10);

        $this->as($this->co->owner)->postJson("/api/recalls/{$viejo}/status", ['status' => Recall::CANCELLED])->assertOk();
        $this->as($this->co->owner)->postJson("/api/recalls/{$nuevo}/status", ['status' => Recall::DONE])->assertOk();
        expect(Recall::find($viejo)->closed_at)->not->toBeNull();

        Recall::whereKey($viejo)->update(['closed_at' => now()->subDays(40)]);

        $hoy = now('America/Lima')->format('Y-m-d');
        $pagina = $this->as($this->co->owner)->getJson("/api/recalls?view=closed&page=1&closed_at_from={$hoy}&closed_at_to={$hoy}")->assertOk();
        expect(collect($pagina->json('data'))->pluck('id')->all())->toBe([$nuevo]);
        expect($pagina->json('data.0.closed_at'))->toStartWith($hoy);

        $todos = $this->as($this->co->owner)->getJson('/api/recalls?view=closed&page=1')->assertOk();
        expect(collect($todos->json('data'))->pluck('id')->all())->toBe([$nuevo, $viejo]);

        $this->as($this->co->owner)->postJson("/api/recalls/{$viejo}/status", ['status' => Recall::PENDING])->assertOk();
        expect(Recall::find($viejo)->closed_at)->toBeNull();
    });

    it('ordena por una fecha y, dentro de la misma fecha, por el nombre', function () {
        $zoe = ($this->control)($this->zoe, 'Control Z', 5);
        $ana = ($this->control)($this->ana, 'Control A', 5);
        $luego = ($this->control)($this->ana, 'Control tarde', 9);

        $orden = fn (string $extra) => collect($this->as($this->co->owner)->getJson("/api/recalls?view=open&page=1&sort=due_date&dir=asc{$extra}")->assertOk()->json('data'))->pluck('id')->all();

        expect($orden('&then=customer&then_dir=asc'))->toBe([$ana, $zoe, $luego]);
        expect($orden('&then=customer&then_dir=desc'))->toBe([$zoe, $ana, $luego]);
        expect($orden('&then=due_date&then_dir=desc')[2])->toBe($luego);
    });

    it('el segundo criterio también vale en la lista de clientes', function () {
        $this->customer($this->co->tenant, 'Ana', 'Zevallos');
        $nombres = collect($this->as($this->co->owner)->getJson('/api/customers?page=1&sort=first_name&dir=asc&then=document&then_dir=asc&search=Ana')->assertOk()->json('data'))->pluck('last_name')->all();

        expect($nombres)->toContain('Alva')->toContain('Zevallos');
    });
});

describe('251: especialidades', function () {
    beforeEach(function () {
        $this->co = $this->company();
        $this->pro = $this->professional($this->co, 'Rosa Díaz');
    });

    it('se renombran, no se repiten y al eliminarlas se quitan de los profesionales', function () {
        $id = $this->as($this->co->owner)->postJson('/api/specialties', ['name' => 'Ortodoncia'])->assertCreated()->json('id');
        $this->as($this->co->owner)->postJson('/api/specialties', ['name' => ' ortodoncia '])->assertStatus(422)->assertJsonValidationErrors('name');
        DB::table('professional_specialties')->insert(['tenant_id' => $this->co->tenant->id, 'professional_id' => $this->pro->id, 'specialty_id' => $id]);

        $lista = $this->as($this->co->owner)->getJson('/api/specialties')->assertOk();
        expect($lista->json('0.professionals_count'))->toBe(1);
        $this->assertContrato($lista->json('0'), 'configuracion', 'Specialty');

        $this->as($this->co->owner)->putJson("/api/specialties/{$id}", ['name' => 'Ortodoncia infantil'])->assertOk()->assertJsonPath('name', 'Ortodoncia infantil');
        expect(DB::table('audit_events')->where('action', 'specialty.renamed')->exists())->toBeTrue();

        $otra = $this->as($this->co->owner)->postJson('/api/specialties', ['name' => 'Endodoncia'])->assertCreated()->json('id');
        $this->as($this->co->owner)->putJson("/api/specialties/{$otra}", ['name' => 'ORTODONCIA INFANTIL'])->assertStatus(422);

        $this->as($this->co->owner)->deleteJson("/api/specialties/{$id}")->assertOk()->assertJsonPath('professionals', 1);
        expect(DB::table('professional_specialties')->where('professional_id', $this->pro->id)->count())->toBe(0);
        expect(DB::table('specialties')->where('id', $id)->exists())->toBeFalse();
    });
});

describe('453: enviar cupón y ver quién lo usó', function () {
    beforeEach(function () {
        $this->co = $this->company(['modules_off' => []]);
        $this->openCash($this->co);
        $this->corte = $this->servicePriced($this->co->tenant, 100, 'Corte');
        $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Paredes');
        $this->otra = $this->customer($this->co->tenant, 'Marta', 'Rojas');
        DB::table('customers')->whereIn('id', [$this->clienta->id, $this->otra->id])->update(['email' => DB::raw("lower(last_name) || '@correo.test'")]);
        DB::table('tenant_integrations')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'kind' => 'email', 'provider' => 'simulated', 'mode' => 'simulated',
            'settings' => json_encode(['from_address' => 'citas@empresa.test', 'from_name' => 'Empresa']), 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('customer_consents')->insert(['tenant_id' => $this->co->tenant->id, 'customer_id' => $this->clienta->id, 'channel' => 'email', 'granted' => true, 'granted_at' => now()]);
        $this->cupon = $this->as($this->co->owner)->postJson('/api/coupons', ['code' => 'VERANO', 'discount_type' => 'percent', 'discount_value' => 10])->assertCreated()->json();
    });

    it('lo envía solo a quien aceptó promociones, con el código en el mensaje', function () {
        $respuesta = $this->as($this->co->owner)->postJson("/api/coupons/{$this->cupon['id']}/send", [
            'customer_ids' => [$this->clienta->id, $this->otra->id],
            'channel' => 'email',
            'subject' => 'Para ti, [Nombre]',
            'body' => 'Usa [Código] y ahorra [Descuento].',
        ])->assertOk();

        expect($respuesta->json('skipped'))->toHaveCount(1, json_encode($respuesta->json('skipped')));
        expect($respuesta->json('sent'))->toBe(1);
        expect($respuesta->json('skipped.0.name'))->toContain('Marta');
        $this->assertContrato($respuesta->json(), 'cupones', 'CouponSendResult');

        $mensaje = DB::table('messages')->where('entity_type', 'coupon')->where('entity_id', $this->cupon['id'])->first();
        expect($mensaje->customer_id)->toBe($this->clienta->id);
        expect($mensaje->subject)->toBe('Para ti, Lucía');
        expect($mensaje->body)->toContain('VERANO')->toContain('10 %');
    });

    it('muestra quién lo usó, cuánto se descontó y quién lo recibió y lo usó', function () {
        $this->as($this->co->owner)->postJson("/api/coupons/{$this->cupon['id']}/send", [
            'customer_ids' => [$this->clienta->id], 'channel' => 'email', 'subject' => 'Hola', 'body' => '[Código]',
        ])->assertOk();
        $venta = $this->sell($this->co, [['type' => 'service', 'id' => $this->corte->id]], ['customer_id' => $this->clienta->id, 'coupon_code' => 'VERANO']);

        $usos = $this->as($this->co->owner)->getJson("/api/coupons/{$this->cupon['id']}/uses")->assertOk();
        $this->assertContrato($usos->json(), 'cupones', 'CouponUses');
        expect($usos->json('uses.0.sale_code'))->toBe($venta['code']);
        expect($usos->json('uses.0.customer.name'))->toBe('Lucía Paredes');
        expect($usos->json('total_discount'))->toEqual(10);
        expect($usos->json('sent_and_used'))->toBe(1);
        expect($usos->json('sends'))->toHaveCount(1);
        expect($usos->json('template.body'))->toContain('[Código]');
    });

    it('no envía un cupón desactivado', function () {
        DB::table('coupons')->where('id', $this->cupon['id'])->update(['status' => 'inactive']);

        $this->as($this->co->owner)->postJson("/api/coupons/{$this->cupon['id']}/send", [
            'customer_ids' => [$this->clienta->id], 'channel' => 'email', 'subject' => 'Hola', 'body' => '[Código]',
        ])->assertStatus(422);
    });
});

describe('281: catálogo del rubro de los datos de ejemplo desde una sola fuente', function () {
    it('demo.sql ya no copia el catálogo: lo hace la aplicación', function () {
        $demo = file_get_contents(database_path('seeders/sql/demo.sql'));

        expect($demo)->not->toContain("template->'categories'")->not->toContain("template->'record_template'");
        expect($demo)->toContain(\Database\Seeders\DemoDataSeeder::CATALOG_MARK);
    });

    it('completa el catálogo sin repetir lo que la empresa ya tiene y une la ficha y los controles', function () {
        $co = $this->company(['business' => 'medical']);
        $tenant = $co->tenant->fresh('businessType');
        $plantilla = $tenant->businessType->template;
        $codigos = collect($plantilla['categories'])->flatMap(fn ($c) => collect($c['services'] ?? [])->pluck('code'))->filter()->values();

        DB::table('record_template_services')->where('tenant_id', $tenant->id)->delete();
        DB::table('record_templates')->where('tenant_id', $tenant->id)->delete();
        DB::table('services')->where('tenant_id', $tenant->id)->delete();
        DB::table('services')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'name' => 'Mi servicio propio', 'duration_minutes' => 30, 'price' => 10]);

        $resultado = \App\Support\BusinessTemplates::mergeCatalog($tenant, [$codigos->first()]);

        expect($resultado['services'])->toBe($codigos->count() - 1);
        expect(DB::table('services')->where('tenant_id', $tenant->id)->where('code', $codigos->first())->exists())->toBeFalse();
        expect(DB::table('services')->where('tenant_id', $tenant->id)->where('name', 'Mi servicio propio')->exists())->toBeTrue();

        if (!empty($plantilla['record_template'])) {
            expect(DB::table('record_templates')->where('tenant_id', $tenant->id)->where('name', $plantilla['record_template']['name'])->value('is_default'))->toBeTrue();
        }

        $segunda = \App\Support\BusinessTemplates::mergeCatalog($tenant);
        expect($segunda['services'])->toBe(1);
        expect($segunda['record_templates'])->toBe(0);
    });
});
