<?php

namespace App\Support;

use App\Exceptions\LeadWindowClosed;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LeadActivity
{
    public const PAGE = 50;

    public static function list(string $leadId, ?string $cursor = null): array
    {
        $query = DB::table('web_lead_events')->where('lead_id', $leadId);

        if ($after = LeadCrm::cursor($cursor, 2)) {
            $query->whereRaw('(created_at, id) < (?::timestamptz, ?::uuid)', $after);
        }

        $rows = $query->orderByDesc('created_at')->orderByDesc('id')->limit(self::PAGE + 1)->get();
        $page = $rows->take(self::PAGE);
        $last = $page->last();

        return [
            'items'       => $page->map(fn ($event) => self::present($event))->values()->all(),
            'next_cursor' => $rows->count() > self::PAGE ? base64_encode((string) json_encode([$last->created_at, $last->id])) : null,
        ];
    }

    public static function present(object $event): array
    {
        $meta = json_decode((string) $event->meta, true) ?: [];

        return [
            'id'         => $event->id,
            'kind'       => $event->kind,
            'from'       => $event->from_stage,
            'to'         => $event->to_stage,
            'from_label' => $event->from_stage ? (WebLeads::STAGES[$event->from_stage] ?? $event->from_stage) : null,
            'to_label'   => $event->to_stage ? (WebLeads::STAGES[$event->to_stage] ?? $event->to_stage) : null,
            'body'       => $event->body,
            'user_name'  => $event->user_name,
            'at'         => LeadCrm::iso($event->created_at),
            'answered'   => $meta['answered'] ?? null,
            'incoming'   => ($meta['direction'] ?? null) === 'in',
        ];
    }

    public static function contacted(object $lead, User $user): void
    {
        $moved = DB::table('web_leads')->where('id', $lead->id)->where('stage', 'new')->update(['stage' => 'contacted', 'stage_since' => now(), 'updated_at' => now()]);

        if ($moved) {
            WebLeads::event($lead->id, 'stage', 'new', 'contacted', null, $user);
        }
    }

    public static function record(object $lead, array $values, User $user): string
    {
        $kind = $values['kind'];
        $body = trim((string) ($values['body'] ?? ''));

        return match ($kind) {
            'note'     => self::note($lead, $body, $user),
            'call'     => self::call($lead, $body, (bool) ($values['answered'] ?? false), $user),
            'email'    => self::email($lead, $body, trim((string) ($values['subject'] ?? '')), $user),
            'whatsapp' => self::whatsapp($lead, $body, $values['template'] ?? null, (bool) ($values['manual'] ?? false), $user),
            default    => throw ValidationException::withMessages(['kind' => 'Elige qué quieres anotar.']),
        };
    }

    private static function save(object $lead, string $kind, ?string $body, User $user, array $meta = []): void
    {
        WebLeads::event($lead->id, $kind, null, null, $body, $user, $meta);
        DB::table('web_leads')->where('id', $lead->id)->update(['updated_at' => now()]);
    }

    private static function text(string $body, string $message): void
    {
        if (mb_strlen($body) < 2) {
            throw ValidationException::withMessages(['body' => $message]);
        }
    }

    private static function note(object $lead, string $body, User $user): string
    {
        self::text($body, 'Escribe la nota.');
        self::save($lead, 'note', $body, $user);

        return 'Nota guardada.';
    }

    private static function call(object $lead, string $body, bool $answered, User $user): string
    {
        self::save($lead, 'call', $body !== '' ? $body : null, $user, ['answered' => $answered]);

        if ($answered) {
            self::contacted($lead, $user);
        }

        return 'Llamada anotada.';
    }

    private static function email(object $lead, string $body, string $subject, User $user): string
    {
        self::text($body, 'Escribe el correo.');

        if (!$lead->email) {
            throw ValidationException::withMessages(['kind' => 'Este interesado no tiene correo anotado.']);
        }

        $subject = $subject !== '' ? $subject : 'Mensaje de ' . PlatformMail::productName();

        if (!PlatformMail::trySend($lead->email, $subject, '<p>' . nl2br(e($body)) . '</p>')) {
            throw ValidationException::withMessages(['body' => 'El correo no salió. Revisa el correo de la plataforma en Configuración o que la dirección esté bien escrita.']);
        }

        self::save($lead, 'email', "{$subject}\n{$body}", $user, ['direction' => 'out']);
        self::contacted($lead, $user);

        return 'Correo enviado.';
    }

    private static function whatsapp(object $lead, string $body, ?array $template, bool $manual, User $user): string
    {
        if (!$manual) {
            $name = trim((string) ($template['name'] ?? ''));

            if ($name === '') {
                self::text($body, 'Escribe el mensaje.');

                if (!LeadCrm::windowOpen($lead->id)) {
                    throw new LeadWindowClosed();
                }
            }

            $sent = PlatformWhatsApp::direct((string) $lead->phone, $body, $name ?: null, (array) ($template['params'] ?? []), $template['language'] ?? null);

            if (!$sent['ok']) {
                throw ValidationException::withMessages(['body' => $sent['message']]);
            }

            $body = $name !== '' ? self::filled($name, (array) ($template['params'] ?? []), $template['language'] ?? null) : $body;
            PlatformInbox\Contacts::fromCrm($lead, $body, $sent, $user, $name ?: null);
        } else {
            self::text($body, 'Escribe el mensaje.');
        }

        self::save($lead, 'whatsapp', $body, $user, ['direction' => 'out'] + ($manual ? ['manual' => true] : []));
        self::contacted($lead, $user);

        return $manual ? 'Quedó anotado.' : 'WhatsApp enviado.';
    }

    private static function filled(string $name, array $params, ?string $language): string
    {
        $row = collect(PlatformWhatsApp::catalog())->first(fn ($t) => $t['name'] === $name && (!$language || $t['language'] === $language));
        $text = (string) ($row['body'] ?? "Plantilla «{$name}»");

        foreach (array_values($params) as $index => $value) {
            $text = preg_replace('/\{\{\s*' . ($index + 1) . '\s*\}\}/', addcslashes((string) $value, '\\$'), $text) ?? $text;
        }

        return $text;
    }
}
