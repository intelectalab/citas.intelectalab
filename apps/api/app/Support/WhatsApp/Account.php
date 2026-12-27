<?php

namespace App\Support\WhatsApp;

use App\Models\Tenant;
use App\Models\User;
use App\Support\IntegrationLog;
use App\Support\MetaApp;
use App\Support\Notifier;
use App\Support\WhatsApp;
use App\Support\WhatsAppTemplates;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class Account
{
    public const PAYMENT_CODE = '131042';

    public const TOKEN_CODE = '190';

    public const LABELS = [
        'disconnected' => 'Sin conectar',
        'connected'    => 'Conectado',
        'needs_card'   => 'Conectado, falta tu tarjeta en Meta',
        'ready'        => 'Listo',
        'error'        => 'Con un problema en Meta',
    ];

    public const NO_CARD = 'Meta no entrega estos mensajes porque falta registrar una tarjeta en tu cuenta de WhatsApp.';

    public const DISCONNECTED = 'WhatsApp se desconectó desde Meta. Vuelve a conectarlo en Configuración → Mensajes → WhatsApp.';

    public const DISABLED = 'Meta desactivó tu cuenta de WhatsApp. Revisa el motivo en tu cuenta de Meta.';

    private const OFF_EVENTS = [
        'PARTNER_REMOVED'         => 'Se quitó el permiso desde Meta.',
        'PARTNER_APP_UNINSTALLED' => 'Se quitó el permiso desde Meta.',
        'ACCOUNT_DELETED'         => 'La cuenta de WhatsApp Business se borró en Meta.',
        'ACCOUNT_OFFBOARDED'      => 'El número cambió de celular o se registró en otro lugar.',
    ];

    private const LINK = '/settings#whatsapp';

    public static function embedded(?array $config): bool
    {
        return ($config['connection'] ?? null) === 'embedded';
    }

    public static function off(array $config): bool
    {
        return in_array($config['account_state'] ?? null, ['disconnected', 'disabled'], true);
    }

    public static function blocked(?array $config): ?string
    {
        return match (true) {
            !$config || WhatsApp::simulated($config)                     => null,
            ($config['account_state'] ?? null) === 'disconnected'        => self::DISCONNECTED,
            ($config['account_state'] ?? null) === 'disabled'            => self::DISABLED,
            ($config['payment_state'] ?? null) === 'missing'             => self::NO_CARD,
            default                                                      => null,
        };
    }

    public static function state(?array $config): string
    {
        return match (true) {
            !$config || ($config['account_state'] ?? null) === 'disconnected' => 'disconnected',
            ($config['account_state'] ?? null) === 'disabled'                 => 'error',
            ($config['payment_state'] ?? null) === 'missing'                  => 'needs_card',
            ($config['test_ok'] ?? null) === false                            => 'error',
            ($config['payment_state'] ?? null) === 'ok'                       => 'ready',
            self::embedded($config)                                           => 'needs_card',
            default                                                           => 'connected',
        };
    }

    public static function present(Tenant $tenant): array
    {
        $config = WhatsApp::config($tenant->id);
        $config = ($config['provider'] ?? null) === 'simulated' ? null : $config;
        $state = self::state($config);
        $pin = EmbeddedSignup::pending($tenant->id);
        $connected = $config !== null && !self::off($config);
        $paid = ($config['payment_state'] ?? null) === 'ok';
        $tested = !empty($config['test_delivered_at']);

        return [
            'available'     => MetaApp::ready(),
            'state'         => $state,
            'label'         => self::LABELS[$state],
            'display_phone' => $config['display_phone'] ?? '',
            'connection'    => self::embedded($config) ? 'embedded' : 'manual',
            'message'       => self::message($config, $state),
            'needs_pin'     => (bool) $pin,
            'pin_phone'     => $pin ? (string) (json_decode($pin->settings, true)['display_phone'] ?? '') : null,
            'test_waiting'  => !empty($config['test_message_id']) && !$tested && ($config['payment_state'] ?? null) !== 'missing',
            'card_url'      => (string) config('services.whatsapp.billing_url'),
            'steps'         => [
                ['key' => 'connect', 'label' => 'Conectar tu número con Meta', 'hint' => 'Entras con tu cuenta de Facebook, eliges tu negocio y verificas tu número.', 'done' => $connected],
                ['key' => 'card', 'label' => 'Registrar tu tarjeta en Meta', 'hint' => 'Meta te cobra directo los mensajes. Nosotros no vemos ni guardamos tu tarjeta.', 'done' => $connected && $paid],
                ['key' => 'test', 'label' => 'Enviar un mensaje de prueba', 'hint' => 'Cuando el mensaje llega a tu celular, tu WhatsApp queda listo.', 'done' => $connected && $tested && $paid],
            ],
        ];
    }

    private static function message(?array $config, string $state): string
    {
        return match (true) {
            $config === null                                          => 'Conecta tu número para enviar recordatorios y responder a tus clientes.',
            ($config['account_state'] ?? null) === 'disconnected'     => trim(($config['account_reason'] ?? '') . ' Los mensajes que ya tenías se conservan y los avisos salen por correo. Conecta el mismo número para seguir.'),
            ($config['account_state'] ?? null) === 'disabled'         => self::DISABLED . ' Mientras tanto, los avisos salen por correo.',
            ($config['payment_state'] ?? null) === 'missing'          => 'Meta rechazó un mensaje por falta de pago. Tus campañas de WhatsApp están detenidas y los avisos de cita salen por correo. Registra tu tarjeta y envía una prueba.',
            ($config['test_ok'] ?? null) === false                    => (string) ($config['test_message'] ?? 'La última prueba falló.'),
            $state === 'needs_card'                                   => 'Registra tu tarjeta en Meta y envía un mensaje de prueba. Meta no nos dice si ya la registraste: lo sabemos cuando la prueba llega.',
            $state === 'ready'                                        => 'Tu WhatsApp está listo para enviar y recibir.',
            default                                                   => 'Tu número está conectado.',
        };
    }

    public static function change(string $tenantId, array $values, ?\Closure $only = null): bool
    {
        $query = DB::table('tenant_integrations')->where('tenant_id', $tenantId)->where('kind', 'whatsapp');

        if ($only) {
            $only($query);
        }

        return $query->update(['settings' => DB::raw('settings || ' . DB::connection()->getPdo()->quote(json_encode($values)) . '::jsonb'), 'updated_at' => now()]) > 0;
    }

    public static function testSent(string $tenantId, ?string $messageId): void
    {
        if ($messageId) {
            self::change($tenantId, ['test_message_id' => $messageId, 'test_delivered_at' => null]);
        }
    }

    public static function failed(?string $tenantId, ?string $code): void
    {
        if (!$tenantId || !in_array($code, [self::PAYMENT_CODE, self::TOKEN_CODE], true)) {
            return;
        }

        $config = WhatsApp::config($tenantId);

        if (!$config || WhatsApp::simulated($config)) {
            return;
        }

        if ($code === self::PAYMENT_CODE) {
            self::paymentFailed($tenantId);
        } elseif (self::embedded($config)) {
            self::disconnect($tenantId, 'Meta ya no acepta el permiso que diste.');
        }
    }

    public static function paymentFailed(string $tenantId): void
    {
        $first = self::change($tenantId, ['payment_state' => 'missing', 'payment_failed_at' => now()->toIso8601String(), 'test_message_id' => null, 'test_delivered_at' => null],
            fn ($q) => $q->whereRaw("coalesce(settings->>'payment_state', '') <> 'missing'"));

        if (!$first) {
            return;
        }

        self::stopPromotions($tenantId, self::NO_CARD);
        IntegrationLog::write($tenantId, 'whatsapp', 'cloud', 'account', false, self::NO_CARD);
        self::tell($tenantId, 'whatsapp.payment', 'Falta tu tarjeta en Meta', 'Meta rechazó un mensaje por falta de pago. Detuvimos tus campañas de WhatsApp y los avisos de cita salen por correo. Registra tu tarjeta en Meta y envía una prueba.');
    }

    public static function disconnect(string $tenantId, string $reason): void
    {
        self::turnOff($tenantId, 'disconnected', $reason, self::DISCONNECTED, 'Tu WhatsApp se desconectó', $reason . ' Dejamos de enviar por WhatsApp y los avisos salen por correo. Tus mensajes se conservan.');
    }

    private static function turnOff(string $tenantId, string $state, string $reason, string $stop, string $title, string $body): void
    {
        $first = self::change($tenantId, ['account_state' => $state, 'account_reason' => $reason, 'account_changed_at' => now()->toIso8601String()],
            fn ($q) => $q->whereRaw("coalesce(settings->>'account_state', '') <> ?", [$state]));

        if (!$first) {
            return;
        }

        self::stopPromotions($tenantId, $stop);
        IntegrationLog::write($tenantId, 'whatsapp', 'cloud', 'account', false, $title . '. ' . $reason);
        self::tell($tenantId, "whatsapp.{$state}", $title, $body);
    }

    private static function turnOn(string $tenantId): void
    {
        $changed = self::change($tenantId, ['account_state' => 'active', 'account_reason' => null, 'account_changed_at' => now()->toIso8601String()],
            fn ($q) => $q->whereRaw("settings->>'account_state' in ('disconnected', 'disabled')"));

        if ($changed) {
            IntegrationLog::write($tenantId, 'whatsapp', 'cloud', 'account', true, 'Meta avisó que tu cuenta de WhatsApp volvió a funcionar.');
            self::tell($tenantId, 'whatsapp.active', 'Tu WhatsApp volvió a funcionar', 'Meta activó otra vez tu cuenta. Los avisos vuelven a salir por WhatsApp.');
        }
    }

    private static function stopPromotions(string $tenantId, string $reason): void
    {
        $waiting = DB::table('messages')->where('tenant_id', $tenantId)->where('channel', 'whatsapp')->where('kind', 'campaign')->whereIn('status', ['queued', 'scheduled']);
        $campaigns = (clone $waiting)->where('entity_type', 'campaign')->whereNotNull('entity_id')->distinct()->pluck('entity_id');
        $waiting->update(['status' => 'not_sent', 'error' => 'No enviado: ' . $reason, 'updated_at' => now()]);

        DB::table('marketing_campaigns')->where('tenant_id', $tenantId)->where('channel', 'whatsapp')
            ->where(fn ($q) => $q->where('status', 'sending')->orWhere(fn ($sent) => $sent->where('status', 'sent')->whereIn('id', $campaigns)))
            ->update(['status' => 'blocked', 'stats' => DB::raw("coalesce(stats, '{}'::jsonb) || " . DB::connection()->getPdo()->quote(json_encode(['blocked' => $reason])) . '::jsonb'), 'updated_at' => now()]);
    }

    private static function tell(string $tenantId, string $type, string $title, string $body): void
    {
        $owners = User::where('tenant_id', $tenantId)->where('is_owner', true)->where('status', 'active')->pluck('id')->all();

        foreach ($owners ?: Notifier::adminIds($tenantId) as $userId) {
            Notifier::send($tenantId, $userId, $type, $title, $body, self::LINK, 'settings', null, $type . ':' . now()->format('YmdHis'));
        }
    }

    public static function accountOf(array $entry, array $change): string
    {
        return (string) ($change['value']['waba_info']['waba_id'] ?? $entry['id'] ?? '');
    }

    public static function owns(array $config, array $payload): bool
    {
        $own = (string) ($config['business_account_id'] ?? '');

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $phone = (string) ($change['value']['metadata']['phone_number_id'] ?? '');

                if ($own === '' || self::accountOf((array) $entry, (array) $change) !== $own || ($phone !== '' && $phone !== (string) ($config['phone_number_id'] ?? ''))) {
                    return false;
                }
            }
        }

        return true;
    }

    public static function fromWebhook(Tenant $tenant, array $payload): int
    {
        $config = WhatsApp::config($tenant->id);
        $done = 0;

        if (!$config) {
            return 0;
        }

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = (array) ($change['value'] ?? []);
                $field = $change['field'] ?? null;

                if ($field === 'account_update') {
                    $done += self::accountEvent($tenant, $config, (array) $entry, (array) $change) ? 1 : 0;
                } elseif ($field === 'template_category_update') {
                    $done += WhatsAppTemplates::categoryUpdate($tenant, $value) ? 1 : 0;
                } else {
                    self::statuses($tenant, $value);
                }
            }
        }

        return $done;
    }

    private static function accountEvent(Tenant $tenant, array $config, array $entry, array $change): bool
    {
        $value = (array) ($change['value'] ?? []);
        $event = (string) ($value['event'] ?? '');
        $own = (string) ($config['business_account_id'] ?? '');
        $app = (string) ($value['waba_info']['partner_app_id'] ?? '');
        $since = $config['connected_at'] ?? null;

        if ($own === '' || self::accountOf($entry, $change) !== $own || ($app !== '' && self::embedded($config) && $app !== MetaApp::appId())) {
            return false;
        }

        if ($since && is_numeric($entry['time'] ?? null) && (int) $entry['time'] < Carbon::parse($since)->timestamp) {
            return false;
        }

        if (isset(self::OFF_EVENTS[$event])) {
            self::disconnect($tenant->id, self::OFF_EVENTS[$event]);

            return true;
        }

        $ban = (string) ($value['ban_info']['waba_ban_state'] ?? '');

        if ($event === 'DISABLED_UPDATE' && $ban === 'DISABLE') {
            self::turnOff($tenant->id, 'disabled', 'Meta dice que no se cumplieron sus reglas.', self::DISABLED, 'Meta desactivó tu WhatsApp', 'Meta dice que no se cumplieron sus reglas. Dejamos de enviar por WhatsApp y los avisos salen por correo. Pide una revisión en tu cuenta de Meta.');

            return true;
        }

        if ($event === 'ACCOUNT_RECONNECTED' || ($event === 'DISABLED_UPDATE' && $ban === 'REINSTATE')) {
            self::turnOn($tenant->id);

            return true;
        }

        if (in_array($event, ['ACCOUNT_RESTRICTION', 'ACCOUNT_VIOLATION'], true) || ($event === 'DISABLED_UPDATE' && $ban === 'SCHEDULE_FOR_DISABLE')) {
            IntegrationLog::write($tenant->id, 'whatsapp', 'cloud', 'account', false, 'Meta puso un límite o una advertencia en tu cuenta de WhatsApp.');
            self::tell($tenant->id, 'whatsapp.warning', 'Meta puso una advertencia en tu WhatsApp', 'Revisa el motivo en tu cuenta de Meta. Algunos mensajes podrían no salir; los avisos que no salgan se envían por correo.');

            return true;
        }

        return false;
    }

    private static function statuses(Tenant $tenant, array $value): void
    {
        foreach ((array) ($value['statuses'] ?? []) as $status) {
            $state = (string) ($status['status'] ?? '');

            if ($state === 'failed') {
                foreach ((array) ($status['errors'] ?? []) as $error) {
                    self::failed($tenant->id, (string) ($error['code'] ?? ''));
                }

                continue;
            }

            if (!in_array($state, ['delivered', 'read'], true) || empty($status['id'])) {
                continue;
            }

            $arrived = self::change($tenant->id, ['payment_state' => 'ok', 'test_delivered_at' => now()->toIso8601String()],
                fn ($q) => $q->where('settings->test_message_id', (string) $status['id'])->whereRaw("settings->>'test_delivered_at' is null"));

            if ($arrived) {
                IntegrationLog::write($tenant->id, 'whatsapp', 'cloud', 'account', true, 'El mensaje de prueba llegó: WhatsApp quedó listo.');
            } elseif (($status['pricing']['billable'] ?? null) === true) {
                self::change($tenant->id, ['payment_state' => 'ok'], fn ($q) => $q->where('settings->payment_state', 'unknown'));
            }
        }
    }
}
