<?php

use App\Models\User;
use App\Support\Files;
use App\Support\Microsite;
use App\Support\ReviewLinks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/ayudas.php';

beforeEach(function () {
    Storage::fake(Files::name());
    $this->co = $this->company(['name' => 'Salón Brisa']);
    $this->slug = DB::table('tenants')->where('id', $this->co->tenant->id)->value('slug');
    $this->servicio = $this->servicePriced($this->co->tenant, 50, 'Corte');
    DB::table('services')->where('id', $this->servicio->id)->update(['online_booking' => true, 'duration_minutes' => 30]);
    $this->ana = $this->professional($this->co, 'Ana Torres');
    $this->lucia = $this->customer($this->co->tenant, 'Lucía', 'Mendoza Quispe');
    DB::table('customers')->where('id', $this->lucia->id)->update(['phone' => '999111222', 'email' => 'lucia@cliente.test']);
    encenderMicrositio($this->co);
    $this->admin = User::where('email', 'admin@tusaas.com')->first() ?? User::whereNull('tenant_id')->first();
    $this->sitio = fn () => $this->getJson("/api/public/booking/{$this->slug}/site")->assertOk();
    $this->lista = fn (string $q = '') => $this->getJson("/api/public/booking/{$this->slug}/reviews{$q}")->assertOk();
    $this->pedir = fn (string $contacto) => $this->postJson("/api/public/booking/{$this->slug}/review-link", ['contact' => $contacto]);
});

it('salen todos los que dieron permiso, también los malos, y ninguno sin permiso o sin comentario', function () {
    comentario($this, citaAtendida($this, $this->lucia, '10:00'), 10, 'Excelente');
    comentario($this, citaAtendida($this, $this->lucia, '11:00'), 2, 'Muy mal');
    comentario($this, citaAtendida($this, $this->lucia, '12:00'), 9, 'No publiquen esto', false);
    comentario($this, citaAtendida($this, $this->lucia, '13:00'), 8, null);

    $sitio = ($this->sitio)()->json('reviews');
    expect(collect($sitio['items'])->pluck('comment')->sort()->values()->all())->toBe(['Excelente', 'Muy mal'])
        ->and($sitio['items'][0]['author'])->toBe('Lucía M.')
        ->and($sitio['average'])->toEqual(3)
        ->and($sitio['comments'])->toBe(2)
        ->and($sitio['ratings'])->toBe(4)
        ->and(collect($sitio['stars'])->pluck('count', 'stars')->all())->toBe([5 => 1, 4 => 0, 3 => 0, 2 => 0, 1 => 1]);
    expect(json_encode($sitio))->not->toContain('999111222')->not->toContain('lucia@cliente.test')->not->toContain('Mendoza');
});

it('pagina de a 10 sin repetir y filtra por estrellas', function () {
    $cita = citaAtendida($this, $this->lucia);
    $base = (array) DB::table('appointments')->where('id', $cita)->first();
    foreach (range(1, 12) as $i) {
        $id = (string) \Illuminate\Support\Str::uuid();
        $inicio = now()->subDays(10 + $i);
        DB::table('appointments')->insert(['id' => $id, 'code' => "T-{$i}", 'starts_at' => $inicio, 'ends_at' => $inicio->copy()->addMinutes(30)] + $base);
        comentario($this, $id, $i <= 3 ? 6 : 10, "Comentario {$i}");
    }

    $una = ($this->lista)()->json();
    $this->assertContrato($una, 'micrositio', 'SiteReviewsPage');
    $this->assertContrato(($this->sitio)()->json(), 'micrositio', 'PublicSite');
    $dos = ($this->lista)('?cursor=' . $una['next_cursor'])->json();
    expect($una['items'])->toHaveCount(10)->and($dos['items'])->toHaveCount(2)->and($dos['next_cursor'])->toBeNull()
        ->and(collect([...$una['items'], ...$dos['items']])->pluck('id')->unique())->toHaveCount(12);
    expect(($this->lista)('?stars=3')->json('items'))->toHaveCount(3);
    expect(($this->lista)('?stars=5')->json('items'))->toHaveCount(9);
    $this->getJson("/api/public/booking/{$this->slug}/reviews?stars=9")->assertStatus(422);
    expect(($this->lista)('?cursor=' . base64_encode("x'; drop table surveys|1"))->json('items'))->toHaveCount(10);
});

it('una etiqueta escrita en un comentario viaja como texto', function () {
    comentario($this, citaAtendida($this, $this->lucia), 10, '<script>alert(1)</script>');
    ($this->sitio)()->assertJsonPath('reviews.items.0.comment', '<script>alert(1)</script>')->assertHeader('content-type', 'application/json');
});

it('el negocio responde o reporta, pero no oculta; la plataforma sí', function () {
    $id = comentario($this, citaAtendida($this, $this->lucia), 2, 'Muy mal');
    $this->as($this->co->owner)->putJson("/api/surveys/{$id}/publish", ['published' => false])->assertStatus(422)->assertJsonValidationErrors('published');
    $this->as($this->co->owner)->putJson("/api/marketplace/reviews/{$id}/reply", ['reply' => 'Lo sentimos, Lucía.'])->assertOk();
    ($this->sitio)()->assertJsonPath('reviews.items.0.reply', 'Lo sentimos, Lucía.');
    $this->as($this->co->owner)->postJson("/api/marketplace/reviews/{$id}/report", ['reason' => 'offensive'])->assertCreated();
    expect(DB::table('marketplace_listings')->where('tenant_ref', $this->co->tenant->id)->exists())->toBeFalse();

    $reporte = collect($this->as($this->admin)->getJson('/api/admin/marketplace')->assertOk()->json('reports'))->firstWhere('tenant_id', $this->co->tenant->id);
    expect($reporte['review']['comment'])->toBe('Muy mal');
    $this->as($this->admin)->putJson("/api/admin/marketplace/reviews/{$reporte['review']['id']}/hide", ['hidden' => true, 'reason' => 'Insulta'])->assertOk();

    ($this->sitio)()->assertJsonPath('reviews', null);
    $panel = collect($this->as($this->co->owner)->getJson('/api/marketplace/reviews')->assertOk()->json('items'))->firstWhere('id', $id);
    expect($panel['shown'])->toBeFalse()->and($panel['hidden']['reason'])->toBe('Insulta');
});

it('lo que ocultó la plataforma no vuelve al despublicar y publicar la ficha', function () {
    $id = comentario($this, citaAtendida($this, $this->lucia), 2, 'Muy mal');
    DB::table('branches')->where('id', $this->co->branch->id)->update(['district' => 'Lince']);
    $publicar = fn (bool $on) => $this->as($this->co->owner)->putJson('/api/marketplace/publish', ['published' => $on, 'accept_terms' => true])->assertOk();
    $publicar(true);
    $this->as($this->admin)->putJson("/api/admin/marketplace/reviews/{$id}/hide", ['hidden' => true, 'reason' => 'Insulta'])->assertOk();
    $publicar(false);
    $publicar(true);
    expect(DB::table('marketplace_reviews')->where('survey_ref', $id)->value('hidden_at'))->not->toBeNull();
    ($this->sitio)()->assertJsonPath('reviews', null);
});

it('la ficha y el micrositio dicen la misma nota', function () {
    comentario($this, citaAtendida($this, $this->lucia, '10:00'), 10, 'Excelente');
    comentario($this, citaAtendida($this, $this->lucia, '11:00'), 4, 'Regular');
    comentario($this, citaAtendida($this, $this->lucia, '12:00'), 0, null);
    DB::table('branches')->where('id', $this->co->branch->id)->update(['district' => 'Lince']);
    $this->as($this->co->owner)->putJson('/api/marketplace/publish', ['published' => true, 'accept_terms' => true])->assertOk();
    $ficha = DB::table('marketplace_listings')->where('tenant_ref', $this->co->tenant->id)->first();
    $sitio = ($this->sitio)()->json('reviews');
    expect((float) $ficha->rating_avg)->toEqual($sitio['average'])->and((int) $ficha->rating_count)->toBe($sitio['comments'])->and($sitio['average'])->toEqual(3.5);
});

it('en un rubro de salud no se dice qué servicio recibió', function () {
    comentario($this, citaAtendida($this, $this->lucia), 10, 'Excelente');
    ($this->sitio)()->assertJsonPath('reviews.items.0.service', 'Corte');
    DB::table('tenants')->where('id', $this->co->tenant->id)->update(['business_type_id' => DB::table('business_types')->where('group', 'Salud y bienestar')->value('id')]);
    Microsite::forget($this->co->tenant->id);
    ($this->sitio)()->assertJsonPath('reviews.items.0.service', null);
});

describe('pedir el enlace para comentar', function () {
    beforeEach(function () {
        RateLimiter::clear('review-link|127.0.0.1');
        DB::table('messages')->where('tenant_id', $this->co->tenant->id)->delete();
        $this->encuestas = fn () => DB::table('surveys')->where('tenant_id', $this->co->tenant->id)->get();
    });

    it('responde lo mismo exista o no la persona', function () {
        citaAtendida($this, $this->lucia);
        $si = ($this->pedir)('999 111 222')->assertStatus(202);
        $no = ($this->pedir)('900000001')->assertStatus(202);
        $correo = ($this->pedir)('nadie@cliente.test')->assertStatus(202);
        expect($si->json())->toBe($no->json())->and($correo->json())->toBe($no->json())->and($si->json('message'))->toBe(ReviewLinks::ANSWER);
    });

    it('envía el enlace de la última cita atendida, una vez al día, al contacto guardado', function () {
        $cita = citaAtendida($this, $this->lucia, '10:00', '20');
        DB::table('surveys')->where('appointment_id', $cita)->delete();
        ($this->pedir)('LUCIA@cliente.test')->assertStatus(202);
        $encuesta = DB::table('surveys')->where('appointment_id', $cita)->first();
        expect($encuesta)->not->toBeNull();
        $mensajes = fn () => DB::table('messages')->where('tenant_id', $this->co->tenant->id)->where('kind', 'survey')->get();
        expect($mensajes())->toHaveCount(1)->and($mensajes()[0]->to_address ?? $mensajes()[0]->recipient ?? 'lucia@cliente.test')->toContain('lucia@cliente.test')
            ->and($mensajes()[0]->body)->toContain($encuesta->token);
        ($this->pedir)('999111222')->assertStatus(202);
        expect($mensajes())->toHaveCount(1);
    });

    it('no manda nada si la cita es antigua, no se atendió o ya comentó', function () {
        $cita = citaAtendida($this, $this->lucia, '10:00', '61');
        DB::table('surveys')->where('appointment_id', $cita)->delete();
        expect(ReviewLinks::send(negocio($this->co), '999111222'))->toBeFalse()->and(($this->encuestas)())->toHaveCount(0);
        comentario($this, citaAtendida($this, $this->lucia, '11:00', '2'), 9, 'Bien');
        expect(ReviewLinks::send(negocio($this->co), '999111222'))->toBeFalse();
    });

    it('frena a quien pide muchas veces desde la misma conexión', function () {
        foreach (range(1, 5) as $i) {
            ($this->pedir)("90000000{$i}")->assertStatus(202);
        }
        ($this->pedir)('900000009')->assertStatus(429);
    });

    it('pide un contacto que se entienda', function () {
        ($this->pedir)('hola')->assertJsonValidationErrors('contact');
        ($this->pedir)('')->assertJsonValidationErrors('contact');
    });
});
