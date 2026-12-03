<?php

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->co = $this->company();
    $this->servicio = $this->servicePriced($this->co->tenant, 60, 'Corte');
    DB::table('services')->where('id', $this->servicio->id)->update(['online_booking' => true]);
    $this->conHorario = $this->professional($this->co, 'Ana Con Horario');
    $this->sinHorario = $this->professional($this->co, 'Beto Sin Horario');
    DB::table('professional_schedules')->where('professional_id', $this->sinHorario->id)->delete();
    $this->vencido = $this->professional($this->co, 'Carla Horario Vencido');
    DB::table('professional_schedules')->where('professional_id', $this->vencido->id)->update(['valid_from' => now()->subMonths(2)->toDateString(), 'valid_until' => now()->subDays(3)->toDateString()]);
    $this->futuro = $this->professional($this->co, 'Dina Empieza Pronto');
    DB::table('professional_schedules')->where('professional_id', $this->futuro->id)->update(['valid_from' => now()->addDays(5)->toDateString(), 'valid_until' => null]);
});

it('la reserva pública no muestra al profesional sin horario ni al de horario vencido', function () {
    $nombres = collect($this->getJson("/api/public/booking/{$this->co->tenant->slug}/catalog")->assertOk()->json('professionals'))->pluck('display_name')->all();

    expect($nombres)->toContain('Ana Con Horario', 'Dina Empieza Pronto')
        ->not->toContain('Beto Sin Horario')
        ->not->toContain('Carla Horario Vencido');
});

it('el portal tampoco lo muestra y el servicio no lo ofrece', function () {
    DB::table('service_professionals')->insert([
        ['tenant_id' => $this->co->tenant->id, 'service_id' => $this->servicio->id, 'professional_id' => $this->conHorario->id],
        ['tenant_id' => $this->co->tenant->id, 'service_id' => $this->servicio->id, 'professional_id' => $this->sinHorario->id],
    ]);
    $clienta = $this->customer($this->co->tenant, 'Rosa', 'Quispe');
    $catalogo = $this->as($clienta)->getJson('/api/portal/catalog')->assertOk()->json();

    $servicio = collect($catalogo['services'])->firstWhere('id', $this->servicio->id);
    expect(collect($catalogo['professionals'])->pluck('id')->all())->not->toContain($this->sinHorario->id)
        ->and($servicio['professional_ids'])->toBe([$this->conHorario->id]);
});

it('al darle horario aparece en línea', function () {
    DB::table('professional_schedules')->insert([
        'id' => (string) \Illuminate\Support\Str::uuid(), 'tenant_id' => $this->co->tenant->id, 'professional_id' => $this->sinHorario->id,
        'branch_id' => $this->co->branch->id, 'weekday' => 1, 'starts_local' => '09:00', 'ends_local' => '13:00',
    ]);

    $nombres = collect($this->getJson("/api/public/booking/{$this->co->tenant->slug}/catalog")->assertOk()->json('professionals'))->pluck('display_name')->all();
    expect($nombres)->toContain('Beto Sin Horario');
});

it('la recepcionista con IA no ofrece horas con un profesional sin horario', function () {
    $clienta = $this->customer($this->co->tenant, 'Rosa', 'Quispe');
    $tools = new \App\Support\Assistant\Tools($this->co->tenant, \App\Models\Customer::find($clienta->id), (object) ['id' => null]);
    $dia = substr($this->at($this->co->tenant, '10:00'), 0, 10);
    $libres = fn ($pro) => (new ReflectionMethod($tools, 'slots'))->invoke($tools, ['service_id' => $this->servicio->id, 'branch_id' => $this->co->branch->id, 'date' => $dia, 'professional_id' => $pro->id]);

    \App\Models\TenantSetting::where('tenant_id', $this->co->tenant->id)->first()?->forceFill(['rules' => array_merge(\App\Models\TenantSetting::where('tenant_id', $this->co->tenant->id)->value('rules') ?? [], ['booking.choose_professional' => true])])->save();
    $this->co->tenant->unsetRelation('settings');

    expect($libres($this->sinHorario)['horas'] ?? [])->toBe([]);
});
