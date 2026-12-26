<?php

use App\Models\BusinessType;
use App\Models\User;
use App\Support\Branding;
use App\Support\Contrast;
use App\Support\EmailDesign;
use App\Support\Palette;
use App\Support\PlatformMail;
use App\Support\RubroPalette;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->admin = User::forceCreate([
        'id' => (string) Str::uuid(), 'first_name' => 'Admin', 'last_name' => 'Colores', 'email' => 'colores.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
    $this->colores = fn (array $values) => $this->as($this->admin)->putJson('/api/admin/site/colors', $values);
    $this->migracion = fn () => require database_path('migrations/2026_12_26_0101_01_colores_de_rubro_y_plataforma.php');
});

it('cada rubro tiene un par de colores que se lee', function () {
    foreach (RubroPalette::TABLE as $slug => $row) {
        $tones = Palette::tones($row['dark'], $row['accent'], $row['soft']);
        expect(Contrast::ratio($row['dark'], '#FFFFFF'))->toBeGreaterThanOrEqual(4.5, $slug)
            ->and(Contrast::ratio($tones['accent'], $tones['on_accent']))->toBeGreaterThanOrEqual(4.5, $slug)
            ->and(Contrast::ratio($tones['dark'], $tones['on_dark']))->toBeGreaterThanOrEqual(4.5, $slug);
    }

    foreach (Palette::COMBOS as $combo) {
        expect(Palette::adjust($combo))->toMatchArray(['adjusted' => false, 'similar' => false]);
    }
});

it('la migración solo cambia el rubro que conserva su color original', function () {
    DB::table('business_types')->where('slug', 'salon')->update(['color' => RubroPalette::TABLE['salon']['original']]);
    DB::table('business_types')->where('slug', 'barber')->update(['color' => '#123456']);
    DB::table('platform_settings')->updateOrInsert(['key' => 'look.brand'], ['value' => json_encode(['primary' => '#112233', 'accent' => '#01C6BC'])]);

    $migracion = ($this->migracion)();
    $migracion->up();

    expect(DB::table('business_types')->where('slug', 'salon')->value('color'))->toBe(RubroPalette::TABLE['salon']['accent'])
        ->and(DB::table('business_types')->where('slug', 'barber')->value('color'))->toBe('#123456')
        ->and(Palette::platform())->toMatchArray(['dark' => '#112233', 'accent' => '#01C6BC', 'menu' => '#001F3E', 'custom' => true]);

    $migracion->down();

    expect(DB::table('business_types')->where('slug', 'salon')->value('color'))->toBe(RubroPalette::TABLE['salon']['original'])
        ->and(DB::table('business_types')->where('slug', 'barber')->value('color'))->toBe('#123456');
});

it('una plataforma que nunca cambió sus colores pasa a los nuevos', function () {
    DB::table('platform_settings')->updateOrInsert(['key' => 'look.brand'], ['value' => json_encode(['primary' => '#002d5a', 'accent' => '#01C6BC', 'menu' => '#001F3E'])]);
    ($this->migracion)()->up();

    expect(Palette::platform())->toMatchArray(Palette::FACTORY + ['custom' => false]);
});

it('los colores de la plataforma se guardan, llegan al sitio, los correos y las empresas sin color propio, y se restablecen', function () {
    $sinRubro = $this->company(['business' => 'generic']);
    ($this->colores)(['platform' => ['dark' => '#4a1d6d', 'accent' => '#F3A']])->assertOk()
        ->assertJsonPath('platform.dark', '#4A1D6D')->assertJsonPath('platform.accent', '#FF33AA')->assertJsonPath('adjusted', []);

    $sinRubro->tenant->unsetRelations();
    expect(Branding::colors($sinRubro->tenant))->toMatchArray(['primary' => '#4A1D6D', 'accent' => '#FF33AA'])
        ->and(PlatformMail::render('<p>Hola</p>'))->toContain('#4A1D6D')
        ->and(json_encode($this->getJson('/api/platform')->json()))->toContain('#4A1D6D')
        ->and(DB::table('audit_events')->where('action', 'platform.colors_changed')->count())->toBe(1);

    ($this->colores)(['platform' => null])->assertOk()->assertJsonPath('platform.custom', false)->assertJsonPath('platform.dark', Palette::FACTORY['dark']);
});

it('un principal que no se lee se oscurece y dos colores parecidos se avisan', function () {
    $datos = ($this->colores)(['platform' => ['dark' => '#FACC15', 'accent' => '#FACC15'], 'rubros' => ['salon' => ['dark' => '#222222', 'accent' => '#2A2A2A']]])->assertOk()->json();

    expect($datos['adjusted'])->toBe(['platform'])
        ->and($datos['similar'])->toBe(['salon'])
        ->and(Contrast::ratio($datos['platform']['dark'], '#FFFFFF'))->toBeGreaterThanOrEqual(4.5);
});

it('cambiar un rubro cambia a sus negocios sin color propio y no a los demás', function () {
    $hereda = $this->company();
    $propio = $this->company();
    DB::table('tenant_settings')->where('tenant_id', $propio->tenant->id)->update(['brand_color' => '#0A5D3B', 'branding' => json_encode(['accent' => '#FFAA00'])]);
    $propio->tenant->unsetRelations();
    $antes = Branding::colors($propio->tenant);
    $negocios = $this->as($this->admin)->getJson('/api/admin/site/colors')->json('rubros.salon.tenants');

    ($this->colores)(['rubros' => ['salon' => ['dark' => '#1B4332', 'accent' => '#95D5B2']]])->assertOk()->assertJsonPath('rubros.salon.accent', '#95D5B2')->assertJsonPath('rubros.salon.custom', true);
    $hereda->tenant->unsetRelations();
    $propio->tenant->unsetRelations();

    expect($negocios)->toBeGreaterThanOrEqual(1)
        ->and(Branding::colors($hereda->tenant))->toMatchArray(['primary' => '#1B4332', 'accent' => '#95D5B2', 'source' => 'rubro'])
        ->and(Branding::colors($propio->tenant))->toBe($antes)
        ->and($antes)->toMatchArray(['primary' => '#0A5D3B', 'accent' => '#FFAA00', 'menu' => '#001F3E', 'pair' => false, 'source' => 'own'])
        ->and(BusinessType::where('slug', 'salon')->value('color'))->toBe('#95D5B2')
        ->and(EmailDesign::render($hereda->tenant, '<p>Hola</p>'))->toContain('#1B4332');

    ($this->colores)(['rubros' => ['salon' => null]])->assertOk()->assertJsonPath('rubros.salon.custom', false)->assertJsonPath('rubros.salon.dark', RubroPalette::TABLE['salon']['dark']);
});

it('la empresa elige dos colores, se ajustan si no se leen y puede volver a los de su rubro', function () {
    $co = $this->company();
    $guardar = fn (array $values) => $this->as($co->owner)->putJson('/api/branding', $values);

    $datos = $guardar(['primary' => '#FACC15', 'accent' => '#0af', 'menu' => null, 'short_name' => null])->assertOk()->json();
    $co->tenant->unsetRelations();
    $colores = Branding::colors($co->tenant);

    expect($datos['adjusted'])->toBe($colores['primary'])
        ->and(Contrast::ratio($colores['primary'], '#FFFFFF'))->toBeGreaterThanOrEqual(4.5)
        ->and($colores)->toMatchArray(['accent' => '#00AAFF', 'menu' => $colores['primary'], 'pair' => true]);

    $guardar(['primary' => null, 'accent' => null, 'menu' => null, 'short_name' => null])->assertOk();
    $co->tenant->unsetRelations();
    expect(Branding::colors($co->tenant))->toMatchArray(['primary' => RubroPalette::TABLE['salon']['dark'], 'source' => 'rubro']);
});

it('solo la plataforma entra y los colores se validan', function () {
    ($this->colores)(['platform' => ['dark' => 'rojo', 'accent' => '#FFFFFF']])->assertUnprocessable()->assertJsonValidationErrors('platform.dark');
    ($this->colores)(['platform' => ['dark' => '#111111']])->assertUnprocessable()->assertJsonValidationErrors('platform.accent');
    ($this->colores)(['rubros' => ['no-existe' => null]])->assertUnprocessable();
    $dueña = $this->company()->owner;
    $this->as($dueña)->getJson('/api/admin/site/colors')->assertForbidden();
    $this->as($dueña)->putJson('/api/admin/site/colors', ['platform' => null])->assertForbidden();
    $this->as($dueña)->getJson('/api/admin/site/images')->assertForbidden();
});
