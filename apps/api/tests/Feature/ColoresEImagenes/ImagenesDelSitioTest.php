<?php

use App\Models\User;
use App\Support\Files;
use App\Support\SiteImages;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function fotoConOrientacion(int $orientacion): string
{
    $foto = imagecreatetruecolor(60, 40);
    imagefilledrectangle($foto, 0, 0, 29, 39, imagecolorallocate($foto, 255, 0, 0));
    imagefilledrectangle($foto, 30, 0, 59, 39, imagecolorallocate($foto, 0, 0, 255));
    ob_start();
    imagejpeg($foto, null, 95);
    $jpg = (string) ob_get_clean();
    $exif = "Exif\0\0II" . pack('v', 42) . pack('V', 8) . pack('v', 1) . pack('vvVvv', 0x0112, 3, 1, $orientacion, 0) . pack('V', 0) . 'GPS-SECRETO';

    return substr($jpg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpg, 2);
}

beforeEach(function () {
    Storage::fake(config('filesystems.default'));
    $this->admin = User::forceCreate([
        'id' => (string) Str::uuid(), 'first_name' => 'Admin', 'last_name' => 'Fotos', 'email' => 'fotos.' . Str::lower(Str::random(6)) . '@plataforma.test',
        'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
    ]);
    $this->subir = fn (string $slot, UploadedFile $file) => $this->as($this->admin)->post("/api/admin/site/images/{$slot}", ['file' => $file], ['Accept' => 'application/json']);
    $this->sitio = fn (string $slot) => $this->getJson('/api/web/site')->assertOk()->json('images')[$slot];
});

it('la lista trae los lugares del sitio y cada rubro con su foto original, que existe', function () {
    $items = collect($this->as($this->admin)->getJson('/api/admin/site/images')->assertOk()->json('items'))->keyBy('slot');

    expect($items->keys()->all())->toContain('portada', 'contacto', 'clientes', 'demo', 'rubro:salon', 'rubro:vet')
        ->and($items->has('rubro:generic'))->toBeFalse()
        ->and($items->where('custom', true))->toBeEmpty();

    foreach ($items as $item) {
        expect($item['url'])->not->toBeNull($item['slot']);
        $archivos = [$item['url'], ...collect(explode(', ', (string) $item['srcset']))->filter()->map(fn ($part) => explode(' ', $part)[0])->all()];

        foreach ($archivos as $archivo) {
            expect(is_file(base_path('../web/public' . $archivo)))->toBeTrue($archivo);
        }
    }
});

it('una foto se sube en tres tamaños, se ve en el sitio, se reemplaza y se vuelve a la original', function () {
    $original = ($this->sitio)('portada')['url'];
    $primera = ($this->subir)('portada', UploadedFile::fake()->image('a.jpg', 2000, 1500))->assertOk()->assertJsonPath('notice', null)->json();

    expect($primera)->toMatchArray(['custom' => true, 'focus_x' => 50, 'focus_y' => 50])
        ->and(Files::disk()->files(SiteImages::FOLDER))->toHaveCount(3)
        ->and(($this->sitio)('portada')['url'])->toBe($primera['url'])
        ->and($primera['srcset'])->toContain('480w')->toContain('960w')->toContain('1600w');

    $archivo = $this->get($primera['url'])->assertOk();
    expect($archivo->headers->get('Cache-Control'))->toContain('max-age=31536000');

    $segunda = ($this->subir)('portada', UploadedFile::fake()->image('b.png', 700, 500))->assertOk()->json();
    expect($segunda['notice'])->toContain('700×500')
        ->and(Files::disk()->files(SiteImages::FOLDER))->toHaveCount(2)
        ->and($segunda['srcset'])->toContain('700w')->not->toContain('960w');
    $this->get($primera['url'])->assertRedirect($segunda['url']);

    $this->as($this->admin)->deleteJson('/api/admin/site/images/portada')->assertNoContent();
    expect(Files::disk()->files(SiteImages::FOLDER))->toBeEmpty()
        ->and(($this->sitio)('portada'))->toMatchArray(['url' => $original, 'custom' => false])
        ->and(DB::table('audit_events')->whereIn('action', ['platform.site_image_changed', 'platform.site_image_restored'])->count())->toBe(3);
});

it('el encuadre y la descripción se guardan y se validan', function () {
    $encuadrar = fn (array $values, string $slot = 'demo') => $this->as($this->admin)->putJson("/api/admin/site/images/{$slot}", $values);
    $encuadrar(['focus_x' => 20])->assertUnprocessable();
    ($this->subir)('demo', UploadedFile::fake()->image('a.jpg', 1600, 900))->assertOk();

    $encuadrar(['focus_x' => 20, 'focus_y' => 80, 'alt' => 'Salón <b>lleno</b>'])->assertOk();
    expect(($this->sitio)('demo'))->toMatchArray(['focus_x' => 20, 'focus_y' => 80, 'alt' => 'Salón lleno']);
    $encuadrar(['focus_x' => 101])->assertUnprocessable();
    $encuadrar(['alt' => str_repeat('a', 161)])->assertUnprocessable();
    $encuadrar(['focus_x' => 5], 'no-existe')->assertNotFound();
});

it('se revisa el contenido y no el nombre del archivo', function () {
    ($this->subir)('portada', UploadedFile::fake()->createWithContent('foto.jpg', '<?php echo 1;'))->assertUnprocessable();
    ($this->subir)('portada', UploadedFile::fake()->createWithContent('foto.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script/></svg>'))->assertUnprocessable()->assertJsonValidationErrors('file');
    ($this->subir)('portada', UploadedFile::fake()->create('foto.jpg', 10300))->assertUnprocessable()->assertJsonValidationErrors('file');
    ($this->subir)('no-existe', UploadedFile::fake()->image('a.jpg', 1600, 900))->assertNotFound();
    expect(Files::disk()->files(SiteImages::FOLDER))->toBeEmpty();
});

it('la foto queda derecha y sin los datos ocultos del teléfono', function () {
    expect(SiteImages::orientation(fotoConOrientacion(6)))->toBe(6)->and(SiteImages::orientation('no es foto'))->toBe(1);

    $url = ($this->subir)('clientes', UploadedFile::fake()->createWithContent('telefono.jpg', fotoConOrientacion(6)))->assertOk()->json('url');
    $guardada = Files::disk()->get(SiteImages::FOLDER . '/' . basename($url));
    $imagen = imagecreatefromstring($guardada);
    $arriba = imagecolorsforindex($imagen, imagecolorat($imagen, 20, 10));

    expect([imagesx($imagen), imagesy($imagen)])->toBe([40, 60])
        ->and($arriba['red'])->toBeGreaterThan(200)
        ->and($guardada)->not->toContain('Exif')->not->toContain('GPS-SECRETO');
});

it('la migración pasa la foto de rubro que ya existía y no se cae si falta el archivo', function () {
    Files::disk()->put('web-rubros/salon-viejo.jpg', fotoConOrientacion(1));
    DB::table('platform_settings')->updateOrInsert(['key' => 'site_rubros'], ['value' => json_encode(['salon' => ['image_path' => 'web-rubros/salon-viejo.jpg'], 'barber' => ['image_path' => 'web-rubros/perdida.jpg']])]);
    $migracion = require database_path('migrations/2026_12_26_0102_01_imagenes_del_sitio.php');
    $migracion->down();
    expect(Schema::hasTable('platform_images'))->toBeFalse();
    $migracion->up();

    expect(DB::table('platform_images')->pluck('slot')->all())->toBe(['rubro:salon'])
        ->and(Files::disk()->exists('web-rubros/salon-viejo.jpg'))->toBeTrue()
        ->and(($this->sitio)('rubro:salon')['custom'])->toBeTrue();
});
