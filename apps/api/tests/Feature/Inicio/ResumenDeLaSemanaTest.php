<?php

use App\Support\WeeklyDigest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->lunes = Carbon::parse('2026-12-28 09:05', 'America/Lima');
    Carbon::setTestNow($this->lunes);
    $this->co = $this->company(['modules_off' => []]);
    $this->svc = $this->service($this->co->tenant);
    $this->cli = $this->customer($this->co->tenant, 'Rosa', 'Quispe');
    $this->pro = $this->professional($this->co, 'Pía Profesional');
    $this->citas = function (string $status, int $cuantas, string $dia = '2026-12-23') {
        for ($i = 0; $i < $cuantas; $i++) {
            $start = Carbon::parse("{$dia} 09:00", 'America/Lima')->addMinutes(30 * $i);
            DB::table('appointments')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'code' => 'C-' . Str::upper(Str::random(6)),
                'branch_id' => $this->co->branch->id, 'customer_id' => $this->cli->id, 'service_id' => $this->svc->id, 'professional_id' => $this->pro->id,
                'starts_at' => $start->copy()->utc(), 'ends_at' => $start->copy()->addMinutes(30)->utc(), 'status' => $status, 'source' => 'online', 'price' => 50, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    };
    $this->avisos = fn () => DB::table('user_notifications')->where('tenant_id', $this->co->tenant->id)->where('type', 'digest.weekly')->get();
    $this->encender = fn () => $this->setRules($this->co->tenant, ['notices.summary' => true]);
});

afterEach(fn () => Carbon::setTestNow());

it('nace apagado', function () {
    ($this->citas)('completed', 2);
    $this->artisan('digest:weekly')->assertSuccessful();

    expect(($this->avisos)())->toHaveCount(0);
});

it('llega una sola vez por semana y negocio, y vuelve la semana siguiente', function () {
    ($this->encender)();
    ($this->citas)('completed', 2);

    $this->artisan('digest:weekly');
    Carbon::setTestNow($this->lunes->copy()->addHours(2));
    $this->artisan('digest:weekly');

    $avisos = ($this->avisos)();
    expect($avisos)->toHaveCount(1)->and($avisos[0]->dedupe_key)->toBe('weekly-digest:2026-12-21')
        ->and($avisos[0]->title)->toBe('Tu semana del 21 al 27 de diciembre')
        ->and($avisos[0]->body)->toContain('Citas atendidas: 2 (la semana anterior: 0)')->toContain('Vendiste');

    Carbon::setTestNow($this->lunes->copy()->addWeek());
    $this->artisan('digest:weekly');
    expect(($this->avisos)())->toHaveCount(2);
});

it('solo sale los lunes de 8 a 12 en la hora del negocio', function (string $momento, int $llegan) {
    ($this->encender)();
    ($this->citas)('completed', 1);
    Carbon::setTestNow(Carbon::parse($momento, 'America/Lima'));
    $this->artisan('digest:weekly');

    expect(($this->avisos)())->toHaveCount($llegan);
})->with([['2026-12-28 07:59', 0], ['2026-12-28 08:00', 1], ['2026-12-28 11:59', 1], ['2026-12-28 12:00', 0], ['2026-12-29 09:00', 0]]);

it('cada persona puede apagarlo aunque el negocio lo tenga encendido', function () {
    ($this->encender)();
    ($this->citas)('completed', 1);
    DB::table('users')->where('id', $this->co->owner->id)->update(['notice_settings' => json_encode(['on' => ['summary' => false]])]);
    $this->artisan('digest:weekly');

    expect(($this->avisos)())->toHaveCount(0);
});

it('no sale sin actividad ni a un negocio inactivo', function () {
    ($this->encender)();
    DB::table('customers')->where('tenant_id', $this->co->tenant->id)->update(['created_at' => '2026-01-01']);
    $this->artisan('digest:weekly');
    expect(($this->avisos)())->toHaveCount(0);

    ($this->citas)('completed', 1);
    DB::table('tenants')->where('id', $this->co->tenant->id)->update(['status' => 'inactive']);
    $this->artisan('digest:weekly');
    expect(($this->avisos)())->toHaveCount(0);
});

it('da una sola idea según la semana', function () {
    $idea = fn () => WeeklyDigest::build($this->co->tenant->fresh(['settings']), Carbon::parse('2026-12-21', 'America/Lima'))['advice'];
    ($this->citas)('completed', 2);
    expect($idea())->toContain('horas vacías');

    ($this->citas)('no_show', 3);
    expect($idea())->toContain('adelanto');

    DB::table('appointments')->where('tenant_id', $this->co->tenant->id)->delete();
    expect(App\Support\QuietHours::suggestions($this->co->tenant))->toBe([]);
    DB::table('customers')->where('id', $this->cli->id)->update(['created_at' => '2026-12-22']);
    expect($idea())->toBe('Tu agenda se mantiene pareja: buen trabajo.');
});

it('por WhatsApp no sale sin plantilla aprobada', function () {
    ($this->encender)();
    ($this->citas)('completed', 1);
    DB::table('users')->where('id', $this->co->owner->id)->update(['phone' => '987654321']);
    App\Support\PlatformWhatsApp::save(['provider' => 'cloud', 'token' => 'token-de-prueba', 'phone_number_id' => '1', 'templates' => []]);
    Illuminate\Support\Facades\Http::fake();
    $this->artisan('digest:weekly');

    Illuminate\Support\Facades\Http::assertNothingSent();
    expect(($this->avisos)())->toHaveCount(1);
});

it('con plantilla llega solo al dueño desde el número de la plataforma', function () {
    ($this->encender)();
    ($this->citas)('completed', 1);
    DB::table('users')->where('id', $this->co->owner->id)->update(['phone' => '987654321']);
    App\Support\PlatformWhatsApp::save(['provider' => 'cloud', 'token' => 'token-de-prueba', 'phone_number_id' => '1', 'templates' => ['weekly' => 'resumen_semana']]);
    Illuminate\Support\Facades\Http::fake(['*' => Illuminate\Support\Facades\Http::response(['messages' => [['id' => 'wamid.1']]])]);
    $this->artisan('digest:weekly');
    $this->artisan('digest:weekly');

    Illuminate\Support\Facades\Http::assertSentCount(1);
    expect(DB::table('messages')->where('tenant_id', $this->co->tenant->id)->count())->toBe(0);
});
