<?php

use App\Models\BusinessType;
use App\Models\User;
use App\Support\BranchHours;
use App\Support\PlatformWhatsApp;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

function consolaAdmin(): User
{
    return User::forceCreate([
        'id' => (string) Str::uuid(),
        'first_name' => 'Ana', 'last_name' => 'Consola', 'email' => 'cons.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
}

function consolaRuc(): string
{
    $body = '20' . random_int(10000000, 99999999);
    $sum = 0;
    foreach ([5, 4, 3, 2, 7, 6, 5, 4, 3, 2] as $i => $weight) {
        $sum += (int) $body[$i] * $weight;
    }

    return $body . ((11 - $sum % 11) % 10);
}

function consolaBase(): array
{
    return [
        'name' => 'Spa Completo ' . Str::random(4), 'timezone' => 'America/Lima', 'status' => 'active',
        'business_type_id' => BusinessType::where('slug', 'salon')->value('id'), 'plan_id' => \Tests\TestCase::PLAN_ESENCIAL,
        'legal_name' => 'Spa Completo SAC', 'tax_id' => consolaRuc(), 'branch_name' => 'Sede Centro',
        'admin_first_name' => 'Rosa', 'admin_last_name' => 'Prueba', 'admin_email' => 'rosa.' . Str::lower(Str::random(5)) . '@prueba.test',
    ];
}

describe('alta de empresa completa desde la consola', function () {
    it('deja la sede con horario, caja, almacén, series de comprobantes y la reserva encendida', function () {
        $res = $this->as(consolaAdmin())->postJson('/api/tenants', consolaBase() + [
            'hours' => ['days' => [1, 2, 3, 4, 5], 'opens' => '10:00', 'closes' => '18:30'],
            'setup' => ['cash' => true, 'warehouse' => true, 'series' => true, 'booking' => true],
        ])->assertCreated()->json();
        $tenantId = $res['data']['id'];
        $branchId = DB::table('branches')->where('tenant_id', $tenantId)->value('id');

        $hours = BranchHours::of($branchId);
        expect(array_keys($hours))->toBe([1, 2, 3, 4, 5])
            ->and($hours[1][0])->toBe(['opens' => '10:00', 'closes' => '18:30'])
            ->and(DB::table('cash_registers')->where('tenant_id', $tenantId)->where('branch_id', $branchId)->count())->toBe(1)
            ->and(DB::table('warehouses')->where('tenant_id', $tenantId)->where('branch_id', $branchId)->value('name'))->toBe('Almacén Sede Centro')
            ->and(DB::table('invoice_series')->where('tenant_id', $tenantId)->pluck('serie')->sort()->values()->all())->toBe(['B001', 'BC01', 'F001', 'FC01'])
            ->and($res['setup']['booking'])->toBeTrue();

        $tenant = \App\Models\Tenant::with('settings')->find($tenantId);
        expect((bool) \App\Support\AppointmentFlow::rule($tenant, 'booking.enabled'))->toBeTrue();
    });

    it('lo que no se marca no se crea y la reserva puede quedar apagada', function () {
        $res = $this->as(consolaAdmin())->postJson('/api/tenants', consolaBase() + [
            'setup' => ['cash' => false, 'warehouse' => false, 'series' => false, 'booking' => false],
        ])->assertCreated()->json();
        $tenantId = $res['data']['id'];

        expect(DB::table('cash_registers')->where('tenant_id', $tenantId)->count())->toBe(0)
            ->and(DB::table('warehouses')->where('tenant_id', $tenantId)->count())->toBe(0)
            ->and(DB::table('invoice_series')->where('tenant_id', $tenantId)->count())->toBe(0);
        $tenant = \App\Models\Tenant::with('settings')->find($tenantId);
        expect((bool) \App\Support\AppointmentFlow::rule($tenant, 'booking.enabled'))->toBeFalse();
    });

    it('revisa el horario: cierre después de la apertura y al menos un día', function () {
        $admin = consolaAdmin();
        $this->as($admin)->postJson('/api/tenants', consolaBase() + ['hours' => ['days' => [1], 'opens' => '18:00', 'closes' => '09:00']])
            ->assertStatus(422)->assertJsonValidationErrors(['hours.closes' => 'La hora de cierre debe ser después de la de apertura.']);
        $this->as($admin)->postJson('/api/tenants', consolaBase() + ['hours' => ['days' => [], 'opens' => '09:00', 'closes' => '18:00']])
            ->assertStatus(422)->assertJsonValidationErrors('hours.days');
    });
});

describe('WhatsApp de la plataforma con catálogo de plantillas', function () {
    beforeEach(function () {
        $this->admin = consolaAdmin();
        $this->co = $this->company(['plan' => self::PLAN_ESENCIAL]);
        DB::table('users')->where('id', $this->co->owner->id)->update(['phone' => '987654321']);
        $this->sent = [];
        $this->catalog = [['id' => '1', 'name' => 'plan_vencido', 'language' => 'es', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Hola, el plan {{1}} venció.']]], ['id' => '2', 'name' => 'solo_lectura', 'language' => 'es', 'status' => 'PENDING', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Tu empresa {{1}} quedó en solo lectura.']]]];
        Http::fake(['https://graph.facebook.com/*' => function (HttpRequest $request) {
            if ($request->method() === 'GET' && str_contains($request->url(), 'message_templates')) {
                return Http::response(['data' => $this->catalog]);
            }
            if ($request->method() === 'POST' && str_contains($request->url(), 'message_templates')) {
                return Http::response(['id' => '99', 'status' => 'PENDING']);
            }
            $this->sent[] = $request->data();

            return Http::response(['messages' => [['id' => 'wamid.' . count($this->sent)]]]);
        }]);
        $this->as($this->admin)->putJson('/api/admin/billing/whatsapp', [
            'provider' => 'cloud', 'token' => 'EAAtoken1234', 'phone_number_id' => '123', 'business_account_id' => '555',
            'templates' => ['overdue' => 'plan_vencido', 'readonly' => 'solo_lectura'],
        ])->assertOk();
        PlatformWhatsApp::forget();
    });

    it('trae las plantillas de Meta con su estado y las muestra para elegir', function () {
        $res = $this->as($this->admin)->postJson('/api/admin/billing/whatsapp/templates/sync')->assertOk()->json();
        expect($res['count'])->toBe(2);

        $catalog = collect($res['whatsapp']['meta_templates']['catalog']);
        expect($res['whatsapp']['meta_templates']['verifiable'])->toBeTrue()
            ->and($catalog->firstWhere('name', 'plan_vencido')['status'])->toBe('APPROVED')
            ->and($catalog->firstWhere('name', 'solo_lectura')['status_label'])->toBe(\App\Support\WhatsAppTemplates::STATUS_LABELS['PENDING']);
    });

    it('envía una plantilla a revisión revisando cómo está escrita', function () {
        $this->as($this->admin)->postJson('/api/admin/billing/whatsapp/templates', ['name' => 'plan_cancelado', 'category' => 'UTILITY', 'body' => '{{1}} se canceló'])
            ->assertStatus(422)->assertJsonValidationErrors('body');

        $res = $this->as($this->admin)->postJson('/api/admin/billing/whatsapp/templates', ['name' => 'plan_cancelado', 'category' => 'UTILITY', 'body' => 'Hola, el plan de {{1}} se canceló.', 'examples' => ['Spa Rosa']])
            ->assertOk()->json();
        expect($res['template']['status'])->toBe('PENDING')
            ->and(collect($res['catalog'])->pluck('name')->all())->toContain('plan_cancelado');
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_contains($r->url(), '555/message_templates') && $r['components'][0]['example']['body_text'][0][0] === 'Spa Rosa');
    });

    it('solo manda la plantilla si está aprobada; si no, no sale y queda escrito el motivo', function () {
        PlatformWhatsApp::notify($this->co->tenant->id, 'overdue', ['Spa', 'Esencial', 'S/ 149', '5 de diciembre']);
        expect($this->sent)->toHaveCount(1)->and($this->sent[0]['template']['name'])->toBe('plan_vencido');

        PlatformWhatsApp::notify($this->co->tenant->id, 'readonly', ['Spa']);
        expect($this->sent)->toHaveCount(1)
            ->and(DB::table('platform_integration_logs')->where('provider', 'cloud')->where('action', 'send')->where('ok', false)->value('message'))->toContain('no está aprobada');
    });
});
