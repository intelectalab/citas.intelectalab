<?php

namespace App\Support;

use App\Models\AuditEvent;
use App\Models\BusinessType;
use App\Models\Tenant;
use App\Models\TenantSetting;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class Branding
{
    public const LEGACY = ['primary' => '#002D5A', 'accent' => '#01C6BC', 'menu' => '#001F3E'];

    public const VARIANTS = ['light' => 'logo', 'dark' => 'logo-dark'];

    public static function stored(Tenant $tenant): array
    {
        $raw = $tenant->settings?->getAttribute('branding');

        return is_array($raw) ? $raw : (json_decode((string) $raw, true) ?: []);
    }

    private static function hex(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^#[0-9A-Fa-f]{6}$/', $value) ? strtoupper($value) : null;
    }

    public static function present(Tenant $tenant): array
    {
        $stored = self::stored($tenant);

        return [
            'primary'       => self::primary($tenant),
            'accent'        => self::hex($stored['accent'] ?? null),
            'menu'          => self::hex($stored['menu'] ?? null),
            'short_name'    => isset($stored['short_name']) && trim((string) $stored['short_name']) !== '' ? (string) $stored['short_name'] : null,
            'logo_url'      => self::logoPath($tenant->id, 'light') ? $tenant->settings?->logo_url : null,
            'logo_dark_url' => self::logoPath($tenant->id, 'dark') ? ($stored['logo_dark_url'] ?? null) : null,
            'font'          => Fonts::clean($stored['font'] ?? null),
            'colors'        => self::colors($tenant),
        ];
    }

    public static function colors(Tenant $tenant): array
    {
        return self::tones($tenant) + ['font' => Fonts::clean(self::stored($tenant)['font'] ?? null) ?? Fonts::platform()];
    }

    private static function tones(Tenant $tenant): array
    {
        $tenant->loadMissing(['settings', 'businessType']);
        $stored = self::stored($tenant);
        $own = array_filter([
            'primary' => self::primary($tenant),
            'accent'  => self::hex($stored['accent'] ?? null),
            'menu'    => self::hex($stored['menu'] ?? null),
        ]);

        if (!$own) {
            return self::inherited($tenant);
        }

        $colors = $own + (!empty($stored['pair']) && isset($own['primary']) ? ['menu' => $own['primary']] : []) + self::LEGACY;

        return [
            'primary' => $colors['primary'],
            'accent'  => $colors['accent'],
            'menu'    => $colors['menu'],
            'soft'    => Palette::soft($colors['accent']),
            'pair'    => !empty($stored['pair']),
            'source'  => 'own',
        ];
    }

    public static function inherited(Tenant $tenant): array
    {
        $type = $tenant->businessType;
        $rubro = $type instanceof BusinessType ? RubroPalette::forType($type) : null;
        $tones = $rubro ?? Palette::platform();

        return [
            'primary' => $tones['dark'],
            'accent'  => $tones['accent'],
            'menu'    => $tones['menu'] ?? $tones['dark'],
            'soft'    => $tones['soft'],
            'pair'    => true,
            'source'  => $rubro ? 'rubro' : 'platform',
        ];
    }

    public static function publicColors(Tenant $tenant): array
    {
        return array_intersect_key(self::colors($tenant), array_flip(['primary', 'accent', 'menu', 'soft', 'pair', 'font']));
    }

    public static function hasOwnColors(Tenant $tenant): bool
    {
        return self::tones($tenant)['source'] === 'own';
    }

    public static function primary(Tenant $tenant): ?string
    {
        return self::hex($tenant->settings?->brand_color);
    }

    public static function save(Request $request, Tenant $tenant, array $values): array
    {
        $before = self::present($tenant);
        $settings = $tenant->settings ?? new TenantSetting(['tenant_id' => $tenant->id]);
        $stored = self::stored($tenant);

        $next = [
            'primary' => Palette::parse($values['primary'] ?? null),
            'accent'  => Palette::parse($values['accent'] ?? null),
            'menu'    => Palette::parse($values['menu'] ?? null),
        ];

        if ($next !== array_intersect_key($before, $next)) {
            if ($next['primary'] && $next['primary'] !== $before['primary']) {
                $next['primary'] = Palette::dark($next['primary']);
            }

            $stored['pair'] = $next['primary'] && $next['accent'] && (!$next['menu'] || $next['menu'] === $next['primary']);
        }

        $settings->brand_color = $next['primary'];
        $stored['accent'] = $next['accent'];
        $stored['menu'] = $next['menu'];
        $short = trim((string) ($values['short_name'] ?? ''));
        $stored['short_name'] = $short !== '' ? mb_strtoupper(mb_substr($short, 0, 6)) : null;

        if (array_key_exists('font', $values)) {
            $stored['font'] = Fonts::clean($values['font']);
        }

        $settings->setAttribute('branding', $stored);
        $settings->save();
        $tenant->setRelation('settings', $settings);

        $after = self::present($tenant);
        $keys = ['primary', 'accent', 'menu', 'short_name', 'font'];
        $changed = array_filter($keys, fn ($key) => ($before[$key] ?? null) !== ($after[$key] ?? null));

        if ($changed) {
            $before['font'] = Fonts::name($before['font']);
            $named = ['font' => Fonts::name($after['font'])] + $after;
            AuditEvent::record(
                $request,
                'tenant.branding_changed',
                $tenant,
                array_intersect_key($before, array_flip($changed)),
                array_intersect_key($named, array_flip($changed)),
            );
        }

        return $after;
    }

    public static function logoPath(string $tenantId, string $variant = 'light'): ?string
    {
        $prefix = (self::VARIANTS[$variant] ?? 'logo') . '.';

        foreach (\App\Support\Files::disk()->files("branding/{$tenantId}") as $file) {
            if (str_starts_with(basename($file), $prefix)) {
                return $file;
            }
        }

        return null;
    }

    public static function storeLogo(Request $request, Tenant $tenant, UploadedFile $file, string $variant = 'light'): void
    {
        self::deleteFile($tenant->id, $variant);
        $name = self::VARIANTS[$variant];
        $extension = strtolower($file->extension() ?: 'png');
        \App\Support\Files::disk()->putFileAs("branding/{$tenant->id}", $file, "{$name}.{$extension}");

        $settings = $tenant->settings ?? new TenantSetting(['tenant_id' => $tenant->id]);
        $url = rtrim((string) config('app.url'), '/') . "/api/branding/{$tenant->id}/{$name}?v=" . now()->timestamp;

        if ($variant === 'light') {
            $settings->logo_url = $url;
        } else {
            $settings->setAttribute('branding', ['logo_dark_url' => $url] + self::stored($tenant));
        }

        $settings->save();
        $tenant->setRelation('settings', $settings);
        AuditEvent::record($request, 'tenant.branding_logo_changed', $tenant, null, ['logo' => $variant === 'light' ? 'Logo para fondo claro' : 'Logo para fondo oscuro']);
    }

    public static function removeLogo(Request $request, Tenant $tenant, string $variant = 'light'): void
    {
        self::deleteFile($tenant->id, $variant);
        $settings = $tenant->settings;

        if (!$settings) {
            return;
        }

        if ($variant === 'light') {
            $settings->logo_url = null;
        } else {
            $stored = self::stored($tenant);
            unset($stored['logo_dark_url']);
            $settings->setAttribute('branding', $stored);
        }

        $settings->save();
        AuditEvent::record($request, 'tenant.branding_logo_removed', $tenant, ['logo' => $variant === 'light' ? 'Logo para fondo claro' : 'Logo para fondo oscuro'], null);
    }

    private static function deleteFile(string $tenantId, string $variant): void
    {
        while ($path = self::logoPath($tenantId, $variant)) {
            \App\Support\Files::disk()->delete($path);
        }
    }
}
