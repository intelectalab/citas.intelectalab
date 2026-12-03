<?php

use App\Models\BusinessType;
use App\Models\Subscription;
use App\Support\BusinessTemplates;
use App\Support\Campaigns;
use App\Support\CatalogExtras;
use App\Support\CustomerStages;
use App\Support\Invoicing;
use App\Support\PlatformLook;
use App\Support\Subscriptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function oct8Quote($test, object $co, object $customer, object $service, ?string $professionalId, ?string $branchId)
{
    return $test->postJson('/api/quotes', [
        'customer_id' => $customer->id, 'branch_id' => $branchId, 'professional_id' => $professionalId, 'title' => 'Plan de prueba',
        'items' => [['item_type' => 'service', 'reference_id' => $service->id, 'description' => 'Sesión', 'quantity' => 1, 'unit_price' => 100]],
    ]);
}

describe('fallas vistas en pantalla, octava tanda', function () {
    it('el presupuesto rechaza un profesional que no atiende en la sede elegida y avisa en qué sedes atiende cada uno', function () {
        $co = $this->company(['modules_off' => []]);
        $otra = $this->branch($co, 'Sede Norte');
        $customer = $this->customer($co->tenant, 'Paciente', 'Sede');
        $service = $this->servicePriced($co->tenant, 100, 'Limpieza');
        $soloNorte = $this->professional($co, 'Dra. Norte', 0, $otra);
        $principal = $this->professional($co, 'Dra. Principal');

        oct8Quote($this->as($co->owner), $co, $customer, $service, $soloNorte->id, $co->branch->id)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['professional_id']);

        oct8Quote($this->as($co->owner), $co, $customer, $service, $principal->id, $co->branch->id)->assertOk();
        oct8Quote($this->as($co->owner), $co, $customer, $service, $soloNorte->id, $otra->id)->assertOk();

        $quote = DB::table('quotes')->where('tenant_id', $co->tenant->id)->where('professional_id', $principal->id)->first();
        $this->as($co->owner)->putJson("/api/quotes/{$quote->id}", [
            'customer_id' => $customer->id, 'branch_id' => $co->branch->id, 'professional_id' => $soloNorte->id, 'title' => 'Plan cambiado',
            'items' => [['item_type' => 'service', 'reference_id' => $service->id, 'description' => 'Sesión', 'quantity' => 1, 'unit_price' => 100]],
        ])->assertStatus(422)->assertJsonValidationErrors(['professional_id']);

        $pros = collect($this->as($co->owner)->getJson('/api/quotes')->assertOk()->json('professionals'))->keyBy('id');
        expect($pros[$soloNorte->id]['branch_ids'])->toBe([$otra->id])
            ->and($pros[$principal->id]['branch_ids'])->toBe([$co->branch->id]);
    });

    it('un comprobante simulado dice que es de prueba y nunca «Aceptado por SUNAT»', function () {
        $simulado = (object) ['status' => 'issued', 'sunat_status' => 'accepted', 'simulated' => true, 'external_id' => null];
        $real = (object) ['status' => 'issued', 'sunat_status' => 'accepted', 'simulated' => false, 'external_id' => 'X'];

        expect(Invoicing::stateLabel($simulado))->toContain('prueba')->not->toContain('Aceptado')
            ->and(Invoicing::stateLabel($real))->toBe('Aceptado por SUNAT');
    });

    it('la portada de fábrica habla de negocios con cita y respeta lo que la plataforma ya guardó', function () {
        DB::table('platform_settings')->where('key', 'look.landing')->delete();
        expect(PlatformLook::section('landing')['tag'])->not->toBe('Plataforma Empresarial SaaS')->toContain('cita')
            ->and(PlatformLook::section('login')['tag'])->not->toBe('ERP Multi-Tenant');

        DB::table('platform_settings')->updateOrInsert(['key' => 'look.landing'], ['value' => json_encode(['tag' => 'Mi lema propio'])]);
        expect(PlatformLook::section('landing')['tag'])->toBe('Mi lema propio');
    });

    it('una clienta con la etiqueta VIP cuenta en el grupo VIP aunque no haya gastado', function () {
        $co = $this->company();
        $vip = $this->customer($co->tenant, 'Clienta', 'Etiquetada');
        $otra = $this->customer($co->tenant, 'Clienta', 'Sin Etiqueta');
        $tag = (string) Str::uuid();
        DB::table('customer_tags')->insert(['id' => $tag, 'tenant_id' => $co->tenant->id, 'name' => 'VIP', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('customer_tag_assignments')->insert(['tenant_id' => $co->tenant->id, 'customer_id' => $vip->id, 'customer_tag_id' => $tag]);

        $ids = Campaigns::customers($co->tenant, ['group' => 'vip'])->pluck('c.id')->all();

        expect($ids)->toContain($vip->id)->not->toContain($otra->id);
    });

    it('la lista de clientes pone al día la etapa: quien ya vino muchas veces no figura como nuevo contacto', function () {
        if (!CustomerStages::automatic()) {
            $this->markTestSkipped('Falta la columna stage_manual_at.');
        }

        $co = $this->company();
        $service = $this->servicePriced($co->tenant, 50);
        $pro = $this->professional($co);
        $customer = $this->customer($co->tenant, 'Clienta', 'Frecuente');

        foreach (range(1, 3) as $n) {
            $id = $this->book($co, $customer, $service, $pro, $this->at($co->tenant, sprintf('%02d:00', 8 + $n)))->assertCreated()->json('id');
            DB::table('appointments')->where('id', $id)->update([
                'status' => 'completed', 'starts_at' => now()->subDays(10 * $n)->utc(), 'ends_at' => now()->subDays(10 * $n)->addHour()->utc(), 'completed_at' => now()->subDays(10 * $n)->utc(),
            ]);
        }
        DB::table('customers')->where('id', $customer->id)->update(['pipeline_stage_id' => null]);
        Illuminate\Support\Facades\Cache::flush();

        $this->as($co->owner)->getJson('/api/customers')->assertOk();

        $key = DB::table('customers as c')->join('pipeline_stages as s', 's.id', '=', 'c.pipeline_stage_id')->where('c.id', $customer->id)->value('s.system_key');
        expect($key)->not->toBeNull()->not->toBe('lead');
    });

    it('las categorías que trae el rubro llegan con color', function () {
        if (!CatalogExtras::categoryColor()) {
            $this->markTestSkipped('Falta la columna color de las categorías.');
        }

        $co = $this->company();
        DB::table('services')->where('tenant_id', $co->tenant->id)->delete();
        DB::table('service_categories')->where('tenant_id', $co->tenant->id)->delete();
        $type = BusinessType::find($co->tenant->business_type_id);

        $result = BusinessTemplates::importCatalog($co->tenant, $type);
        $colors = DB::table('service_categories')->where('tenant_id', $co->tenant->id)->pluck('color');

        expect($result['categories'])->toBeGreaterThan(0)
            ->and($colors->filter()->count())->toBe($colors->count());
    });

    it('el simulador de la IA toma un servicio real de la empresa como ejemplo', function () {
        $co = $this->company();
        $base = $this->servicePriced($co->tenant, 80, 'Consulta de control');
        DB::table('services')->where('tenant_id', $co->tenant->id)->where('id', '!=', $base->id)->delete();

        $board = $this->as($co->owner)->getJson('/api/assistant/board');

        if ($board->status() === 200) {
            expect($board->json('example_service'))->toBe('Consulta de control');
        } else {
            expect($board->status())->toBeIn([402, 403]);
        }
    });

    it('un plan vencido hace 6 días sigue en mora sin bloquear y pasa a solo lectura el día de la consola (15 por defecto, como el kit)', function () {
        $co = $this->company();
        DB::table('platform_settings')->where('key', 'dunning')->delete();
        $sub = Subscription::where('tenant_id', $co->tenant->id)->latest('starts_at')->first();

        $sub->forceFill(['status' => 'active', 'ends_at' => now()->subDays(6)])->save();
        Subscriptions::forget($co->tenant->id);
        expect(Subscriptions::state($co->tenant->id)['state'])->toBe('grace')
            ->and(Subscriptions::graceDays())->toBe(15);

        $sub->forceFill(['ends_at' => now()->subDays(16)])->save();
        Subscriptions::forget($co->tenant->id);
        expect(Subscriptions::state($co->tenant->id)['state'])->toBe('locked');
    });
});
