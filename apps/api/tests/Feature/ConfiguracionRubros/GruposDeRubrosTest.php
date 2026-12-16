<?php

use App\Models\BusinessType;
use App\Models\User;
use App\Support\BusinessTemplates;
use App\Support\RuleCatalog;
use App\Support\SignupGuard;
use App\Support\TemplateSchema;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

function registrarEmpresaDeRubro(TestCase $test, string $slug, string $email): array
{
    config([
        'services.turnstile.site_key' => null, 'services.turnstile.secret_key' => null,
        'services.signup.min_seconds' => 4, 'services.signup.max_hours' => 12,
        'services.signup.per_minute_ip' => 50, 'services.signup.per_hour_ip' => 50, 'services.signup.per_hour_email' => 50,
    ]);
    TestCase::forgetCaches();

    $test->withServerVariables(['REMOTE_ADDR' => '10.7.' . random_int(1, 250) . '.' . random_int(1, 250)])->postJson('/api/register-tenant', [
        'ruc' => '20123456786', 'company_name' => "Empresa {$slug}", 'department' => 'Lima',
        'first_name' => 'Rosa', 'last_name' => 'Quispe', 'email' => $email,
        'password' => 'Clave-segura-123', 'accept_terms' => true, 'plan_id' => TestCase::PLAN_PROFESIONAL,
        'business_type_id' => BusinessType::where('slug', $slug)->value('id'),
        'form_token' => SignupGuard::token(now()->subMinute()),
    ])->assertCreated();

    $user = User::where('email', $email)->firstOrFail();

    return [$user, DB::table('tenants')->where('id', $user->tenant_id)->first()];
}

describe('rubros agrupados', function () {
    it('los 17 rubros tienen su grupo y el genérico va aparte', function () {
        $types = DB::table('business_types')->get(['slug', 'group']);

        expect($types)->toHaveCount(17);

        foreach ($types as $type) {
            $type->slug === 'generic'
                ? expect($type->group)->toBeNull()
                : expect($type->group)->toBeIn(BusinessType::GROUPS, "El rubro {$type->slug} no tiene grupo");
        }

        expect($types->where('group', 'Mascotas')->pluck('slug')->sort()->values()->all())->toBe(['dog_training', 'grooming', 'vet']);
    });

    it('la lista del registro viene por grupo, con el genérico al final', function () {
        $list = collect($this->getJson('/api/business-types')->assertOk()->json());

        expect($list)->toHaveCount(17)->and($list->last()['slug'])->toBe('generic');

        $positions = $list->slice(0, -1)->map(fn ($type) => BusinessType::groupPosition($type['group']))->values()->all();
        $sorted = $positions;
        sort($sorted);

        expect($positions)->toBe($sorted);
    });

    it('un rubro inactivo no sale en el registro ni en el sitio, y su página da 404', function () {
        DB::table('business_types')->where('slug', 'tattoo')->update(['status' => 'inactive']);

        expect(collect($this->getJson('/api/business-types')->json())->pluck('slug'))->not->toContain('tattoo')
            ->and(collect($this->getJson('/api/web/sitemap')->assertOk()->json('business_types'))->pluck('slug'))->not->toContain('tattoo');

        $this->getJson('/api/web/rubros/tattoo')->assertNotFound();
    });

    it('cada rubro activo tiene su página en el sitio, con su grupo y su texto', function () {
        $slugs = DB::table('business_types')->where('status', 'active')->where('slug', '!=', 'generic')->pluck('slug');
        $sitemap = collect($this->getJson('/api/web/sitemap')->assertOk()->json('business_types'))->pluck('slug');

        expect($sitemap->sort()->values()->all())->toBe($slugs->sort()->values()->all());

        foreach ($slugs as $slug) {
            $type = $this->getJson("/api/web/rubros/{$slug}")->assertOk()->json('business_type');

            expect($type['group'])->toBeIn(BusinessType::GROUPS)
                ->and($type['content'])->not->toBeNull("El rubro {$slug} no tiene texto para su página");
        }
    });

    it('la consola guarda el grupo y no acepta uno inventado', function () {
        $admin = User::forceCreate(['id' => (string) \Illuminate\Support\Str::uuid(), 'first_name' => 'Admin', 'last_name' => 'Grupos', 'email' => 'grupos@plataforma.test', 'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null]);
        $id = BusinessType::where('slug', 'generic')->value('id');

        $this->as($admin)->putJson("/api/admin/business-types/{$id}", ['group' => 'Mascotas'])->assertOk()->assertJsonPath('group', 'Mascotas');
        $this->as($admin)->putJson("/api/admin/business-types/{$id}", ['group' => 'Autos'])->assertStatus(422)->assertJsonValidationErrors('group');
        $this->as($admin)->putJson("/api/admin/business-types/{$id}", ['group' => null])->assertOk()->assertJsonPath('group', null);
    });
});

describe('adiestramiento canino', function () {
    it('trae servicios, paquetes, salas, ficha y reglas de un adiestrador', function () {
        $row = DB::table('business_types')->where('slug', 'dog_training')->first();
        $template = json_decode($row->template, true);
        $codes = collect($template['categories'])->flatMap(fn ($c) => collect($c['services'])->pluck('code'))->all();

        expect($row->name)->toBe('Adiestramiento canino')
            ->and($row->status)->toBe('active')
            ->and(TemplateSchema::errors($template))->toBe([])
            ->and($codes)->toContain('EVA-01', 'OBE-01', 'CAC-01', 'GRU-01')
            ->and(collect($template['packages'])->pluck('name'))->toContain('8 sesiones de obediencia básica')
            ->and($template['rooms'])->not->toBeEmpty()
            ->and($template['record_template']['name'])->toBe('Ficha de adiestramiento')
            ->and(json_decode($row->dependents, true))->toMatchArray(['enabled' => true, 'kind' => 'pet', 'required' => true])
            ->and(json_decode($row->vocabulary, true)['dependent'])->toBe('Perro')
            ->and($row->factory)->not->toBeNull();
    });

    it('al registrarse con ese rubro la empresa empieza con su plantilla y sus reglas', function () {
        [$user, $tenant] = registrarEmpresaDeRubro($this, 'dog_training', 'rosa.adiestra@correo.test');

        $services = DB::table('services')->where('tenant_id', $tenant->id)->pluck('name');
        $profile = json_decode($tenant->business_profile, true);

        expect($services)->toContain('Sesión de obediencia básica', 'Clase grupal de socialización')
            ->and($profile['vocabulary']['dependent'] ?? null)->toBe('Perro')
            ->and($profile['default_rules']['dependents.required'] ?? null)->toBeTrue()
            ->and($profile['default_rules']['cancel.window_hours'] ?? null)->toBe(24);
    });
});

describe('reglas por rubro', function () {
    it('cada rubro tiene sus valores en las reglas que cambian según el negocio', function () {
        foreach (DB::table('business_types')->where('slug', '!=', 'generic')->get() as $row) {
            $rules = json_decode($row->default_rules, true);

            foreach (BusinessTemplates::COVERED_RULES as $key) {
                expect(BusinessTemplates::hasRule($rules, $key))->toBeTrue("Al rubro {$row->slug} le falta la regla {$key}");
            }

            expect(fn () => RuleCatalog::validateTemplate($rules))->not->toThrow(Throwable::class);
        }
    });

    it('completar las reglas no pisa lo que la plataforma ya cambió y se puede repetir', function () {
        $salon = DB::table('business_types')->where('slug', 'salon')->first();
        $rules = json_decode($salon->default_rules, true);
        unset($rules['dependents.enabled']);
        $rules['cancel.window_hours'] = 5;
        DB::table('business_types')->where('id', $salon->id)->update(['default_rules' => json_encode($rules)]);

        BusinessTemplates::fillRubroRules();
        $after = json_decode(DB::table('business_types')->where('id', $salon->id)->value('default_rules'), true);

        expect($after['cancel.window_hours'])->toBe(5)
            ->and($after['dependents.enabled'])->toBeFalse()
            ->and(BusinessTemplates::fillRubroRules())->toBe(0);
    });
});

describe('empresa con su rubro desactivado', function () {
    it('sigue entrando, viendo su agenda y recibiendo reservas', function () {
        [$user, $tenant] = registrarEmpresaDeRubro($this, 'nails', 'rosa.unas@correo.test');
        DB::table('business_types')->where('slug', 'nails')->update(['status' => 'inactive']);
        TestCase::forgetCaches();

        $this->postJson('/api/login', ['email' => 'rosa.unas@correo.test', 'password' => 'Clave-segura-123'])->assertOk();
        $this->as($user)->getJson('/api/appointments')->assertOk();
        $this->as($user)->getJson('/api/services')->assertOk();

        $this->getJson("/api/public/booking/{$tenant->slug}")->assertOk();
        expect($this->getJson("/api/public/booking/{$tenant->slug}/catalog")->assertOk()->json())->not->toBeEmpty();
    });
});
