<?php

use App\Models\PlatformSetting;
use App\Support\DemoRequests;
use App\Support\LeadCrm;
use App\Support\PlatformMail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/helpers.php';

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-28 10:00', LeadCrm::ZONE));
    DB::table('users')->whereNull('tenant_id')->update(['status' => 'inactive']);
    $this->ana = crmUser('Ana');
    $this->beto = crmUser('Beto');
    $this->ask = fn (array $values = []) => $this->postJson('/api/web/leads', $values + ['form' => 'demo', 'name' => 'Rosa Quispe', 'phone' => '987654321', 'business' => 'Barbería Norte', 'consent' => true, 'preferred_on' => '2026-12-29', 'preferred_slot' => 'afternoon']);
    $this->notices = fn () => DB::table('user_notifications')->where('type', 'lead.demo')->pluck('user_id')->all();
});

it('los días ofrecidos saltan domingos y feriados, y el servidor rechaza los demás', function () {
    expect(DemoRequests::days())->toBe(['2026-12-29', '2026-12-30', '2026-12-31', '2027-01-02']);
    ($this->ask)(['preferred_on' => '2027-01-01'])->assertUnprocessable()->assertJsonValidationErrors('preferred_on');
    ($this->ask)(['preferred_slot' => 'noche'])->assertUnprocessable();
    ($this->ask)(['preferred_on' => null])->assertUnprocessable()->assertJsonValidationErrors('preferred_on');
});

it('de fábrica el sábado cierra a la una y la página no ofrece la tarde', function () {
    $days = collect($this->getJson('/api/web/demo')->assertOk()->json('days'))->keyBy('date');
    expect(collect($days['2026-12-29']['slots'])->pluck('label', 'value')->all())->toBe(['morning' => '9 a 12', 'noon' => '12 a 3', 'afternoon' => '3 a 6'])
        ->and(collect($days['2027-01-02']['slots'])->pluck('label', 'value')->all())->toBe(['morning' => '9 a 12', 'noon' => '12 a 1']);
    ($this->ask)(['preferred_on' => '2027-01-02'])->assertUnprocessable()->assertJsonValidationErrors('preferred_slot');
    ($this->ask)(['preferred_on' => '2027-01-02', 'preferred_slot' => 'morning'])->assertCreated();
});

it('cambiar el horario en Interesados cambia los días de la página y el plazo del aviso', function () {
    $hours = [['day' => 1, 'from' => '09:00', 'to' => '18:00'], ['day' => 3, 'from' => '16:00', 'to' => '18:00']];
    $save = fn (array $attention) => $this->as($this->ana)->putJson('/api/admin/web/leads/settings', ['settings' => ['attention' => $attention]]);
    $save($hours)->assertOk()->assertJsonPath('settings.attention', $hours);

    expect(DemoRequests::openings())->toBe(['2026-12-30' => ['afternoon' => ['16:00', '18:00']], '2027-01-04' => ['morning' => ['09:00', '12:00'], 'noon' => ['12:00', '15:00'], 'afternoon' => ['15:00', '18:00']], '2027-01-06' => ['afternoon' => ['16:00', '18:00']], '2027-01-11' => ['morning' => ['09:00', '12:00'], 'noon' => ['12:00', '15:00'], 'afternoon' => ['15:00', '18:00']]])
        ->and(DemoRequests::deadline(Carbon::parse('2026-12-28 17:00', LeadCrm::ZONE), LeadCrm::settings())->format('Y-m-d H:i'))->toBe('2026-12-30 17:00');
    ($this->ask)()->assertUnprocessable()->assertJsonValidationErrors('preferred_on');

    $save([])->assertUnprocessable();
    $save([['day' => 1, 'from' => '18:00', 'to' => '09:00']])->assertUnprocessable();
    $save([$hours[0], $hours[0]])->assertUnprocessable();
});

it('un horario guardado con la forma anterior sigue valiendo', function () {
    PlatformSetting::put(['crm.settings' => ['attention' => ['days' => [2, 6], 'from' => '10:00', 'to' => '17:00']]]);
    expect(LeadCrm::settings()['attention'])->toBe([['day' => 2, 'from' => '10:00', 'to' => '17:00'], ['day' => 6, 'from' => '10:00', 'to' => '17:00']])
        ->and(DemoRequests::openings()['2027-01-02'])->toBe(['morning' => ['10:00', '12:00'], 'noon' => ['12:00', '15:00'], 'afternoon' => ['15:00', '17:00']]);
});

it('si ningún día alcanza para una demostración, la página lo dice y no se queda buscando', function () {
    PlatformSetting::put(['crm.settings' => ['attention' => [['day' => 7, 'from' => '09:00', 'to' => '09:10']]]]);
    $this->getJson('/api/web/demo')->assertOk()->assertJsonPath('open', false)->assertJsonPath('days', []);
    ($this->ask)()->assertUnprocessable();
});

it('sin configurar avisa a todos los administradores y no inventa un responsable', function () {
    ($this->ask)()->assertCreated();
    $lead = DB::table('web_leads')->first();
    expect($lead->source)->toBe('demo')->and($lead->owner_id)->toBeNull()->and($lead->demo_preferred_on)->toBe('2026-12-29')->and($lead->demo_preferred_slot)->toBe('afternoon')
        ->and(($this->notices)())->toEqualCanonicalizing([$this->ana->id, $this->beto->id])->and(PlatformMail::$outbox)->toHaveCount(2)
        ->and(DB::table('web_lead_tasks')->value('title'))->toBe('Confirmar demo: martes 29, en la tarde');
});

it('avisa a la persona elegida y, si ya no está activa, sigue el turno', function () {
    PlatformSetting::put(['crm.demo_recipients' => ['mode' => 'person', 'user_id' => $this->beto->id, 'whatsapp' => false, 'email' => true]]);
    ($this->ask)()->assertCreated();
    expect(DB::table('web_leads')->value('owner_id'))->toBe($this->beto->id)->and(($this->notices)())->toBe([$this->beto->id])->and(PlatformMail::$outbox)->toHaveCount(1);

    $this->beto->forceFill(['status' => 'inactive'])->save();
    ($this->ask)(['phone' => '911222333'])->assertCreated();
    expect(DB::table('web_leads')->where('phone', '911222333')->value('owner_id'))->toBe($this->ana->id);
});

it('por turnos reparte entre los administradores', function () {
    PlatformSetting::put(['crm.demo_recipients' => ['mode' => 'turns', 'user_id' => null, 'whatsapp' => false, 'email' => true]]);

    foreach (['911111111', '922222222', '933333333', '944444444'] as $phone) {
        ($this->ask)(['phone' => $phone])->assertCreated();
        $this->travel(1)->minutes();
    }

    expect(DB::table('web_leads')->selectRaw('owner_id, count(*) as n')->groupBy('owner_id')->pluck('n')->all())->toBe([2, 2]);
});

it('pedir otra vez no duplica la tarjeta, la tarea ni el aviso', function () {
    ($this->ask)()->assertCreated();
    ($this->ask)()->assertCreated();
    expect(DB::table('web_leads')->count())->toBe(1)->and(DB::table('web_lead_tasks')->count())->toBe(1)->and(($this->notices)())->toHaveCount(2);

    ($this->ask)(['preferred_on' => '2026-12-30', 'phone' => '+51 987 654 321'])->assertCreated();
    expect(DB::table('web_leads')->count())->toBe(1)->and(DB::table('web_lead_tasks')->whereNull('done_at')->pluck('title')->all())->toBe(['Confirmar demo: miércoles 30, en la tarde'])->and(($this->notices)())->toHaveCount(4);
});

it('quien ya dejó sus datos y vuelve a pedir que lo llamen no se duplica', function () {
    foreach ([1, 2] as $_) {
        $this->postJson('/api/web/leads', ['name' => 'Rosa', 'phone' => '987654321', 'consent' => true])->assertCreated();
    }
    expect(DB::table('web_leads')->count())->toBe(1);
});

it('si nadie lo atiende en dos horas de atención, avisa a los administradores una vez', function () {
    PlatformSetting::put(['crm.demo_recipients' => ['mode' => 'person', 'user_id' => $this->beto->id, 'whatsapp' => false, 'email' => true]]);
    ($this->ask)()->assertCreated();
    $late = fn () => DB::table('user_notifications')->where('type', 'lead.demo_late')->count();

    $this->travel(119)->minutes();
    $this->artisan('crm:demostraciones')->assertSuccessful();
    expect($late())->toBe(0);
    $this->travel(2)->minutes();
    $this->artisan('crm:demostraciones')->assertSuccessful();
    $this->artisan('crm:demostraciones')->assertSuccessful();
    expect($late())->toBe(2);
});

it('fuera del horario, las dos horas corren desde que se abre', function () {
    $settings = LeadCrm::settings();
    $limit = fn (string $at) => DemoRequests::deadline(Carbon::parse($at, LeadCrm::ZONE), $settings)->format('Y-m-d H:i');
    expect($limit('2026-12-28 17:00'))->toBe('2026-12-29 10:00')->and($limit('2026-12-31 20:00'))->toBe('2027-01-02 11:00')->and($limit('2026-12-28 07:00'))->toBe('2026-12-28 11:00');
});
