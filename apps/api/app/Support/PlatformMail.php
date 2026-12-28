<?php

namespace App\Support;

use App\Models\PlatformSetting;
use App\Models\Tenant;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class PlatformMail
{
    public static ?array $outbox = null;

    public const LOGO_PLACEHOLDER = '__logo_de_la_plataforma__';

    private static ?array $loaded = null;

    public static function row(): ?object
    {
        self::$loaded ??= [DB::table('platform_integrations')->where('kind', 'email')->first()];

        return self::$loaded[0];
    }

    public static function forget(): void
    {
        self::$loaded = null;
    }

    public const PROFILES = ['own' => 'Servidor propio', 'elasticemail' => 'Elastic Email'];

    public const ELASTIC = ['transport' => 'smtp', 'service' => null, 'region' => null, 'host' => 'smtp.elasticemail.com', 'port' => 2525, 'security' => 'tls'];

    private static function stored(): array
    {
        $row = self::row();

        if (!$row) {
            return ['own', [], []];
        }

        $settings = json_decode($row->settings ?? '{}', true) ?: [];
        $secret = $row->credentials ? (json_decode(Crypt::decryptString($row->credentials), true) ?: []) : [];

        if (isset($settings['profiles'])) {
            return [(string) ($settings['active'] ?? 'own'), (array) $settings['profiles'], (array) ($secret['passwords'] ?? [])];
        }

        $key = ($settings['host'] ?? null) === self::ELASTIC['host'] ? 'elasticemail' : 'own';

        return [$key, [$key => $settings], [$key => $secret['password'] ?? null]];
    }

    private static function write(string $active, array $profiles, array $passwords): void
    {
        $row = self::row();
        $passwords = array_filter(array_intersect_key($passwords, $profiles));
        $data = [
            'provider'    => 'smtp',
            'mode'        => 'production',
            'credentials' => $passwords ? Crypt::encryptString(json_encode(['passwords' => $passwords])) : null,
            'settings'    => json_encode(['active' => $active, 'profiles' => $profiles]),
            'status'      => 'active',
            'updated_at'  => now(),
        ];

        $row
            ? DB::table('platform_integrations')->where('id', $row->id)->update($data)
            : DB::table('platform_integrations')->insert($data + ['id' => (string) Str::uuid(), 'kind' => 'email', 'created_at' => now()]);

        self::forget();
    }

    private static function touchActive(array $changes): void
    {
        self::forget();

        if (!self::row()) {
            return;
        }

        [$active, $profiles, $passwords] = self::stored();

        if (!isset($profiles[$active])) {
            return;
        }

        $profiles[$active] = $changes + $profiles[$active];
        self::write($active, $profiles, $passwords);
    }

    public static function active(): string
    {
        return self::stored()[0];
    }

    public static function config(?string $profile = null): ?array
    {
        $row = self::row();

        if (!$row) {
            return null;
        }

        [$active, $profiles, $passwords] = self::stored();
        $key = $profile ?? $active;

        if (!isset($profiles[$key])) {
            return null;
        }

        return $profiles[$key] + ['password' => $passwords[$key] ?? null, 'updated_at' => $row->updated_at, 'profile' => $key];
    }

    public static function configured(): bool
    {
        $config = self::config();

        return \App\Support\Mail\ApiTransport::ready($config);
    }

    public static function ready(): bool
    {
        return self::configured() && (bool) (self::config()['test_ok'] ?? false);
    }

    public static function productName(): string
    {
        return (string) (PlatformSetting::value('product_name') ?: config('app.name'));
    }

    public static function mask(string $email): string
    {
        [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');
        $shown = mb_substr($name, 0, min(2, max(1, mb_strlen($name) - 1)));

        return $shown . str_repeat('•', max(3, mb_strlen($name) - mb_strlen($shown))) . '@' . $domain;
    }

    public static function render(string $body, ?Tenant $tenant = null, ?string $logoSrc = null): string
    {
        if ($tenant) {
            $tenant->loadMissing(['settings', 'businessType']);

            return EmailDesign::render($tenant, $body, null, '');
        }

        $color = Palette::platform()['dark'];
        $name = e(self::productName());
        $logo = $logoSrc ?? PlatformLook::productLogoData(true);
        $head = $logo ? '<img src="' . e($logo) . '" alt="' . $name . '" style="display:block;height:32px;width:auto;border:0">' : $name;

        return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>'
            . '<body style="margin:0;padding:24px 12px;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;color:#1f2937">'
            . '<div style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:16px;overflow:hidden;border:1px solid #e2e8f0">'
            . '<div style="height:6px;background:' . e($color) . ';font-size:0;line-height:0">&nbsp;</div>'
            . '<div style="padding:24px 28px 0;font-size:17px;font-weight:bold;color:' . $color . '">' . $head . '</div>'
            . '<div style="padding:20px 28px 10px;font-size:15px;line-height:1.6">' . RichText::email($body, Contrast::readable($color)) . '</div>'
            . '</div></body></html>';
    }

    public static function send(string $to, string $subject, string $body, ?Tenant $tenant = null, ?array $config = null): void
    {
        if (DemoBusinesses::is($tenant) || DemoBusinesses::current()) {
            return;
        }

        if (EmailBounces::suppressed(null, $to)) {
            IntegrationLog::write(null, 'email', (string) (($config ?? self::config())['service'] ?? 'smtp'), 'send', false, 'No se envió «' . mb_substr($subject, 0, 80) . '» a ' . self::mask($to) . ': un correo anterior rebotó o fue marcado como spam.');

            return;
        }

        $active = $config === null;
        $config ??= self::config();

        if (self::$outbox !== null) {
            self::$outbox[] = ['to' => $to, 'subject' => $subject, 'body' => $body, 'html' => self::render($body, $tenant)];

            return;
        }

        $logo = $tenant ? null : PlatformLook::productLogo(true);
        $html = self::render($body, $tenant, $logo ? self::LOGO_PLACEHOLDER : '');

        abort_unless(\App\Support\Mail\ApiTransport::ready($config), 503, 'El correo de la plataforma no está configurado.');

        $mailer = Mail::build(\App\Support\Mail\ApiTransport::mailer($config, 'ssl'));

        $mailer->html($html, function ($mail) use ($config, $to, $subject, $body, $logo, $html) {
            $mail->to($to)->from($config['from_address'], $config['from_name'] ?: self::productName())->subject($subject);
            if ($logo) {
                $mail->html(str_replace(self::LOGO_PLACEHOLDER, $mail->embed($logo), $html));
            }
            $mail->text(RichText::toText($body));
        });

        if ($active && !empty($config['failed_at'])) {
            self::touchActive(['failed_at' => null, 'test_message' => null]);
        }
    }

    public static function trySend(string $to, string $subject, string $body, ?Tenant $tenant = null): bool
    {
        if (DemoBusinesses::is($tenant) || DemoBusinesses::current()) {
            return false;
        }

        if (self::$outbox === null && !self::ready()) {
            return false;
        }

        if (EmailBounces::suppressed(null, $to)) {
            self::send($to, $subject, $body, $tenant);

            return false;
        }

        try {
            self::send($to, $subject, $body, $tenant);

            return true;
        } catch (\Throwable $e) {
            report($e);
            self::markFailed($e, 'un correo');

            return false;
        }
    }

    public static function save(array $values): void
    {
        $key = isset(self::PROFILES[$values['profile'] ?? '']) ? $values['profile'] : self::active();
        $values = $key === 'elasticemail' ? self::ELASTIC + $values : $values;
        $old = self::config($key) ?? [];
        $password = trim((string) ($values['password'] ?? '')) ?: ($old['password'] ?? null);
        $api = ($values['transport'] ?? 'smtp') === 'api';
        $settings = [
            'transport'    => $api ? 'api' : 'smtp',
            'service'      => $api ? $values['service'] : null,
            'region'       => $api && ($values['service'] ?? null) === 'ses' ? ($values['region'] ?? 'us-east-1') : null,
            'host'         => $api ? null : trim((string) $values['host']),
            'port'         => $api ? null : (int) $values['port'],
            'security'     => $api ? null : $values['security'],
            'username'     => trim((string) ($values['username'] ?? '')) ?: null,
            'from_address' => trim($values['from_address']),
            'from_name'    => trim((string) ($values['from_name'] ?? '')) ?: null,
        ];
        $changed = collect(['transport', 'service', 'region', 'host', 'port', 'security', 'username', 'from_address'])->contains(fn ($key) => ($old[$key] ?? null) != $settings[$key])
            || trim((string) ($values['password'] ?? '')) !== '';

        $settings += $changed
            ? ['test_ok' => false, 'tested_at' => null, 'test_message' => null]
            : array_intersect_key($old, array_flip(['test_ok', 'tested_at', 'test_message', 'failed_at']));

        [, $profiles, $passwords] = self::stored();
        $profiles[$key] = $settings;
        $passwords[$key] = $password;
        self::write($key, $profiles, $passwords);
    }

    public static function remove(?string $profile = null): void
    {
        [$active, $profiles, $passwords] = self::stored();
        $key = $profile ?? $active;
        unset($profiles[$key], $passwords[$key]);

        if (!$profiles) {
            DB::table('platform_integrations')->where('kind', 'email')->delete();
            self::forget();

            return;
        }

        self::write(isset($profiles[$active]) ? $active : (string) array_key_first($profiles), $profiles, $passwords);
    }

    public static function test(string $to): array
    {
        if (EmailBounces::suppressed(null, $to)) {
            return ['ok' => false, 'message' => "No se envió: un correo anterior a {$to} rebotó o fue marcado como spam. Quítalo de «Correos que rebotan» para volver a escribirle."];
        }

        $ok = true;

        try {
            self::send($to, 'Correo de prueba de ' . self::productName(), '<p>Hola:</p><p>Este es un correo de prueba. Si lo recibiste, la plataforma ya puede enviar los enlaces para recuperar la contraseña y los códigos de ingreso.</p><p>' . e(self::productName()) . '</p>');
            $message = "Listo: se envió un correo de prueba a {$to}. Revisa su bandeja de entrada (y la de spam).";
        } catch (\Throwable $e) {
            $ok = false;
            $message = Messaging::explain($e);
        }

        IntegrationLog::write(null, 'email', (string) (self::config()['service'] ?? (self::active() === 'elasticemail' ? 'elasticemail' : 'smtp')), 'test', $ok, $message);
        $now = now()->toIso8601String();
        self::touchActive(['test_message' => $message, 'failed_at' => $ok ? null : $now] + ($ok || !self::ready() ? ['test_ok' => $ok, 'tested_at' => $now] : []));

        return ['ok' => $ok, 'message' => $message];
    }

    public static function markFailed(\Throwable $e, string $what): void
    {
        self::touchActive(['failed_at' => now()->toIso8601String(), 'test_message' => "Falló al enviar {$what}: " . Messaging::explain($e)]);
    }

    public static function present(): array
    {
        $config = self::config();

        return [
            'configured'   => self::configured(),
            'ready'        => self::ready(),
            'transport'    => $config['transport'] ?? 'smtp',
            'service'      => $config['service'] ?? null,
            'region'       => $config['region'] ?? null,
            'services'     => collect(\App\Support\Mail\ApiTransport::SERVICES)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values()->all(),
            'host'         => $config['host'] ?? null,
            'port'         => $config['port'] ?? 465,
            'security'     => $config['security'] ?? 'ssl',
            'username'     => $config['username'] ?? null,
            'from_address' => $config['from_address'] ?? null,
            'from_name'    => $config['from_name'] ?? null,
            'has_password' => !empty($config['password']),
            'tested_at'    => $config['tested_at'] ?? null,
            'test_ok'      => (bool) ($config['test_ok'] ?? false),
            'test_message' => $config['test_message'] ?? null,
            'failed_at'    => $config['failed_at'] ?? null,
            'bounces'      => ['ready' => true, 'url' => EmailBounces::url(null)],
            'profile'      => self::active(),
            'profiles'     => collect(self::PROFILES)->map(function ($label, $key) {
                $one = self::config($key);

                return [
                    'key'          => $key,
                    'label'        => $label,
                    'saved'        => (bool) $one,
                    'transport'    => $one['transport'] ?? 'smtp',
                    'service'      => $one['service'] ?? null,
                    'region'       => $one['region'] ?? null,
                    'host'         => $key === 'elasticemail' ? self::ELASTIC['host'] : ($one['host'] ?? null),
                    'port'         => $key === 'elasticemail' ? self::ELASTIC['port'] : ($one['port'] ?? 465),
                    'security'     => $key === 'elasticemail' ? self::ELASTIC['security'] : ($one['security'] ?? 'ssl'),
                    'username'     => $one['username'] ?? null,
                    'from_address' => $one['from_address'] ?? null,
                    'from_name'    => $one['from_name'] ?? null,
                    'has_password' => !empty($one['password']),
                    'tested_at'    => $one['tested_at'] ?? null,
                    'test_ok'      => (bool) ($one['test_ok'] ?? false),
                ];
            })->values()->all(),
        ];
    }
}
