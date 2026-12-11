<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\Tenant;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class Sms
{
    public const MAX_LENGTH = 480;

    public const PROVIDERS = [
        'sns' => [
            'label'  => 'Amazon SNS',
            'fields' => ['key_id' => 'Access key ID', 'secret' => 'Secret access key', 'region' => 'Región', 'sender' => 'Nombre del remitente (Sender ID, opcional)'],
            'hint'   => 'En la consola de AWS: IAM → Usuarios → tu usuario → Credenciales de seguridad → Crear clave de acceso (con permiso sns:Publish). La región es donde activaste SMS, por ejemplo sa-east-1.',
        ],
        'twilio' => [
            'label'  => 'Twilio',
            'fields' => ['key_id' => 'Account SID', 'secret' => 'Auth Token', 'sender' => 'Número de envío o Messaging Service SID'],
            'hint'   => 'En la consola de Twilio: Account Info muestra el Account SID y el Auth Token. El número de envío es el que compraste en Phone Numbers (formato +1...), o el SID de un Messaging Service (empieza con MG).',
        ],
    ];

    private static array $cache = [];

    public static function ready(): bool
    {
        static $ready = null;

        return $ready ??= Schema::hasTable('tenant_integrations') && Schema::hasTable('messages') && self::channelAllowed();
    }

    private static function channelAllowed(): bool
    {
        try {
            $check = DB::selectOne("SELECT pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE conname = 'messages_channel_check'");

            return !$check || str_contains((string) $check->def, 'sms');
        } catch (\Throwable) {
            return false;
        }
    }

    public static function forget(): void
    {
        self::$cache = [];
    }

    public static function simulationAllowed(): bool
    {
        return (bool) config('payments.simulation');
    }

    public static function integration(string $tenantId): ?object
    {
        if (!self::ready()) {
            return null;
        }

        return DB::table('tenant_integrations')->where('tenant_id', $tenantId)->where('kind', 'sms')->first();
    }

    public static function config(string $tenantId): ?array
    {
        if (array_key_exists($tenantId, self::$cache)) {
            return self::$cache[$tenantId];
        }

        $row = self::integration($tenantId);

        if (!$row) {
            return self::$cache[$tenantId] = null;
        }

        $settings = is_string($row->settings) ? (json_decode($row->settings, true) ?: []) : (array) $row->settings;

        try {
            $secret = $row->credentials ? (json_decode(Crypt::decryptString($row->credentials), true) ?: []) : [];
        } catch (\Throwable) {
            $secret = [];
        }

        return self::$cache[$tenantId] = $settings + ['provider' => $row->provider, 'status' => $row->status, 'secret' => $secret['secret'] ?? null, 'updated_at' => $row->updated_at];
    }

    public static function connected(string $tenantId): bool
    {
        $config = self::config($tenantId);

        if (!$config || ($config['status'] ?? 'active') !== 'active') {
            return false;
        }

        if ($config['provider'] === 'simulated') {
            return self::simulationAllowed();
        }

        return isset(self::PROVIDERS[$config['provider']]) && filled($config['key_id'] ?? null) && filled($config['secret'] ?? null)
            && ($config['provider'] !== 'twilio' || filled($config['sender'] ?? null));
    }

    public static function phone(?string $value): string
    {
        $digits = WhatsApp::phone($value);

        return $digits !== '' ? '+' . $digits : '';
    }

    public static function consented(string $tenantId, ?string $customerId): bool
    {
        if (!$customerId || !Schema::hasTable('customer_consents')) {
            return false;
        }

        return (bool) DB::table('customer_consents')->where('tenant_id', $tenantId)->where('customer_id', $customerId)->where('channel', 'sms')->value('granted');
    }

    public static function text(?string $subject, string $body): string
    {
        $plain = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</li>'], ' ', $body)), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');

        return Str::limit($plain !== '' ? $plain : trim((string) $subject), self::MAX_LENGTH, '…');
    }

    public static function fallback(Tenant $tenant, array $data): ?object
    {
        $customer = $data['customer'] ?? null;

        if (!$customer instanceof Customer || ($data['kind'] ?? '') === 'campaign' || !self::connected($tenant->id)) {
            return null;
        }

        $phone = self::phone($customer->phone);

        if ($phone === '' || !self::consented($tenant->id, $customer->id)) {
            return null;
        }

        if (!MessageQuota::state($tenant, 'sms', 1)['enough']) {
            MessageQuota::warn($tenant, 'sms');

            return null;
        }

        $dedupe = !empty($data['dedupe_key']) ? 'sms:' . $data['dedupe_key'] : null;

        if ($dedupe && DB::table('messages')->where('tenant_id', $tenant->id)->where('dedupe_key', $dedupe)->exists()) {
            return null;
        }

        $scheduled = $data['scheduled_at'] ?? null;
        $future = $scheduled && \Illuminate\Support\Carbon::parse($scheduled)->isFuture();
        $id = (string) Str::uuid();

        DB::table('messages')->insert([
            'id'           => $id,
            'tenant_id'    => $tenant->id,
            'customer_id'  => $customer->id,
            'branch_id'    => $data['branch_id'] ?? null,
            'channel'      => 'sms',
            'kind'         => $data['kind'],
            'status'       => $future ? 'scheduled' : 'queued',
            'to_address'   => $phone,
            'to_name'      => Person::name($customer),
            'subject'      => mb_substr((string) $data['subject'], 0, 255),
            'body'         => self::text($data['subject'] ?? null, (string) $data['body']),
            'scheduled_at' => $scheduled ? \Illuminate\Support\Carbon::parse($scheduled)->utc() : null,
            'entity_type'  => $data['entity_type'] ?? null,
            'entity_id'    => $data['entity_id'] ?? null,
            'dedupe_key'   => $dedupe,
            'created_by'   => ($data['user'] ?? null)?->id,
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);

        if (!$future) {
            Messaging::kick($tenant->id);
        }

        return DB::table('messages')->where('id', $id)->first();
    }

    public static function deliver(object $message): string
    {
        $config = self::config($message->tenant_id);

        if (!self::connected($message->tenant_id)) {
            DB::table('messages')->where('id', $message->id)->update(['status' => 'not_sent', 'error' => 'No enviado: el SMS de la empresa no está conectado (Configuración → Integraciones → SMS).', 'updated_at' => now()]);

            return 'not_sent';
        }

        if ($config['provider'] === 'simulated') {
            DB::table('messages')->where('id', $message->id)->update(['status' => 'simulated', 'provider' => 'simulated', 'sent_at' => now(), 'error' => null, 'updated_at' => now()]);
            self::warnQuota($message->tenant_id);

            return 'sent';
        }

        $result = self::send($config, (string) $message->to_address, (string) $message->body);
        IntegrationLog::write($message->tenant_id, 'sms', $config['provider'], 'send', $result['ok'], $result['message']);

        if ($result['ok']) {
            DB::table('messages')->where('id', $message->id)->update(['status' => 'sent', 'provider' => $config['provider'], 'sent_at' => now(), 'error' => null, 'updated_at' => now()]);
            self::warnQuota($message->tenant_id);

            return 'sent';
        }

        $attempts = (int) $message->attempts + 1;
        $final = $attempts >= Messaging::MAX_ATTEMPTS || !$result['retry'];

        DB::table('messages')->where('id', $message->id)->update([
            'status'       => $final ? 'failed' : 'queued',
            'scheduled_at' => $final ? $message->scheduled_at : now()->addMinutes(5 * $attempts),
            'error'        => mb_substr((string) $result['message'], 0, 500),
            'updated_at'   => now(),
        ]);

        return 'failed';
    }

    private static function warnQuota(string $tenantId): void
    {
        try {
            if ($tenant = Tenant::find($tenantId)) {
                MessageQuota::warn($tenant, 'sms');
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function send(array $config, string $to, string $text): array
    {
        $label = self::PROVIDERS[$config['provider']]['label'] ?? 'El proveedor de SMS';

        try {
            $response = match ($config['provider']) {
                'twilio' => Http::asForm()->withBasicAuth((string) $config['key_id'], (string) $config['secret'])->acceptJson()->timeout(20)
                    ->post(self::twilioUrl("/2010-04-01/Accounts/{$config['key_id']}/Messages.json"), array_filter([
                        'To'                  => $to,
                        'Body'                => $text,
                        'From'                => str_starts_with((string) $config['sender'], 'MG') ? null : $config['sender'],
                        'MessagingServiceSid' => str_starts_with((string) $config['sender'], 'MG') ? $config['sender'] : null,
                    ])),
                'sns' => self::sns($config, array_filter([
                    'Action'      => 'Publish',
                    'PhoneNumber' => $to,
                    'Message'     => $text,
                    'MessageAttributes.entry.1.Name'              => 'AWS.SNS.SMS.SMSType',
                    'MessageAttributes.entry.1.Value.DataType'    => 'String',
                    'MessageAttributes.entry.1.Value.StringValue' => 'Transactional',
                    'MessageAttributes.entry.2.Name'              => filled($config['sender'] ?? null) ? 'AWS.SNS.SMS.SenderID' : null,
                    'MessageAttributes.entry.2.Value.DataType'    => filled($config['sender'] ?? null) ? 'String' : null,
                    'MessageAttributes.entry.2.Value.StringValue' => filled($config['sender'] ?? null) ? $config['sender'] : null,
                    'Version'     => '2010-03-31',
                ])),
                default => null,
            };
        } catch (ConnectionException) {
            return ['ok' => false, 'retry' => true, 'message' => "No se pudo conectar con {$label}."];
        }

        if (!$response) {
            return ['ok' => false, 'retry' => false, 'message' => 'Elige el proveedor de SMS.'];
        }

        if ($response->successful()) {
            return ['ok' => true, 'retry' => false, 'message' => "{$label} aceptó el SMS."];
        }

        return ['ok' => false, 'retry' => $response->serverError() || $response->status() === 429, 'message' => self::explain($label, $response->status(), $response->body())];
    }

    public static function check(array $config): array
    {
        $label = self::PROVIDERS[$config['provider']]['label'] ?? 'El proveedor de SMS';

        try {
            $response = match ($config['provider']) {
                'twilio' => Http::withBasicAuth((string) $config['key_id'], (string) $config['secret'])->acceptJson()->timeout(15)
                    ->get(self::twilioUrl("/2010-04-01/Accounts/{$config['key_id']}.json")),
                'sns' => self::sns($config, ['Action' => 'GetSMSAttributes', 'Version' => '2010-03-31']),
                default => null,
            };
        } catch (ConnectionException) {
            return ['ok' => false, 'message' => "No se pudo conectar con {$label}."];
        }

        if (!$response) {
            return ['ok' => false, 'message' => 'Elige el proveedor de SMS.'];
        }

        return $response->successful()
            ? ['ok' => true, 'message' => "{$label} reconoce las credenciales."]
            : ['ok' => false, 'message' => self::explain($label, $response->status(), $response->body())];
    }

    private static function twilioUrl(string $path): string
    {
        return rtrim((string) config('services.sms.twilio_url', 'https://api.twilio.com'), '/') . $path;
    }

    private static function sns(array $config, array $params)
    {
        $region = (string) ($config['region'] ?? 'sa-east-1');
        $base = (string) config('services.sms.sns_url', '');
        $url = $base !== '' ? rtrim($base, '/') . '/' : "https://sns.{$region}.amazonaws.com/";
        $body = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $headers = Mail\SesSigner::headers('POST', $url, $body, (string) $config['key_id'], (string) $config['secret'], $region, null, 'sns');

        return Http::withHeaders($headers)->withBody($body, 'application/x-www-form-urlencoded')->timeout(20)->post($url);
    }

    private static function explain(string $label, int $status, string $body): string
    {
        return match (true) {
            $status === 401, $status === 403 => "{$label} rechazó las credenciales: cópialas de nuevo desde su panel.",
            $status === 400 && str_contains($body, '21211'), $status === 400 && str_contains($body, 'InvalidParameter') => "{$label} dice que el número del cliente no es válido.",
            $status === 429 => "{$label} pidió esperar: se reintentará en unos minutos.",
            $status >= 500 => "{$label} no respondió bien: se reintentará en unos minutos.",
            default => "{$label} no aceptó el SMS (código {$status}).",
        };
    }
}
