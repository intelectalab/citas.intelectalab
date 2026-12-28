<?php

namespace App\Support\PlatformInbox;

use App\Exceptions\LeadWindowClosed;
use App\Models\User;
use App\Support\Meta\MetaInbox;
use App\Support\PlatformWhatsApp;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Replies
{
    public static function send(object $row, ?string $body, ?array $template, User $user): object
    {
        $name = trim((string) ($template['name'] ?? ''));
        $body = trim((string) $body);

        if ($name !== '' && $row->channel !== 'whatsapp') {
            throw ValidationException::withMessages(['template' => 'Las plantillas son solo para WhatsApp.']);
        }

        if ($name === '' && $body === '') {
            throw ValidationException::withMessages(['body' => 'Escribe el mensaje.']);
        }

        if ($name === '' && !Conversations::windowOpen($row)) {
            if ($row->channel === 'whatsapp') {
                throw new LeadWindowClosed();
            }

            throw ValidationException::withMessages(['body' => 'Pasaron más de 24 horas desde su último mensaje: Meta no deja responder hasta que vuelva a escribir.']);
        }

        $message = match ($row->channel) {
            'whatsapp' => self::whatsapp($row, $body, $name, $template ?? [], $user),
            'web'      => Conversations::record($row, Outbox::sentValues(['ok' => true, 'id' => null], '', $body, null, 'service', 'web') + ['sent_by' => $user->id]),
            default    => self::meta($row, $body, $user),
        };

        if ($message->status === 'failed') {
            return $message;
        }

        DB::table('platform_conversations')->where('id', $row->id)->where('status', 'closed')->update(['status' => 'open']);
        Share::answered($row, $user);
        Contacts::log($row, 'out', $message->template ? $message->body : $body, $user);

        return $message;
    }

    private static function whatsapp(object $row, string $body, string $name, array $template, User $user): object
    {
        $params = array_values((array) ($template['params'] ?? []));
        $language = $template['language'] ?? null;

        if ($name !== '') {
            $found = Outbox::template($name, $language);

            if (($found['status'] ?? null) !== 'APPROVED') {
                throw ValidationException::withMessages(['template' => 'Elige una plantilla aprobada por Meta.']);
            }

            if (count(array_filter($params, fn ($value) => trim((string) $value) !== '')) < (int) ($found['params'] ?? 0)) {
                throw ValidationException::withMessages(['template' => 'Completa todos los datos de la plantilla.']);
            }

            $body = Outbox::filled($name, $params, $language);
        }

        $sent = PlatformWhatsApp::direct((string) $row->phone, $body, $name ?: null, $params, $language);

        return Conversations::record($row, Outbox::sentValues($sent, (string) $row->phone, $body, $name ?: null, Outbox::category($name ?: null, $language)) + ['sent_by' => $user->id]);
    }

    private static function meta(object $row, string $body, User $user): object
    {
        $last = null;

        foreach (MetaInbox::parts($body) as $part) {
            $last = Conversations::record($row, Outbox::sentValues(MetaPage::send($row, $part), $row->external_id, $part, null, 'service', $row->channel) + ['sent_by' => $user->id]);

            if ($last->status === 'failed') {
                break;
            }
        }

        return $last ?? throw ValidationException::withMessages(['body' => 'Escribe un mensaje.']);
    }
}
