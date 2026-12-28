<?php

namespace App\Support\PlatformInbox;

use App\Support\Queues;
use App\Jobs\SortPlatformConversationJob;
use App\Support\Rls;
use App\Support\WebSite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SiteChat
{
    private static function key(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function start(string $leadId, array $values, array $transcript): string
    {
        $token = Str::random(48);
        $id = Rls::bypass(fn () => DB::transaction(function () use ($token, $leadId, $values, $transcript) {
            $row = Conversations::open('web', self::key($token), ['contact_name' => $values['name'], 'phone' => $values['phone'] ?? null, 'email' => $values['email'] ?? null]);
            $lead = DB::table('web_leads')->where('id', $leadId)->first(['id', 'tenant_id']);
            DB::table('platform_conversations')->where('id', $row->id)->update([
                'lead_id' => $lead?->id, 'tenant_ref' => $lead?->tenant_id, 'source' => 'web', 'first_inbound_at' => now(), 'last_inbound_at' => now(), 'unread' => 1,
                'status' => !empty($values['person']) ? 'needs_human' : 'open', 'handoff_reason' => !empty($values['person']) ? 'Pidió hablar con una persona en el chat del sitio.' : null,
            ]);
            $row = Conversations::row($row->id);

            foreach ($transcript as $line) {
                $text = trim(strip_tags((string) $line['text']));

                if ($text !== '') {
                    Conversations::record($row, $line['from'] === 'user' ? ['direction' => 'in', 'status' => 'received', 'body' => $text] : ['direction' => 'out', 'status' => 'sent', 'by_assistant' => true, 'body' => $text]);
                }
            }

            $data = trim(strip_tags('Dejé mis datos: ' . $values['name'] . ', ' . ($values['phone'] ?? '')));
            Conversations::record($row, ['direction' => 'in', 'status' => 'received', 'body' => $data]);

            return $row->id;
        }));
        Queues::run(new SortPlatformConversationJob($id), fn () => Inbound::sort($id));

        return $token;
    }

    private static function find(string $token): object
    {
        abort_unless((bool) WebSite::settings()['chat_enabled'], 404);
        $row = preg_match('/^[A-Za-z0-9]{48}$/', $token) ? DB::table('platform_conversations')->where('channel', 'web')->where('external_id', self::key($token))
            ->where('created_at', '>=', now()->subDays((int) config('inbox.chat_days')))->first() : null;
        abort_unless($row !== null, 404, 'Este chat ya terminó. Empieza uno nuevo.');

        return $row;
    }

    public static function post(string $token, string $text): array
    {
        return Rls::bypass(function () use ($token, $text) {
            $row = self::find($token);
            $today = DB::table('platform_messages')->where('conversation_id', $row->id)->where('direction', 'in')->where('created_at', '>=', now()->subDay())->count();
            abort_if($today >= (int) config('inbox.chat_messages'), 429, 'Ya nos escribiste muchos mensajes por hoy. Una persona del equipo te responderá.');
            Inbound::store('web', $row->external_id, 'web-' . Str::uuid(), $text, now());

            return self::messages($token);
        });
    }

    public static function messages(string $token): array
    {
        return Rls::bypass(function () use ($token) {
            $row = self::find($token);

            return DB::table('platform_messages as m')->leftJoin('users as u', 'u.id', '=', 'm.sent_by')->where('m.conversation_id', $row->id)
                ->orderByDesc('m.created_at')->orderByDesc('m.id')->limit(100)->get(['m.id', 'm.direction', 'm.body', 'm.by_assistant', 'm.created_at', 'u.first_name'])->reverse()
                ->map(fn ($m) => ['id' => $m->id, 'from' => $m->direction === 'in' ? 'me' : ($m->by_assistant ? 'bot' : 'team'), 'name' => $m->first_name, 'text' => $m->body, 'at' => Conversations::iso($m->created_at)])->values()->all();
        });
    }
}
