<?php

use App\Models\PlatformSetting;
use App\Support\Contrast;
use App\Support\Documents;
use App\Support\EmailDesign;
use App\Support\PlatformMail;
use Illuminate\Support\Facades\DB;

function novenaColorMarca(object $co, string $color): void
{
    DB::table('tenant_settings')->where('tenant_id', $co->tenant->id)->update(['brand_color' => $color]);
    $co->tenant->unsetRelations();
    $co->tenant->load('settings', 'businessType');
}

it('sobre colores oscuros el texto es blanco y sobre colores claros es oscuro', function () {
    expect(Contrast::on('#022340'))->toBe('#FFFFFF')
        ->and(Contrast::on('#0B192C'))->toBe('#FFFFFF')
        ->and(Contrast::on('#7C3AED'))->toBe('#FFFFFF')
        ->and(Contrast::on('#FACC15'))->toBe(Contrast::INK)
        ->and(Contrast::on('#FFFFFF'))->toBe(Contrast::INK)
        ->and(Contrast::on('#A7F3D0'))->toBe(Contrast::INK)
        ->and(Contrast::on('#FDE68A'))->toBe(Contrast::INK);
});

it('el texto elegido es el que más se lee y nunca baja de 3 a 1 (texto grande)', function () {
    foreach (['#022340', '#3F768C', '#10B981', '#F59E0B', '#FACC15', '#EC4899', '#22D3EE', '#FFFFFF', '#000000', '#E11D48', '#84CC16', '#6366F1'] as $fondo) {
        $elegido = Contrast::ratio($fondo, Contrast::on($fondo));

        expect($elegido)->toBeGreaterThanOrEqual(3.0)
            ->and($elegido)->toBeGreaterThanOrEqual(max(Contrast::ratio($fondo, '#FFFFFF'), Contrast::ratio($fondo, Contrast::INK)));
    }
});

it('calcula la razón de contraste como la norma WCAG', function () {
    expect(round(Contrast::ratio('#000000', '#FFFFFF'), 2))->toBe(21.0)
        ->and(round(Contrast::ratio('#FFFFFF', '#FFFFFF'), 2))->toBe(1.0)
        ->and(round(Contrast::ratio('#767676', '#FFFFFF'), 1))->toBe(4.5);
});

it('normaliza el color y usa el de respaldo si no es válido', function () {
    expect(Contrast::hex('fc0'))->toBe('#FFCC00')
        ->and(Contrast::hex('#abcdef'))->toBe('#ABCDEF')
        ->and(Contrast::hex('rojo'))->toBe('#022340')
        ->and(Contrast::hex(null, '#10B981'))->toBe('#10B981')
        ->and(Contrast::on('no-es-color'))->toBe('#FFFFFF');
});

it('oscurece un color claro hasta que se lee sobre blanco y deja igual uno que ya se lee', function () {
    $legible = Contrast::readable('#FACC15');

    expect(Contrast::ratio($legible, '#FFFFFF'))->toBeGreaterThanOrEqual(4.5)
        ->and($legible)->not->toBe('#FACC15')
        ->and(Contrast::readable('#022340'))->toBe('#022340');
});

it('los documentos PDF traen el color de texto según el color de la empresa', function () {
    $co = $this->company();

    novenaColorMarca($co, '#FACC15');
    expect(Documents::forPdf($co->tenant))->toMatchArray(['color' => '#FACC15', 'on_color' => Contrast::INK]);

    novenaColorMarca($co, '#022340');
    expect(Documents::forPdf($co->tenant))->toMatchArray(['color' => '#022340', 'on_color' => '#FFFFFF']);
});

it('las plantillas de presupuesto y ficha no fijan texto blanco sobre el color de la empresa', function () {
    foreach (['quotes/pdf', 'records/pdf', 'records/history'] as $vista) {
        $plantilla = preg_replace_callback(
            "/@include\('([\w.]+)'\)/",
            fn ($m) => file_get_contents(resource_path('views/'.str_replace('.', '/', $m[1]).'.blade.php')),
            file_get_contents(resource_path("views/{$vista}.blade.php")),
        );

        expect($plantilla)->toContain("color: {{ \$document['on_color'] }}")
            ->and($plantilla)->not->toMatch('/\.header \{[^}]*color: #ffffff/');
    }
});

it('los enlaces del correo con diseño usan un tono que se lee aunque el color de la empresa sea claro', function () {
    $co = $this->company();
    novenaColorMarca($co, '#FDE68A');

    $html = EmailDesign::render($co->tenant, '<p>Mira <a href="https://ejemplo.pe/cita">tu cita</a></p>');
    preg_match('/<a [^>]*style="color:(#[0-9A-F]{6})/i', $html, $enlace);

    expect($enlace[1] ?? null)->not->toBeNull()
        ->and(strtoupper($enlace[1]))->not->toBe('#FDE68A')
        ->and(Contrast::ratio($enlace[1], '#FFFFFF'))->toBeGreaterThanOrEqual(4.5);
});

it('los correos de la plataforma también ajustan el color de los enlaces', function () {
    PlatformSetting::put(['accent_color' => '#A7F3D0']);

    $html = PlatformMail::render('<p>Entra <a href="https://ejemplo.pe">aquí</a></p>');
    preg_match('/<a [^>]*style="color:(#[0-9A-F]{6})/i', $html, $enlace);

    expect($enlace[1] ?? null)->not->toBeNull()
        ->and(Contrast::ratio($enlace[1], '#FFFFFF'))->toBeGreaterThanOrEqual(4.5);
});
