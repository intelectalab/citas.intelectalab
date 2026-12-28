<?php

namespace App\Support;

use App\Models\PlatformImage;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SiteImages
{
    public const FOLDER = 'site-images';

    public const RUBRO = 'rubro:';

    public const WIDTHS = [480, 960, 1600];

    public const MAX_KB = 10240;

    public const MAX_PIXELS = 40_000_000;

    public const GROUPS = [
        'sitio'  => ['title' => 'Página de inicio, demostración e ingreso', 'hint' => null],
        'rubros' => ['title' => 'Rubros', 'hint' => 'Se usan en la portada, el mosaico, su página y el blog'],
    ];

    public const SLOTS = [
        'portada'  => ['label' => 'Portada de la landing', 'place' => 'Lo primero que se ve al entrar al sitio', 'group' => 'sitio', 'min' => [1600, 1200], 'original' => 'salon'],
        'contacto' => ['label' => 'Fondo de «Te llamamos»', 'place' => 'Detrás del formulario de contacto', 'group' => 'sitio', 'min' => [1600, 900], 'original' => 'salon'],
        'clientes' => ['label' => 'Conoces a cada cliente', 'place' => 'Al lado de los tres puntos de la ficha', 'group' => 'sitio', 'min' => [1200, 900], 'original' => 'terapia'],
        'demo'     => ['label' => 'Página de demostración', 'place' => 'Arriba de la página para pedir una demostración', 'group' => 'sitio', 'min' => [1600, 900], 'original' => 'salon'],
        'ingreso'  => ['label' => 'Inicio de sesión', 'place' => 'Al lado del formulario para entrar', 'group' => 'sitio', 'min' => [1200, 1600], 'original' => 'terapia'],
        'app'      => ['label' => 'Ícono de la app del panel', 'place' => 'En el celular o la computadora de quien instala el panel', 'group' => 'sitio', 'min' => [512, 512], 'original' => '/marca/app-512.png'],
        'registro' => ['label' => 'Crear una cuenta', 'place' => 'Al lado de los planes al registrarse', 'group' => 'sitio', 'min' => [1200, 1600], 'original' => 'barberia'],
    ];

    public const ORIGINAL_FOCUS = [
        'barberia' => [72, 40], 'salon' => [62, 30], 'manos' => [45, 50], 'facial' => [70, 40], 'tatuaje' => [55, 50], 'terapia' => [50, 30], 'dental' => [60, 35],
        'medico' => [45, 35], 'psicologia' => [45, 40], 'pilates' => [60, 50], 'veterinaria' => [45, 35], 'peluqueria-canina' => [35, 40],
    ];

    public const RUBRO_MIN = [1200, 900];

    public const RUBRO_ORIGINALS = [
        'salon'        => 'salon',
        'barber'       => 'barberia',
        'aesthetics'   => 'facial',
        'nails'        => 'manos',
        'tattoo'       => 'tatuaje',
        'dental'       => 'dental',
        'medical'      => 'medico',
        'physio'       => 'terapia',
        'psychology'   => 'psicologia',
        'fitness'      => 'pilates',
        'podiatry'     => 'podologia.svg',
        'kids_therapy' => 'terapia-infantil.svg',
        'nutrition'    => 'nutricion.svg',
        'vet'          => 'veterinaria',
        'grooming'     => 'peluqueria-canina',
        'dog_training' => 'adiestramiento.svg',
    ];

    public const ORIGINALS = [
        'barberia' => 938, 'dental' => 911, 'facial' => 1025, 'manos' => 938, 'medico' => 1215, 'peluqueria-canina' => 1025,
        'pilates' => 1025, 'psicologia' => 1215, 'salon' => 900, 'tatuaje' => 1025, 'terapia' => 938, 'veterinaria' => 938,
    ];

    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public static function catalog(): array
    {
        $rubros = DB::table('business_types')->where('status', 'active')->where('slug', '!=', RubroPalette::NEUTRAL)->orderBy('sort_order')->get(['slug', 'name', 'short_name'])
            ->mapWithKeys(fn ($type) => [self::RUBRO . $type->slug => [
                'label'    => $type->short_name ?: $type->name,
                'place'    => 'Portada, mosaico, su página y el blog',
                'group'    => 'rubros',
                'min'      => self::RUBRO_MIN,
                'original' => self::RUBRO_ORIGINALS[$type->slug] ?? null,
            ]])->all();

        return self::SLOTS + $rubros;
    }

    public static function find(string $slot): ?array
    {
        if (isset(self::SLOTS[$slot])) {
            return self::SLOTS[$slot];
        }

        return str_starts_with($slot, self::RUBRO) ? (self::catalog()[$slot] ?? null) : null;
    }

    public static function rows(): Collection
    {
        return PlatformImage::query()->get()->keyBy('slot');
    }

    public static function all(): array
    {
        $rows = self::rows();

        return collect(self::catalog())->map(fn ($info, $slot) => self::present($slot, $info, $rows->get($slot)))->values()->all();
    }

    public static function publicMap(): array
    {
        $keep = array_flip(['url', 'srcset', 'kind', 'custom', 'focus_x', 'focus_y', 'alt']);

        return collect(self::all())->mapWithKeys(fn ($image) => [$image['slot'] => array_intersect_key($image, $keep)])->all();
    }

    public static function one(string $slot): ?array
    {
        $info = self::find($slot);

        return $info ? self::present($slot, $info, PlatformImage::find($slot)) : null;
    }

    public static function appIcon(int $size): ?string
    {
        $row = PlatformImage::find('app');
        $image = $row && Files::disk()->exists($row->path) ? @imagecreatefromstring((string) Files::disk()->get($row->path)) : false;

        if (!$row || !$image) {
            return null;
        }

        [$width, $height] = [imagesx($image), imagesy($image)];
        $side = min($width, $height);
        $canvas = imagecreatetruecolor($size, $size);
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagealphablending($canvas, true);
        imagecopyresampled($canvas, $image, 0, 0, (int) round(($width - $side) * $row->focus_x / 100), (int) round(($height - $side) * $row->focus_y / 100), $size, $size, $side, $side);
        ob_start();
        imagepng($canvas);

        return (string) ob_get_clean();
    }

    public static function customUrl(string $slot): ?string
    {
        $row = PlatformImage::find($slot);

        return $row ? self::url($row->path) : null;
    }

    private static function present(string $slot, array $info, ?PlatformImage $row): array
    {
        [$url, $srcset, $kind] = $row ? [self::url($row->path), self::srcset($row->path), 'photo'] : self::original($info['original']);

        return [
            'slot'       => $slot,
            'label'      => $info['label'],
            'place'      => $info['place'],
            'group'      => $info['group'],
            'min_width'  => $info['min'][0],
            'min_height' => $info['min'][1],
            'url'        => $url,
            'srcset'     => $srcset,
            'kind'       => $kind,
            'custom'     => $row !== null,
            'focus_x'    => $row ? (int) $row->focus_x : (self::ORIGINAL_FOCUS[$info['original']][0] ?? 50),
            'focus_y'    => $row ? (int) $row->focus_y : (self::ORIGINAL_FOCUS[$info['original']][1] ?? 50),
            'alt'        => $row?->alt,
        ];
    }

    private static function original(?string $name): array
    {
        if ($name === null) {
            return [null, null, 'none'];
        }

        if (str_starts_with($name, '/')) {
            return [$name, null, 'drawing'];
        }

        if (str_ends_with($name, '.svg')) {
            return ["/sitio/{$name}", null, 'drawing'];
        }

        $width = self::ORIGINALS[$name];

        return ["/sitio/{$name}-{$width}.webp", "/sitio/{$name}-480.webp 480w, /sitio/{$name}-{$width}.webp {$width}w", 'photo'];
    }

    private static function width(string $path): int
    {
        return preg_match('/-(\d+)\.webp$/', $path, $match) ? (int) $match[1] : 0;
    }

    private static function copies(string $path): array
    {
        $top = self::width($path);

        return collect(self::WIDTHS)->filter(fn ($width) => $width < $top)->push($top)
            ->mapWithKeys(fn ($width) => [$width => preg_replace('/-\d+\.webp$/', "-{$width}.webp", $path)])->all();
    }

    private static function url(string $path): string
    {
        return rtrim((string) config('app.url'), '/') . '/api/site/images/' . basename($path);
    }

    private static function srcset(string $path): string
    {
        return collect(self::copies($path))->map(fn ($file, $width) => self::url($file) . " {$width}w")->implode(', ');
    }

    public static function upload(Request $request, string $slot, UploadedFile $file): array
    {
        Uploads::assertFile($file, 'file');

        return self::save($slot, (string) file_get_contents((string) $file->getRealPath()), $request);
    }

    public static function save(string $slot, string $bytes, ?Request $request = null): array
    {
        $info = self::find($slot) ?? abort(404, 'No encontramos ese lugar.');
        $image = self::read($bytes);
        [$width, $height] = [imagesx($image), imagesy($image)];
        $top = min($width, max(self::WIDTHS));
        $path = self::FOLDER . '/' . str_replace(':', '-', $slot) . '-' . substr(hash('sha256', $bytes), 0, 12) . "-{$top}.webp";
        $old = PlatformImage::find($slot);

        foreach (self::copies($path) as $target => $name) {
            Files::disk()->put('site-images/' . basename($name), self::webp($image, $target));
        }

        $user = $request?->user();
        PlatformImage::updateOrCreate(['slot' => $slot], [
            'path' => $path, 'focus_x' => 50, 'focus_y' => 50, 'alt' => $old?->alt,
            'updated_by' => $user instanceof User ? $user->id : null, 'updated_at' => now(),
        ]);

        if ($old && $old->path !== $path) {
            self::erase($old->path);
        }

        if ($request) {
            self::log($request, 'platform.site_image_changed', $slot, $info);
            self::dropOld($slot);
        }

        PlatformLook::forget();

        [$minWidth, $minHeight] = $info['min'];

        return self::one($slot) + ['notice' => $width < $minWidth || $height < $minHeight
            ? "La foto mide {$width}×{$height} px y aquí conviene una de al menos {$minWidth}×{$minHeight} px: se guardó, pero en pantallas grandes puede verse borrosa."
            : null];
    }

    public static function frame(Request $request, string $slot, array $values): array
    {
        $info = self::find($slot) ?? abort(404, 'No encontramos ese lugar.');
        $row = PlatformImage::find($slot);
        abort_if($row === null, 422, 'Primero sube una foto para este lugar.');

        if (array_key_exists('alt', $values)) {
            $values['alt'] = trim(strip_tags((string) $values['alt'])) ?: null;
        }

        $user = $request->user();
        $row->fill($values + ['updated_by' => $user instanceof User ? $user->id : null, 'updated_at' => now()])->save();
        self::log($request, 'platform.site_image_framed', $slot, $info);

        return self::one($slot);
    }

    public static function restore(Request $request, string $slot): void
    {
        $info = self::find($slot) ?? abort(404, 'No encontramos ese lugar.');
        $row = PlatformImage::find($slot);

        if ($row) {
            $row->delete();
            self::erase($row->path);
            self::log($request, 'platform.site_image_restored', $slot, $info);
        }

        self::dropOld($slot);
    }

    private static function dropOld(string $slot): void
    {
        if ($slot === 'portada') {
            PlatformLook::dropLanding();
        }

        PlatformLook::forget();
    }

    public static function current(string $file): ?string
    {
        if (!preg_match('/^([a-z0-9_-]+)-[a-f0-9]{12}-\d{1,4}\.webp$/', $file, $match)) {
            return null;
        }

        $row = PlatformImage::query()->get()->first(fn ($image) => str_replace(':', '-', $image->slot) === $match[1]);

        return $row ? self::url($row->path) : null;
    }

    private static function erase(string $path): void
    {
        Files::disk()->delete(array_values(self::copies($path)));
    }

    private static function log(Request $request, string $action, string $slot, array $info): void
    {
        Audit::log($request, $action, ['entity_type' => 'platform_image', 'entity_label' => $info['label'], 'after' => ['lugar' => $info['label']]]);
    }

    private static function fail(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }

    public static function read(string $bytes): \GdImage
    {
        $size = @getimagesizefromstring($bytes);

        if (!$size || !isset(self::TYPES[$size['mime']]) || !Uploads::matches($bytes, self::TYPES[$size['mime']])) {
            self::fail('Ese archivo no es una foto válida. Usa una imagen JPG, PNG o WEBP.');
        }

        if ($size[0] * $size[1] > self::MAX_PIXELS) {
            self::fail("La foto es demasiado grande ({$size[0]}×{$size[1]} px). Redúcela a menos de 40 megapíxeles.");
        }

        self::roomFor($size[0] * $size[1]);
        $image = @imagecreatefromstring($bytes);

        if (!$image) {
            self::fail('No pudimos leer la foto: puede estar dañada. Prueba con otra.');
        }

        imagepalettetotruecolor($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);

        return $size['mime'] === 'image/jpeg' ? self::upright($image, self::orientation($bytes)) : $image;
    }

    private static function roomFor(int $pixels): void
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        $needed = memory_get_usage(true) + $pixels * 10 + 32 * 1024 * 1024;

        if ($limit > 0 && $needed > $limit) {
            @ini_set('memory_limit', (string) $needed);
        }
    }

    public static function webp(\GdImage $image, int $width): string
    {
        $copy = imagesx($image) === $width ? $image : imagescale($image, $width);

        if (!$copy) {
            self::fail('No pudimos preparar la foto. Prueba con otra.');
        }

        imagesavealpha($copy, true);
        ob_start();
        imagewebp($copy, null, 82);

        return (string) ob_get_clean();
    }

    private static function upright(\GdImage $image, int $orientation): \GdImage
    {
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }

        $angle = [3 => 180, 5 => 90, 6 => 270, 7 => 270, 8 => 90][$orientation] ?? 0;

        return $angle ? (imagerotate($image, $angle, 0) ?: $image) : $image;
    }

    public static function orientation(string $bytes): int
    {
        $at = 2;
        $length = strlen($bytes);

        while ($at + 4 < $length && $bytes[$at] === "\xFF") {
            $marker = ord($bytes[$at + 1]);
            $size = unpack('n', substr($bytes, $at + 2, 2))[1];

            if ($marker === 0xE1 && substr($bytes, $at + 4, 6) === "Exif\0\0") {
                return self::orientationTag(substr($bytes, $at + 10, max(0, $size - 8)));
            }

            if ($marker === 0xDA || $size < 2) {
                break;
            }

            $at += 2 + $size;
        }

        return 1;
    }

    private static function orientationTag(string $tiff): int
    {
        if (strlen($tiff) < 14) {
            return 1;
        }

        [$short, $long] = str_starts_with($tiff, 'II') ? ['v', 'V'] : ['n', 'N'];
        $start = unpack($long, substr($tiff, 4, 4))[1];

        if ($start + 2 > strlen($tiff)) {
            return 1;
        }

        $entries = unpack($short, substr($tiff, $start, 2))[1];

        for ($i = 0; $i < $entries; $i++) {
            $entry = substr($tiff, $start + 2 + $i * 12, 12);

            if (strlen($entry) < 12) {
                break;
            }

            if (unpack($short, $entry)[1] === 0x0112) {
                $value = unpack($short, substr($entry, 8, 2))[1];

                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }

        return 1;
    }
}
