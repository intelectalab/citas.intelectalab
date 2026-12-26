<?php

use App\Models\PlatformSetting;
use App\Support\Marketplace;
use App\Support\MarketplaceReader;
use App\Support\Rls;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Rls/helpers.php';

beforeEach(function () {
    Storage::fake(\App\Support\Files::name());
    $this->co = $this->company(['name' => 'Barbería Don Lucho']);
    $this->slug = DB::table('tenants')->where('id', $this->co->tenant->id)->value('slug');
    DB::table('branches')->where('id', $this->co->branch->id)->update(['district' => 'Miraflores', 'address' => 'Av. Larco 345', 'phone' => '014445566']);
    $this->servicio = $this->servicePriced($this->co->tenant, 35, 'Corte clásico');
    DB::table('services')->where('id', $this->servicio->id)->update(['duration_minutes' => 40, 'online_booking' => true, 'requires_deposit' => false]);
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->clienta = $this->customer($this->co->tenant, 'Lucía', 'Mendoza Quispe');
    DB::table('customers')->where('id', $this->clienta->id)->update(['phone' => '999111222', 'email' => 'lucia.secreta@cliente.test', 'document_number' => '70112233']);

    $this->publicar = fn (bool $on = true, ?object $who = null) => $this->as($who ?? $this->co->owner)->putJson('/api/marketplace/publish', ['published' => $on, 'accept_terms' => true]);
    $this->ficha = fn () => DB::table('marketplace_listings')->where('tenant_ref', $this->co->tenant->id)->first();
    $this->atender = function (object $clienta, string $hora, int $nota, string $comentario, bool $permiso = true): string {
        $cita = $this->book($this->co, $clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, $hora))->assertCreated()->json();

        foreach (['confirmed', 'checked_in', 'in_progress', 'completed'] as $fase) {
            $this->as($this->co->owner)->postJson("/api/appointments/{$cita['id']}/status", ['status' => $fase])->assertOk();
        }

        $encuesta = DB::table('surveys')->where('appointment_id', $cita['id'])->first();
        expect($encuesta)->not->toBeNull();
        $this->postJson("/api/public/surveys/{$encuesta->token}", ['score' => $nota, 'comment' => $comentario, 'publish_consent' => $permiso])->assertOk();

        return $encuesta->id;
    };
    config(['marketplace.open_listings' => 1]);
    $this->abrirBuscador = fn (bool $open = true) => PlatformSetting::put(['marketplace' => ['search_open' => $open]]);
});

afterEach(function () {
    superRole();
    Rls::clear();
    MarketplaceReader::forget();
});

describe('publicar la ficha', function () {
    it('es voluntario: sin encender el interruptor no hay ficha', function () {
        expect(($this->ficha)())->toBeNull();
        $this->getJson("/api/public/marketplace/listings/{$this->slug}")->assertNotFound();
    });

    it('pide aceptar las condiciones y que la página de reservas esté lista', function () {
        $this->as($this->co->owner)->putJson('/api/marketplace/publish', ['published' => true])->assertStatus(422)->assertJsonValidationErrors('accept_terms');

        DB::table('branches')->where('id', $this->co->branch->id)->update(['district' => null]);
        ($this->publicar)()->assertStatus(422)->assertJsonValidationErrors('published');
        expect(($this->ficha)())->toBeNull();
    });

    it('al encenderlo copia nombre, rubro, distrito, servicios con precio desde y profesionales', function () {
        ($this->publicar)()->assertOk()->assertJsonPath('published', true)->assertJsonPath('visible', true);

        $data = $this->getJson("/api/public/marketplace/listings/{$this->slug}")->assertOk()->json();

        expect($data['listing']['name'])->toBe('Barbería Don Lucho')
            ->and($data['listing']['locations'][0]['district'])->toBe('Miraflores')
            ->and($data['listing']['booking_path'])->toBe("/reservar/{$this->slug}?origen=marketplace")
            ->and(collect($data['services'])->firstWhere('name', 'Corte clásico')['price_from'])->toEqual(35)
            ->and(collect($data['professionals'])->pluck('name'))->toContain('Ana Torres')
            ->and($data['phone'])->toBe('014445566');
    });

    it('la ficha dice si el cliente puede crear su cuenta solo', function () {
        ($this->publicar)()->assertOk();
        $this->getJson("/api/public/marketplace/listings/{$this->slug}")->assertOk()->assertJsonPath('portal_signup', true);

        DB::table('tenant_settings')->updateOrInsert(['tenant_id' => $this->co->tenant->id], ['allow_customer_signup' => false]);
        $this->getJson("/api/public/marketplace/listings/{$this->slug}")->assertOk()->assertJsonPath('portal_signup', false);
    });

    it('si cambia un precio, la ficha se actualiza sola', function () {
        ($this->publicar)()->assertOk();
        $this->as($this->co->owner);
        \App\Models\Service::find($this->servicio->id)->forceFill(['price' => 40])->save();

        expect((float) DB::table('marketplace_services')->where('service_ref', $this->servicio->id)->value('price_from'))->toEqual(40.0);
    });

    it('al apagarlo la ficha desaparece y al despublicar la página de reservas también', function () {
        ($this->publicar)()->assertOk();
        ($this->publicar)(false)->assertOk()->assertJsonPath('visible', false);
        expect(($this->ficha)())->toBeNull();

        ($this->publicar)()->assertOk();
        $this->as($this->co->owner)->putJson('/api/booking-page/publish', ['published' => false])->assertOk();
        Marketplace::project($this->co->tenant->id);
        expect(($this->ficha)())->toBeNull();
    });

    it('recepción ve la ficha pero no puede publicarla', function () {
        $recepcion = $this->staff($this->co, 'reception');
        $this->as($recepcion)->getJson('/api/marketplace')->assertOk();
        ($this->publicar)(true, $recepcion)->assertForbidden();
    });

    it('el número de fotos depende del plan', function () {
        DB::table('saas_plans')->where('id', self::PLAN_EMPRESARIAL)->update(['limits' => DB::raw("limits || '{\"marketplace_photos\": 2}'::jsonb")]);

        foreach ([1, 2] as $n) {
            $this->as($this->co->owner)->post('/api/marketplace/photos', ['photo' => UploadedFile::fake()->image("foto{$n}.jpg")], ['Accept' => 'application/json'])->assertCreated();
        }
        $this->as($this->co->owner)->post('/api/marketplace/photos', ['photo' => UploadedFile::fake()->image('foto3.jpg')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('photo');
    });

    it('si cambia la dirección, la ficha vieja lleva a la nueva', function () {
        ($this->publicar)()->assertOk();
        $this->as($this->co->owner)->putJson('/api/booking-page/slug', ['slug' => 'don-lucho-barberia'])->assertOk();
        Marketplace::project($this->co->tenant->id);

        $this->getJson("/api/public/marketplace/listings/{$this->slug}")->assertOk()->assertJsonPath('redirect', 'don-lucho-barberia');
        $this->getJson('/api/public/marketplace/listings/don-lucho-barberia')->assertOk()->assertJsonPath('listing.slug', 'don-lucho-barberia');
    });
});

describe('nunca salen datos de clientes, citas ni ventas', function () {
    it('las tablas del catálogo no tienen columnas para datos personales ni aislamiento por empresa', function () {
        foreach (Marketplace::COLUMNS as $table => $columns) {
            $actual = DB::table('information_schema.columns')->where('table_schema', DB::raw('current_schema()'))->where('table_name', $table)->pluck('column_name')->sort()->values()->all();
            expect($actual)->toBe(collect($columns)->sort()->values()->all(), "La tabla {$table} cambió: revisa que no reciba datos de clientes, citas ni ventas.");

            foreach ($actual as $column) {
                expect($column)->not->toMatch('/^(tenant_id|customer|first_name|last_name|email|document|dni|ruc|birth|password|token|total|amount|appointment|sale)/');
            }
        }
    });

    it('con clientes, citas, ventas y reseñas, nada personal llega al catálogo', function () {
        ($this->publicar)()->assertOk();
        ($this->atender)($this->clienta, '10:00', 10, 'Excelente corte, muy puntual');
        $this->openCash($this->co);
        $this->sell($this->co, [['type' => 'service', 'id' => $this->servicio->id]], ['customer_id' => $this->clienta->id]);
        Marketplace::project($this->co->tenant->id);

        $dump = json_encode(collect(array_keys(Marketplace::COLUMNS))->mapWithKeys(fn ($t) => [$t => DB::table($t)->get()])->all(), JSON_UNESCAPED_UNICODE);

        expect($dump)->toContain('Lucía M.')->toContain('Excelente corte')
            ->not->toContain('Mendoza')->not->toContain('Quispe')
            ->not->toContain('999111222')->not->toContain('lucia.secreta')->not->toContain('70112233')
            ->not->toContain($this->clienta->id);

        foreach (DB::table('appointments')->where('tenant_id', $this->co->tenant->id)->pluck('id') as $id) {
            expect($dump)->not->toContain($id);
        }
        foreach (DB::table('sales')->where('tenant_id', $this->co->tenant->id)->pluck('id') as $id) {
            expect($dump)->not->toContain($id);
        }

        $public = $this->getJson("/api/public/marketplace/listings/{$this->slug}")->assertOk()->getContent();
        expect($public)->not->toContain('Mendoza')->not->toContain('999111222')->not->toContain('lucia.secreta')->not->toContain('70112233');
    });

    it('el rol del marketplace solo puede leer el catálogo', function () {
        ($this->publicar)()->assertOk();
        appRole();
        superRole();
        DB::statement('GRANT ' . MarketplaceReader::ROLE . ' TO erp_app_test');
        appRole();
        MarketplaceReader::forget();

        expect(MarketplaceReader::available())->toBeTrue();
        expect(MarketplaceReader::run(fn () => DB::table('marketplace_listings')->count()))->toBe(1);

        foreach (['customers', 'appointments', 'sales', 'surveys', 'tenant_settings', 'users'] as $table) {
            $code = null;
            try {
                MarketplaceReader::run(fn () => DB::table($table)->count());
            } catch (QueryException $e) {
                $code = (string) $e->getCode();
            }
            expect($code)->toBe('42501', "El rol del marketplace pudo leer {$table}.");
        }

        expect(DB::selectOne('select current_user as who')->who)->toBe('erp_app_test');
    });
});

describe('reseñas verificadas', function () {
    it('solo existe una reseña si hubo una cita atendida de ese cliente en ese negocio', function () {
        ($this->publicar)()->assertOk();
        $cita = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '11:00'))->assertCreated()->json();
        $this->as($this->co->owner)->postJson("/api/appointments/{$cita['id']}/status", ['status' => 'confirmed'])->assertOk();
        expect(DB::table('surveys')->where('appointment_id', $cita['id'])->exists())->toBeFalse();

        $falsa = (string) Str::uuid();
        DB::table('surveys')->insert([
            'id' => $falsa, 'tenant_id' => $this->co->tenant->id, 'appointment_id' => $cita['id'], 'customer_id' => $this->clienta->id,
            'token' => Str::random(40), 'status' => 'answered', 'send_at' => now(), 'expires_at' => now()->addDays(5),
            'answered_at' => now(), 'score' => 10, 'comment' => 'Reseña sin cita atendida', 'publish_consent' => true,
        ]);
        Marketplace::project($this->co->tenant->id);
        expect(DB::table('marketplace_reviews')->where('survey_ref', $falsa)->exists())->toBeFalse();

        $otra = $this->customer($this->co->tenant, 'Pedro', 'Ramos');
        $real = ($this->atender)($otra, '15:00', 9, 'Muy buen trato');
        Marketplace::project($this->co->tenant->id);

        $review = DB::table('marketplace_reviews')->where('survey_ref', $real)->first();
        expect($review)->not->toBeNull()->and($review->author)->toBe('Pedro R.')->and($review->stars)->toBe(5);
    });

    it('sin permiso del cliente no se muestra, y el negocio no puede esconderla en el marketplace', function () {
        ($this->publicar)()->assertOk();
        $sin = ($this->atender)($this->clienta, '10:00', 4, 'No me gustó la espera', false);
        $con = ($this->atender)($this->customer($this->co->tenant, 'Rosa', 'Huamán'), '15:00', 3, 'Llegué y no había nadie');

        $this->as($this->co->owner)->putJson("/api/surveys/{$con}/publish", ['published' => false]);
        Marketplace::project($this->co->tenant->id);

        expect(DB::table('marketplace_reviews')->where('survey_ref', $sin)->exists())->toBeFalse()
            ->and(DB::table('marketplace_reviews')->where('survey_ref', $con)->whereNull('hidden_at')->exists())->toBeTrue();
        expect((int) ($this->ficha)()->rating_count)->toBe(2);
    });

    it('un negocio sin el módulo de Encuestas igual invita a reseñar si está en el marketplace', function () {
        $co = $this->company(['plan' => self::PLAN_EMPRESARIAL, 'modules_off' => ['surveys']]);
        expect(\App\Support\Surveys::enabled($co->tenant->fresh(['settings'])))->toBeFalse();

        DB::table('tenant_settings')->where('tenant_id', $co->tenant->id)->update(['marketplace' => json_encode(['published' => true])]);
        $this->forgetCaches();
        expect(\App\Support\Surveys::enabled($co->tenant->fresh(['settings'])))->toBeTrue()
            ->and(\App\Support\Surveys::canPublish($co->tenant->fresh(['settings'])))->toBeTrue();
    });

    it('el negocio responde y reporta; la plataforma oculta la reseña', function () {
        ($this->publicar)()->assertOk();
        $id = ($this->atender)($this->clienta, '10:00', 2, 'Pésimo, nunca más');

        $this->as($this->co->owner)->putJson("/api/marketplace/reviews/{$id}/reply", ['reply' => 'Lamentamos lo ocurrido, Lucía. Te llamamos hoy.'])->assertOk();
        $this->as($this->co->owner)->postJson("/api/marketplace/reviews/{$id}/report", ['reason' => 'false', 'detail' => 'No reconocemos esta atención'])->assertCreated();
        Marketplace::project($this->co->tenant->id);

        $review = DB::table('marketplace_reviews')->where('survey_ref', $id)->first();
        expect($review->reply)->toBe('Lamentamos lo ocurrido, Lucía. Te llamamos hoy.');

        $admin = \App\Models\User::where('email', 'admin@tusaas.com')->first() ?? \App\Models\User::whereNull('tenant_id')->first();
        $panel = $this->as($admin)->getJson('/api/admin/marketplace')->assertOk()->json();
        expect(collect($panel['reports'])->firstWhere('tenant_id', $this->co->tenant->id)['review']['comment'])->toBe('Pésimo, nunca más');

        expect((int) ($this->ficha)()->rating_count)->toBe(1);
        $this->as($admin)->putJson("/api/admin/marketplace/reviews/{$review->id}/hide", ['hidden' => true, 'reason' => 'El negocio mostró que no hubo atención'])->assertOk();
        expect((int) ($this->ficha)()->rating_count)->toBe(0);
        expect(DB::table('marketplace_reviews')->where('id', $review->id)->value('hidden_at'))->not->toBeNull();
        expect(collect($this->getJson("/api/public/marketplace/listings/{$this->slug}")->json('reviews'))->pluck('id'))->not->toContain($review->id);
    });
});

describe('la reseña en el portal del cliente', function () {
    it('el cliente califica su cita atendida desde el portal y puede quitar su reseña cuando quiera', function () {
        ($this->publicar)()->assertOk();
        $cita = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '11:00'))->assertCreated()->json('id');
        $enPortal = fn () => collect($this->as($this->clienta)->getJson('/api/portal/overview')->assertOk()->json('appointments'))->firstWhere('id', $cita);

        expect($enPortal()['review'])->toBeNull();

        foreach (['confirmed', 'checked_in', 'in_progress', 'completed'] as $fase) {
            $this->as($this->co->owner)->postJson("/api/appointments/{$cita}/status", ['status' => $fase])->assertOk();
        }

        $pendiente = $enPortal()['review'];
        expect($pendiente['answered'])->toBeFalse();
        expect($pendiente['url'])->toStartWith('/encuesta/');

        $this->postJson('/api/public/surveys/' . substr($pendiente['url'], 10), ['score' => 10, 'comment' => 'Excelente corte', 'publish_consent' => true])->assertOk();
        $respondida = $enPortal()['review'];
        expect($respondida)->toMatchArray(['answered' => true, 'stars' => 5, 'comment' => 'Excelente corte', 'shown' => true, 'url' => null]);
        expect(DB::table('marketplace_reviews')->where('survey_ref', $respondida['id'])->exists())->toBeTrue();

        $otra = $this->customer($this->co->tenant, 'Otra', 'Clienta');
        $this->as($otra)->putJson("/api/portal/surveys/{$respondida['id']}/consent", ['consent' => false])->assertNotFound();

        $this->as($this->clienta)->putJson("/api/portal/surveys/{$respondida['id']}/consent", ['consent' => false])->assertOk();
        expect($enPortal()['review']['shown'])->toBeFalse();
        expect(DB::table('marketplace_reviews')->where('survey_ref', $respondida['id'])->exists())->toBeFalse();

        $this->as($this->clienta)->putJson("/api/portal/surveys/{$respondida['id']}/consent", ['consent' => true])->assertOk();
        expect(DB::table('marketplace_reviews')->where('survey_ref', $respondida['id'])->exists())->toBeTrue();
    });

    it('la encuesta avisa que la reseña también sale en la ficha del marketplace', function () {
        ($this->publicar)()->assertOk();
        $cita = $this->book($this->co, $this->clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, '12:00'))->assertCreated()->json('id');

        foreach (['confirmed', 'checked_in', 'in_progress', 'completed'] as $fase) {
            $this->as($this->co->owner)->postJson("/api/appointments/{$cita}/status", ['status' => $fase])->assertOk();
        }

        $token = DB::table('surveys')->where('appointment_id', $cita)->value('token');
        $this->getJson("/api/public/surveys/{$token}")->assertOk()->assertJson(['can_publish' => true, 'marketplace' => true]);
    });
});

describe('la foto de la reseña', function () {
    beforeEach(function () {
        $this->calificarConFoto = function (object $clienta, string $hora, $foto, bool $permiso = true) {
            $cita = $this->book($this->co, $clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, $hora))->assertCreated()->json('id');

            foreach (['confirmed', 'checked_in', 'in_progress', 'completed'] as $fase) {
                $this->as($this->co->owner)->postJson("/api/appointments/{$cita}/status", ['status' => $fase])->assertOk();
            }

            $encuesta = DB::table('surveys')->where('appointment_id', $cita)->first();

            return [$encuesta, $this->withHeaders(['Accept' => 'application/json'])->post("/api/public/surveys/{$encuesta->token}", ['score' => 10, 'comment' => 'Quedó perfecto, miren el resultado', 'publish_consent' => $permiso ? '1' : '0', 'photo' => $foto])];
        };
        $this->resena = fn () => collect($this->getJson("/api/public/marketplace/listings/{$this->slug}")->assertOk()->json('reviews'))->first();
    });

    it('el cliente adjunta una foto al calificar y sale en la ficha, en el panel del negocio y en su portal', function () {
        ($this->publicar)()->assertOk();
        [$encuesta, $respuesta] = ($this->calificarConFoto)($this->clienta, '10:00', UploadedFile::fake()->image('corte.jpg', 2400, 1200));
        $respuesta->assertOk()->assertJson(['photo' => true]);

        $path = DB::table('surveys')->where('id', $encuesta->id)->value('photo_path');
        expect($path)->toStartWith("care-records/{$this->co->tenant->id}/resenas/")->toEndWith('.jpg');
        $size = getimagesizefromstring(\App\Support\Files::disk()->get($path));
        expect(max($size[0], $size[1]))->toBe(\App\Support\ReviewPhoto::MAX_SIDE)->and($size['mime'])->toBe('image/jpeg');

        $foto = ($this->resena)()['photo'];
        expect($foto)->toContain('/api/public/marketplace/images/');
        $this->get(parse_url($foto, PHP_URL_PATH))->assertOk();
        expect($this->getJson("/api/public/marketplace/listings/{$this->slug}")->json('gallery'))->not->toContain($foto);

        $panel = collect($this->as($this->co->owner)->getJson('/api/marketplace/reviews')->assertOk()->json('items'))->firstWhere('id', $encuesta->id);
        expect($panel['photo'])->toBe("/marketplace/reviews/{$encuesta->id}/photo")->and($panel['photo_hidden'])->toBeFalse();
        $this->as($this->co->owner)->get("/api{$panel['photo']}")->assertOk();

        $portal = collect($this->as($this->clienta)->getJson('/api/portal/overview')->assertOk()->json('appointments'))->firstWhere('review.id', $encuesta->id);
        expect($portal['review'])->toMatchArray(['photo' => true, 'photo_hidden' => false]);
        $this->as($this->clienta)->get("/api/portal/surveys/{$encuesta->id}/photo")->assertOk();
        $this->as($this->customer($this->co->tenant, 'Otra', 'Persona'))->get("/api/portal/surveys/{$encuesta->id}/photo")->assertNotFound();
    });

    it('limita el tipo y el tamaño, y sin permiso de mostrar la reseña no guarda la foto', function () {
        ($this->publicar)()->assertOk();
        [, $pdf] = ($this->calificarConFoto)($this->clienta, '10:00', UploadedFile::fake()->create('documento.pdf', 100, 'application/pdf'));
        $pdf->assertStatus(422)->assertJsonValidationErrors(['photo' => 'JPG, PNG o WEBP']);

        [, $pesada] = ($this->calificarConFoto)($this->customer($this->co->tenant, 'Rosa', 'Huamán'), '11:00', UploadedFile::fake()->image('enorme.jpg')->size(6000));
        $pesada->assertStatus(422)->assertJsonValidationErrors(['photo' => '5 MB']);

        [$encuesta, $sinPermiso] = ($this->calificarConFoto)($this->customer($this->co->tenant, 'Pedro', 'Ramos'), '15:00', UploadedFile::fake()->image('corte.png', 400, 400), false);
        $sinPermiso->assertOk();
        expect(DB::table('surveys')->where('id', $encuesta->id)->value('photo_path'))->toBeNull()
            ->and(\App\Support\Files::disk()->allFiles("care-records/{$this->co->tenant->id}"))->toBe([]);
    });

    it('la plataforma oculta solo la foto: el comentario sigue y el negocio lo ve', function () {
        ($this->publicar)()->assertOk();
        [$encuesta] = ($this->calificarConFoto)($this->clienta, '10:00', UploadedFile::fake()->image('corte.jpg', 800, 600));
        $this->as($this->co->owner)->postJson("/api/marketplace/reviews/{$encuesta->id}/report", ['reason' => 'photo', 'detail' => 'La foto no es de nuestro local'])->assertCreated();
        $antes = ($this->resena)()['photo'];

        $admin = \App\Models\User::where('email', 'admin@tusaas.com')->first() ?? \App\Models\User::whereNull('tenant_id')->first();
        $reporte = collect($this->as($admin)->getJson('/api/admin/marketplace')->assertOk()->json('reports'))->firstWhere('tenant_id', $this->co->tenant->id);
        expect($reporte['review']['photo'])->toBe("/admin/marketplace/reviews/{$reporte['review']['id']}/photo")->and($reporte['review']['photo_hidden'])->toBeFalse();

        $this->as($admin)->putJson("/api/admin/marketplace/reviews/{$reporte['review']['id']}/photo", ['hidden' => true])->assertStatus(422);
        $this->as($admin)->putJson("/api/admin/marketplace/reviews/{$reporte['review']['id']}/photo", ['hidden' => true, 'reason' => 'No corresponde al servicio'])->assertOk();

        expect(($this->resena)())->toMatchArray(['comment' => 'Quedó perfecto, miren el resultado', 'photo' => null]);
        $this->get(parse_url($antes, PHP_URL_PATH))->assertNotFound();
        $this->as($admin)->get("/api{$reporte['review']['photo']}")->assertOk();

        Marketplace::project($this->co->tenant->id);
        expect(($this->resena)()['photo'])->toBeNull();
        expect(collect($this->as($this->co->owner)->getJson('/api/marketplace/reviews')->json('items'))->firstWhere('id', $encuesta->id)['photo_hidden'])->toBeTrue();
        expect(collect($this->as($this->clienta)->getJson('/api/portal/overview')->json('appointments'))->firstWhere('review.id', $encuesta->id)['review']['photo_hidden'])->toBeTrue();
        expect((int) ($this->ficha)()->rating_count)->toBe(1);

        $this->as($admin)->putJson("/api/admin/marketplace/reviews/{$reporte['review']['id']}/photo", ['hidden' => false])->assertOk();
        expect(($this->resena)()['photo'])->not->toBeNull();
    });

    it('el cliente agrega, cambia y quita la foto desde su portal; al borrar sus datos la foto se borra', function () {
        ($this->publicar)()->assertOk();
        $id = ($this->atender)($this->clienta, '10:00', 9, 'Muy buen trato');
        expect(($this->resena)()['photo'])->toBeNull();

        $this->as($this->customer($this->co->tenant, 'Otra', 'Persona'))->post("/api/portal/surveys/{$id}/photo", ['photo' => UploadedFile::fake()->image('a.jpg')], ['Accept' => 'application/json'])->assertNotFound();
        $this->as($this->clienta)->post("/api/portal/surveys/{$id}/photo", ['photo' => UploadedFile::fake()->image('a.jpg', 300, 300)], ['Accept' => 'application/json'])->assertCreated();
        $primera = DB::table('surveys')->where('id', $id)->value('photo_path');
        expect(($this->resena)()['photo'])->not->toBeNull();

        $this->as($this->clienta)->post("/api/portal/surveys/{$id}/photo", ['photo' => UploadedFile::fake()->image('b.webp', 300, 300)], ['Accept' => 'application/json'])->assertCreated();
        $segunda = DB::table('surveys')->where('id', $id)->value('photo_path');
        expect($segunda)->not->toBe($primera);
        expect(\App\Support\Files::disk()->exists($primera))->toBeFalse()->and(\App\Support\Files::disk()->exists($segunda))->toBeTrue();

        $this->as($this->clienta)->deleteJson("/api/portal/surveys/{$id}/photo")->assertOk();
        expect(DB::table('surveys')->where('id', $id)->value('photo_path'))->toBeNull()
            ->and(\App\Support\Files::disk()->exists($segunda))->toBeFalse()
            ->and(($this->resena)()['photo'])->toBeNull();

        $this->as($this->clienta)->putJson("/api/portal/surveys/{$id}/consent", ['consent' => false])->assertOk();
        $this->as($this->clienta)->post("/api/portal/surveys/{$id}/photo", ['photo' => UploadedFile::fake()->image('c.jpg')], ['Accept' => 'application/json'])->assertStatus(422);

        $this->as($this->clienta)->putJson("/api/portal/surveys/{$id}/consent", ['consent' => true])->assertOk();
        $this->as($this->clienta)->post("/api/portal/surveys/{$id}/photo", ['photo' => UploadedFile::fake()->image('d.jpg')], ['Accept' => 'application/json'])->assertCreated();
        $tercera = DB::table('surveys')->where('id', $id)->value('photo_path');

        \App\Support\CustomerRecords::anonymize($this->clienta->fresh());
        expect(DB::table('surveys')->where('id', $id)->value('photo_path'))->toBeNull()
            ->and(\App\Support\Files::disk()->exists($tercera))->toBeFalse();
    });

    it('la foto entra en los respaldos de la empresa', function () {
        ($this->publicar)()->assertOk();
        [$encuesta] = ($this->calificarConFoto)($this->clienta, '10:00', UploadedFile::fake()->image('corte.jpg', 500, 500));
        $path = DB::table('surveys')->where('id', $encuesta->id)->value('photo_path');

        $backup = new \App\Models\Backup();
        $backup->id = (string) Str::uuid();
        $backup->tenant_id = $this->co->tenant->id;
        $capturado = \App\Support\Backups\Attachments::capture($backup, "backups/{$this->co->tenant->id}/prueba");
        $manifiesto = \App\Support\Backups\Attachments::parse(\App\Support\Files::disk()->get($capturado['path']))['files'];

        expect(array_keys($manifiesto))->toContain('care-records/' . substr($path, strlen("care-records/{$this->co->tenant->id}/")));
    });
});

describe('reservas que llegan del marketplace', function () {
    it('marca el canal y distingue cliente nuevo de cliente de siempre', function () {
        ($this->publicar)()->assertOk();
        RateLimiter::clear('write|' . $this->slug . '|127.0.0.1');
        $datos = fn (array $extra) => $extra + [
            'service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'professional_id' => $this->ana->id,
            'accept_privacy' => true, 'request_key' => (string) Str::uuid(), 'channel' => 'marketplace', 'document_number' => '45678912',
        ];

        $nueva = $this->postJson("/api/public/booking/{$this->slug}/appointments", $datos(['starts_at' => $this->at($this->co->tenant, '10:00'), 'first_name' => 'Rosa', 'last_name' => 'Huamán', 'phone' => '987654321', 'email' => 'rosa@cliente.test']))->assertCreated()->json();
        $deSiempre = $this->postJson("/api/public/booking/{$this->slug}/appointments", $datos(['starts_at' => $this->at($this->co->tenant, '12:00'), 'first_name' => 'Lucía', 'last_name' => 'Mendoza Quispe', 'phone' => '999111222', 'email' => 'lucia.secreta@cliente.test', 'document_number' => '70112233']))->assertCreated()->json();

        expect(DB::table('appointments')->where('id', $nueva['id'])->first())->channel->toBe('marketplace')->new_customer->toBeTrue()
            ->and(DB::table('appointments')->where('id', $deSiempre['id'])->value('new_customer'))->toBeFalse();

        $this->as($this->co->owner)->getJson('/api/marketplace')->assertOk()
            ->assertJsonPath('stats.total', 2)->assertJsonPath('stats.new', 1)->assertJsonPath('stats.known', 1);
    });
});

describe('el buscador', function () {
    it('se abre solo al llegar a la meta y la plataforma puede cerrarlo', function () {
        $this->getJson('/api/public/marketplace/status')->assertOk()->assertJsonPath('search_open', false);
        $this->getJson('/api/public/marketplace/search?q=corte')->assertNotFound();

        ($this->publicar)()->assertOk();
        $this->forgetCaches();
        $this->getJson('/api/public/marketplace/status')->assertOk()->assertJsonPath('search_open', true);

        ($this->abrirBuscador)(false);
        $this->forgetCaches();
        $this->getJson('/api/public/marketplace/search?q=corte')->assertNotFound();
        $this->getJson("/api/public/booking/{$this->slug}")->assertOk()->assertJsonPath('marketplace_url', rtrim((string) config('app.frontend_url'), '/') . "/negocio/{$this->slug}");

        ($this->abrirBuscador)();
        $this->forgetCaches();
        $res = $this->getJson('/api/public/marketplace/search?q=corte&district=miraflores&day=6')->assertOk()->json();
        expect(collect($res['items'])->pluck('slug'))->toContain($this->slug)
            ->and($res['items'][0]['services'][0]['name'])->toBe('Corte clásico');

        $this->getJson('/api/public/marketplace/search?q=depilacion')->assertOk()->assertJsonPath('total', 0);
    });

    it('cuenta solo negocios publicados en Lima Moderna, sin suspendidos, y se cierra si baja de la meta', function () {
        config(['marketplace.open_listings' => 3]);
        $ficha = function (string $slug, string $distrito, string $estado = 'published') {
            $id = (string) Str::uuid();
            DB::table('marketplace_listings')->insert(['id' => $id, 'tenant_ref' => (string) Str::uuid(), 'slug' => $slug, 'name' => $slug, 'status' => $estado]);
            DB::table('marketplace_locations')->insert(['id' => (string) Str::uuid(), 'listing_id' => $id, 'branch_ref' => (string) Str::uuid(), 'name' => 'Sede', 'district' => $distrito, 'district_slug' => $distrito]);

            return $id;
        };
        $abierto = function () {
            $this->forgetCaches();

            return $this->getJson('/api/public/marketplace/status')->assertOk()->json('search_open');
        };

        $primera = $ficha('uno', 'miraflores');
        $ficha('dos', 'barranco');
        $ficha('fuera', 'comas');
        $suspendida = $ficha('suspendido', 'surquillo', 'suspended');
        expect($abierto())->toBeFalse();

        DB::table('marketplace_listings')->where('id', $suspendida)->update(['status' => 'published']);
        expect($abierto())->toBeTrue();

        ($this->abrirBuscador)(false);
        expect($abierto())->toBeFalse();
        ($this->abrirBuscador)();
        expect($abierto())->toBeTrue();

        DB::table('marketplace_listings')->where('id', $primera)->update(['status' => 'suspended']);
        expect($abierto())->toBeFalse();
    });

    it('la meta es de 30 negocios si nadie la cambia', function () {
        config(['marketplace' => require base_path('config/marketplace.php')]);
        expect(\App\Support\Marketplace::openListings())->toBe(30);
    });

    it('ordena por calificación ajustada: una sola reseña de 5 no gana a muchas de 4,8', function () {
        $uno = \App\Support\MarketplaceCatalog::score(5.0, 1, true, null);
        $muchas = \App\Support\MarketplaceCatalog::score(4.8, 80, true, null);
        $cerrado = \App\Support\MarketplaceCatalog::score(4.8, 80, false, null);
        $lejos = \App\Support\MarketplaceCatalog::score(4.8, 80, true, 9.0);
        $cerca = \App\Support\MarketplaceCatalog::score(4.8, 80, true, 0.5);

        expect($muchas)->toBeGreaterThan($uno)
            ->and($muchas)->toBeGreaterThan($cerrado)
            ->and($cerca)->toBeGreaterThan($lejos);
    });

    it('la plataforma puede suspender una ficha y el negocio lo ve', function () {
        ($this->publicar)()->assertOk();
        $admin = \App\Models\User::whereNull('tenant_id')->first();
        $this->as($admin)->putJson("/api/admin/marketplace/listings/{$this->co->tenant->id}/suspend", ['suspended' => true, 'reason' => 'Fotos que no son del local'])->assertOk();

        $this->getJson("/api/public/marketplace/listings/{$this->slug}")->assertNotFound();
        Marketplace::project($this->co->tenant->id);
        expect(($this->ficha)()->status)->toBe('suspended');
        $this->as($this->co->owner)->getJson('/api/marketplace')->assertOk()->assertJsonPath('suspended.reason', 'Fotos que no son del local');
    });
});
