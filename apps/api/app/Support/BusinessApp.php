<?php

namespace App\Support;

use App\Models\Tenant;
use App\Models\TenantSetting;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class BusinessApp
{
    public const MODULE = 'business_app';

    public const SIZE = 512;

    public const SHORT_NAME = 12;

    private const EMBEDDABLE = ['png', 'jpg', 'jpeg'];

    public static function available(Tenant $tenant): bool
    {
        return in_array(self::MODULE, $tenant->granted(), true);
    }

    public static function offered(Tenant $tenant): bool
    {
        return $tenant->hasModule(self::MODULE) && Microsite::published($tenant);
    }

    public static function offer(Tenant $tenant, bool $on): void
    {
        if ($on && !self::available($tenant)) {
            throw ValidationException::withMessages(['on' => 'Tu plan no incluye la app de tu negocio.']);
        }

        $settings = TenantSetting::firstOrNew(['tenant_id' => $tenant->id]);
        $off = array_values(array_diff((array) ($settings->modules_off ?? []), [self::MODULE]));
        $settings->modules_off = $on ? $off : [...$off, self::MODULE];
        $settings->save();
        $tenant->setRelation('settings', $settings);
        $tenant->forgetModules();
    }

    public static function identity(Tenant $tenant): array
    {
        $colors = Branding::publicColors($tenant);
        $name = PublicBooking::page($tenant)['title'];
        $settings = $tenant->settings;
        $version = (Microsite::page($tenant)['app']['icon_version'] ?? '') . '|' . ($settings instanceof TenantSetting ? $settings->logo_url : '');

        return [
            'slug'       => $tenant->slug,
            'name'       => $name,
            'short_name' => mb_strlen($name) > self::SHORT_NAME ? trim(mb_substr($name, 0, self::SHORT_NAME)) : $name,
            'color'      => $colors['primary'],
            'background' => $colors['soft'],
            'initials'   => PublicHours::initials($name),
            'icon'       => self::iconPath($tenant) ? Microsite::fileUrl($tenant, 'app-icon') . '?v=' . substr(md5($version), 0, 10) : null,
            'own_icon'   => self::customPath($tenant->id) !== null,
        ];
    }

    public static function iconPath(Tenant $tenant): ?string
    {
        if ($custom = self::customPath($tenant->id)) {
            return $custom;
        }

        $logo = Branding::logoPath($tenant->id);

        return $logo && in_array(strtolower(pathinfo($logo, PATHINFO_EXTENSION)), self::EMBEDDABLE, true) ? $logo : null;
    }

    private static function customFile(string $tenantId): string
    {
        return "branding/{$tenantId}/app-icon.png";
    }

    private static function customPath(string $tenantId): ?string
    {
        return Files::disk()->exists(self::customFile($tenantId)) ? self::customFile($tenantId) : null;
    }

    public static function storeIcon(Tenant $tenant, UploadedFile $file): void
    {
        Uploads::assertFile($file, 'icon');
        $image = PhotoFiles::read((string) file_get_contents((string) $file->getRealPath()), 'icon');
        $side = min(imagesx($image), imagesy($image));

        if ($side < 192) {
            throw ValidationException::withMessages(['icon' => 'El ícono es muy pequeño: usa una imagen de al menos 192 por 192 píxeles.']);
        }

        $canvas = imagecreatetruecolor(self::SIZE, self::SIZE);
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagealphablending($canvas, true);
        imagecopyresampled($canvas, $image, 0, 0, intdiv(imagesx($image) - $side, 2), intdiv(imagesy($image) - $side, 2), self::SIZE, self::SIZE, $side, $side);
        ob_start();
        imagepng($canvas);
        Files::disk()->put(self::customFile($tenant->id), (string) ob_get_clean());
        self::bump($tenant);
    }

    public static function removeIcon(Tenant $tenant): void
    {
        Files::disk()->delete(self::customFile($tenant->id));
        self::bump($tenant);
    }

    private static function bump(Tenant $tenant): void
    {
        Microsite::writePage($tenant, fn (array $page) => array_merge($page, ['app' => ['icon_version' => (string) now()->getTimestampMs()] + (array) ($page['app'] ?? [])]));
    }
}
