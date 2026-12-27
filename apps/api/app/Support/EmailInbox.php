<?php

namespace App\Support;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EmailInbox
{
    private static ?bool $ready = null;

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('whatsapp_conversations') && Schema::hasColumn('whatsapp_conversations', 'channel');
    }

    public static function inboundReady(): bool
    {
        return filled(config('services.inbound_mail.domain')) && filled(config('services.inbound_mail.secret'));
    }

    public static function address(string $tenantId): ?string
    {
        if (!self::inboundReady()) {
            return null;
        }

        return config('services.inbound_mail.local', 'respuestas') . '+' . str_replace('-', '', $tenantId) . '@' . config('services.inbound_mail.domain');
    }

    public static function tenantFrom(string $recipients): ?Tenant
    {
        $local = preg_quote((string) config('services.inbound_mail.local', 'respuestas'), '/');

        if (!preg_match('/' . $local . '\+([0-9a-f]{32})@/i', $recipients, $found)) {
            return null;
        }

        $hex = strtolower($found[1]);
        $id = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);

        return Tenant::find($id);
    }

    public static function status(string $tenantId): array
    {
        return [
            'ready'    => true,
            'outbound' => Messaging::emailReady($tenantId),
            'inbound'  => self::inboundReady(),
        ];
    }

    public static function conversationFor(Tenant $tenant, string $email, ?object $customer, ?string $subject = null): object
    {
        $email = Str::lower(trim($email));
        $row = DB::table('whatsapp_conversations')->where('tenant_id', $tenant->id)->where('channel', 'email')->whereRaw('lower(email) = ?', [$email])->first();

        if ($row) {
            if ($customer && !$row->customer_id) {
                DB::table('whatsapp_conversations')->where('id', $row->id)->update(['customer_id' => $customer->id]);
            }

            return DB::table('whatsapp_conversations')->where('id', $row->id)->first();
        }

        $id = (string) Str::uuid();
        DB::table('whatsapp_conversations')->insert([
            'id'           => $id,
            'tenant_id'    => $tenant->id,
            'customer_id'  => $customer?->id,
            'phone'        => null,
            'channel'      => 'email',
            'email'        => $email,
            'subject'      => $subject ? mb_substr($subject, 0, 255) : null,
            'contact_name' => $customer ? Person::name($customer) : null,
            'status'       => 'open',
            'unread'       => 0,
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);

        return DB::table('whatsapp_conversations')->where('id', $id)->first();
    }

    public static function start(Tenant $tenant, string $customerId, string $subject, string $body, User $user): object
    {
        $customer = DB::table('customers')->where('tenant_id', $tenant->id)->where('id', $customerId)->first(['id', 'first_name', 'last_name', 'email']);

        if (!$customer || !filled($customer->email)) {
            throw ValidationException::withMessages(['customer_id' => 'Ese cliente no tiene correo registrado.']);
        }

        $conversation = self::conversationFor($tenant, $customer->email, $customer, $subject);
        DB::table('whatsapp_conversations')->where('id', $conversation->id)->update(['subject' => mb_substr($subject, 0, 255)]);

        self::reply($tenant, DB::table('whatsapp_conversations')->where('id', $conversation->id)->first(), $body, $user, $subject);

        return DB::table('whatsapp_conversations')->where('id', $conversation->id)->first();
    }

    public static function reply(Tenant $tenant, object $conversation, string $text, ?User $user, ?string $subject = null): object
    {
        $text = trim($text);

        if ($text === '') {
            throw ValidationException::withMessages(['body' => 'Escribe el mensaje.']);
        }

        $config = Messaging::emailConfig($tenant->id);

        if (!$config || !Messaging::emailReady($tenant->id)) {
            throw ValidationException::withMessages(['body' => 'Tu empresa aún no conecta su correo: hazlo en Configuración → Mensajes → Correo.']);
        }

        if ($conversation->customer_id && DB::table('customer_consents')->where('customer_id', $conversation->customer_id)->where('channel', 'email')->where('granted', false)->exists()) {
            throw ValidationException::withMessages(['body' => 'El cliente pidió no recibir correos.']);
        }

        $topic = $subject ?: ($conversation->subject ?? null) ?: 'Mensaje de ' . Messaging::companyName($tenant);
        $topic = $subject ? $topic : (Str::startsWith(Str::lower($topic), 're:') ? $topic : 'Re: ' . $topic);

        try {
            if (($config['provider'] ?? null) !== 'simulated') {
                Messaging::sendWithBackup($config, $conversation->email, $conversation->contact_name, $topic, RichText::fromText($text), $tenant->id);
            }
            $status = ($config['provider'] ?? null) === 'simulated' ? 'simulated' : 'sent';
            $error = null;
        } catch (\Throwable $e) {
            $status = 'failed';
            $error = mb_substr(Messaging::explain($e), 0, 500);
        }

        DB::table('whatsapp_conversations')->where('id', $conversation->id)->update(['unread' => 0]);

        return WhatsApp::record($conversation, [
            'direction' => 'out',
            'type'      => 'text',
            'body'      => $text,
            'subject'   => mb_substr($topic, 0, 255),
            'status'    => $status,
            'sent_by'   => $user?->id,
            'error'     => $error,
            'sent_at'   => $status === 'failed' ? null : now(),
        ]);
    }

    public static function receive(Tenant $tenant, string $from, ?string $fromName, ?string $subject, string $text): object
    {
        $email = Str::lower(trim($from));
        $customer = DB::table('customers')->where('tenant_id', $tenant->id)->whereRaw('lower(email) = ?', [$email])->whereNull('deleted_at')->first(['id', 'first_name', 'last_name']);
        $conversation = self::conversationFor($tenant, $email, $customer, $subject);

        DB::table('whatsapp_conversations')->where('id', $conversation->id)->update([
            'status'          => 'needs_human',
            'handoff_reason'  => 'Respondió por correo',
            'handoff_at'      => now(),
            'last_inbound_at' => now(),
            'unread'          => DB::raw('unread + 1'),
            'contact_name'    => $conversation->contact_name ?: ($fromName ? mb_substr($fromName, 0, 190) : null),
            'subject'         => $subject ? mb_substr($subject, 0, 255) : $conversation->subject,
        ]);

        $message = WhatsApp::record($conversation, [
            'direction' => 'in',
            'type'      => 'text',
            'body'      => mb_substr(self::withoutQuote($text), 0, 20000),
            'subject'   => $subject ? mb_substr($subject, 0, 255) : null,
            'status'    => 'received',
        ]);

        try {
            $current = DB::table('whatsapp_conversations')->where('id', $conversation->id)->first();
            Inbox\Sources::firstInbound($tenant, $current, self::withoutQuote($text), [], now());
            Inbox\Share::run($tenant, $conversation->id);
        } catch (\Throwable $e) {
            report($e);
        }

        $who = $customer ? Person::name($customer) : ($fromName ?: $email);

        foreach (Inbox\Visibility::audience($tenant, DB::table('whatsapp_conversations')->where('id', $conversation->id)->first()) as $userId) {
            Notifier::send($tenant->id, $userId, 'inbox.email', "{$who} respondió por correo", mb_substr(($subject ? "{$subject} · " : '') . self::withoutQuote($text), 0, 300), '/messages/whatsapp', 'conversation', $conversation->id, 'email-in:' . $message->id);
        }

        return $message;
    }

    public static function withoutQuote(string $text): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $text);
        $kept = [];

        foreach ($lines as $line) {
            if (preg_match('/^\s*(El .+ escribió:|On .+ wrote:|-----\s*Original Message|De: .+)$/iu', $line)) {
                break;
            }

            if (str_starts_with(ltrim($line), '>')) {
                continue;
            }

            $kept[] = $line;
        }

        return trim(implode("\n", $kept)) ?: trim($text);
    }
}
