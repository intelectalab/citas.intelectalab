<?php

use App\Support\Files;
use App\Support\Microsite;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/ayudas.php';

beforeEach(function () {
    Storage::fake(Files::name());
    $this->co = $this->company(['name' => 'Salón Brisa']);
    $this->slug = DB::table('tenants')->where('id', $this->co->tenant->id)->value('slug');
    $this->servicio = $this->servicePriced($this->co->tenant, 50, 'Balayage');
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->lucia = $this->customer($this->co->tenant, 'Lucía', 'Mendoza');
    encenderMicrositio($this->co);
    $this->subir = fn (array $datos = [], ?object $quien = null) => $this->as($quien ?? $this->co->owner)->post('/api/work-photos', $datos + ['professional_id' => $this->ana->id, 'after' => fotoConDatos('despues.jpg')], ['Accept' => 'application/json']);
    $this->publicas = fn () => $this->getJson("/api/public/booking/{$this->slug}/site")->assertOk()->json('works');
    $this->salud = function () {
        DB::table('tenants')->where('id', $this->co->tenant->id)->update(['business_type_id' => DB::table('business_types')->where('group', 'Salud y bienestar')->value('id')]);
        Microsite::forget($this->co->tenant->id);
    };
});

it('sin permiso de la persona no se publica, ni llamando directo ni escribiendo en la base', function () {
    ($this->subir)(['published' => '1'])->assertStatus(422)->assertJsonValidationErrors('published');
    $id = ($this->subir)()->assertCreated()->assertJsonPath('published', false)->json('id');
    $this->as($this->co->owner)->putJson("/api/work-photos/{$id}", ['published' => true])->assertJsonValidationErrors('published');
    $this->as($this->co->owner)->putJson("/api/work-photos/{$id}", ['published' => true, 'consent' => false])->assertJsonValidationErrors('published');
    expect(($this->publicas)())->toBe([]);
    $this->get("/api/public/work-photos/{$id}/after")->assertNotFound();
    expect(fn () => DB::transaction(fn () => DB::table('work_photos')->where('id', $id)->update(['published' => true])))->toThrow(QueryException::class);
});

it('con permiso se publica, guarda quién y cuándo, y sin datos escondidos', function () {
    $foto = ($this->subir)(['before' => fotoConDatos('antes.jpg'), 'service_id' => $this->servicio->id, 'customer_id' => $this->lucia->id, 'caption' => 'Rubio miel', 'consent' => '1', 'published' => '1'])->assertCreated()->json();
    expect($foto['consent_at'])->not->toBeNull()->and($foto['consent_by'])->not->toBeNull();
    $this->assertContrato($foto, 'micrositio', 'WorkPhoto');
    $this->assertContrato($this->as($this->co->owner)->getJson('/api/work-photos')->assertOk()->json(), 'micrositio', 'WorkPhotosPage');
    $publica = ($this->publicas)()[0];
    expect($publica)->toMatchArray(['caption' => 'Rubio miel', 'service' => 'Balayage', 'professional' => 'Ana Torres'])->and(json_encode($publica))->not->toContain('Lucía')->not->toContain($this->lucia->id);

    foreach (['before', 'after'] as $lado) {
        $respuesta = $this->get("/api/public/work-photos/{$foto['id']}/{$lado}")->assertOk();
        expect($respuesta->streamedContent())->not->toContain('GPS-LATITUD-SECRETA')->and($respuesta->headers->get('Cache-Control'))->toContain('max-age=300');
    }
    $this->get($foto['after'])->assertOk();
    $this->get(explode('?', $foto['after'])[0])->assertForbidden();
});

it('si la persona retira su permiso, deja de verse al momento', function () {
    $id = ($this->subir)(['consent' => '1', 'published' => '1'])->assertCreated()->json('id');
    expect(($this->publicas)())->toHaveCount(1);
    $this->as($this->co->owner)->putJson("/api/work-photos/{$id}", ['consent' => false])->assertOk()->assertJsonPath('published', false)->assertJsonPath('consent_at', null);
    expect(($this->publicas)())->toBe([]);
    $this->get("/api/public/work-photos/{$id}/after")->assertNotFound();
});

it('en salud exige a la persona que dio el permiso y no muestra servicio ni texto', function () {
    $antes = ($this->subir)(['consent' => '1', 'published' => '1'])->assertCreated()->json('id');
    ($this->salud)();
    expect(($this->publicas)())->toBe([]);
    $this->get("/api/public/work-photos/{$antes}/after")->assertNotFound();
    ($this->subir)(['consent' => '1', 'published' => '1'])->assertJsonValidationErrors('customer_id');
    ($this->subir)(['consent' => '1', 'published' => '1', 'customer_id' => $this->lucia->id, 'service_id' => $this->servicio->id, 'caption' => 'Ortodoncia de Lucía'])->assertCreated();
    expect(($this->publicas)())->toHaveCount(1)->and(($this->publicas)()[0])->toMatchArray(['caption' => null, 'service' => null]);
});

it('al cambiar de persona el permiso se registra de nuevo', function () {
    $foto = ($this->subir)(['consent' => '1', 'customer_id' => $this->lucia->id])->json();
    $this->travel(1)->hours();
    $otra = $this->customer($this->co->tenant, 'Rosa', 'Díaz');
    $cambio = $this->as($this->co->owner)->putJson("/api/work-photos/{$foto['id']}", ['customer_id' => $otra->id, 'consent' => true])->assertOk()->json();
    expect($cambio['consent_at'])->not->toBe($foto['consent_at']);
});

it('quien solo ve lo suyo no sube, ve ni cambia fotos de otra persona', function () {
    $usuario = $this->staff($this->co, 'professional');
    $propia = $this->professional($this->co, 'Beto Ruiz');
    DB::table('professionals')->where('id', $propia->id)->update(['user_id' => $usuario->id]);
    $ajena = ($this->subir)()->json('id');
    ($this->subir)([], $usuario)->assertStatus(422)->assertJsonValidationErrors('professional_id');
    $mia = ($this->subir)(['professional_id' => $propia->id], $usuario)->assertCreated()->json('id');
    expect(collect($this->as($usuario)->getJson('/api/work-photos')->assertOk()->json('items'))->pluck('id')->all())->toBe([$mia]);
    $this->as($usuario)->putJson("/api/work-photos/{$ajena}", ['caption' => 'x'])->assertNotFound();
    $this->as($usuario)->deleteJson("/api/work-photos/{$ajena}")->assertNotFound();
});

it('otra empresa no ve ni usa mis datos', function () {
    $id = ($this->subir)()->json('id');
    $otra = $this->company(['name' => 'Otra']);
    $suya = $this->professional($otra, 'Zoe');
    $this->as($otra->owner)->putJson("/api/work-photos/{$id}", ['caption' => 'x'])->assertNotFound();
    ($this->subir)(['professional_id' => $suya->id, 'customer_id' => $this->lucia->id], $otra->owner)->assertJsonValidationErrors('customer_id');
    ($this->subir)(['professional_id' => $this->ana->id], $otra->owner)->assertJsonValidationErrors('professional_id');
});

it('eliminar la foto o al cliente borra también los archivos', function () {
    $carpeta = "care-records/{$this->co->tenant->id}/trabajos";
    $id = ($this->subir)(['before' => fotoConDatos()])->json('id');
    expect(Files::disk()->allFiles($carpeta))->toHaveCount(4);
    $this->as($this->co->owner)->deleteJson("/api/work-photos/{$id}")->assertOk();
    expect(Files::disk()->allFiles($carpeta))->toBe([]);

    ($this->subir)(['customer_id' => $this->lucia->id])->assertCreated();
    $this->as($this->co->owner)->deleteJson("/api/customers/{$this->lucia->id}")->assertOk();
    expect(DB::table('work_photos')->count())->toBe(0)->and(Files::disk()->allFiles($carpeta))->toBe([]);

    $rosa = $this->customer($this->co->tenant, 'Rosa', 'Díaz');
    ($this->subir)(['customer_id' => $rosa->id])->assertCreated();
    \App\Support\CustomerRecords::anonymize($rosa);
    expect(DB::table('work_photos')->count())->toBe(0)->and(Files::disk()->allFiles($carpeta))->toBe([]);
});

it('pide la foto del resultado y no acepta otros archivos', function () {
    $this->as($this->co->owner)->postJson('/api/work-photos', ['professional_id' => $this->ana->id])->assertJsonValidationErrors('after');
    ($this->subir)(['after' => \Illuminate\Http\UploadedFile::fake()->create('nota.pdf', 10, 'application/pdf')])->assertJsonValidationErrors('after');
    ($this->subir)(['after' => \Illuminate\Http\UploadedFile::fake()->createWithContent('falsa.jpg', '<?php echo 1;')])->assertJsonValidationErrors('after');
});

it('la sesión dice quién atiende, para que el menú solo muestre las fotos a quien puede abrirlas', function () {
    $caja = $this->staff($this->co, 'cashier');
    $this->as($caja)->getJson('/api/user')->assertOk()->assertJsonPath('own_professional', false);
    $this->as($caja)->getJson('/api/work-photos')->assertForbidden();
    $persona = $this->staff($this->co, 'professional');
    DB::table('professionals')->where('id', $this->ana->id)->update(['user_id' => $persona->id]);
    $this->as($persona)->getJson('/api/user')->assertOk()->assertJsonPath('own_professional', true);
    $this->as($persona)->getJson('/api/work-photos')->assertOk();
});
