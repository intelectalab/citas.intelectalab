<?php

namespace App\Support\PlatformInbox;

use App\Models\User;
use App\Support\Inbox\Notes as TenantNotes;
use App\Support\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Notes
{
    public static function add(string $conversationId, string $kind, string $body, ?User $user = null): object
    {
        $id = (string) Str::orderedUuid();
        DB::table('platform_conversation_notes')->insert([
            'id' => $id, 'conversation_id' => $conversationId, 'user_id' => $user?->id, 'kind' => $kind,
            'body' => mb_substr(trim($body), 0, 2000), 'created_at' => Conversations::stamp(),
        ]);

        return DB::table('platform_conversation_notes')->where('id', $id)->first();
    }

    public static function event(string $conversationId, string $text, ?User $user = null): object
    {
        return self::add($conversationId, 'event', $text, $user);
    }

    public static function of(string $conversationId): array
    {
        return DB::table('platform_conversation_notes as n')->leftJoin('users as u', 'u.id', '=', 'n.user_id')->where('n.conversation_id', $conversationId)
            ->orderByDesc('n.created_at')->orderByDesc('n.id')->limit(300)->get(['n.*', 'u.first_name', 'u.last_name'])->reverse()
            ->map(fn ($note) => TenantNotes::present($note, $note->first_name ? Person::name($note) : null))->values()->all();
    }
}
