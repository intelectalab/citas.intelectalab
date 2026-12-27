<?php

namespace App\Support\Inbox;

use App\Models\User;
use App\Support\Person;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Notes
{
    private static function insert(object $conversation, string $kind, string $body, ?User $user): object
    {
        $id = (string) Str::uuid();
        DB::table('conversation_notes')->insert([
            'id' => $id, 'tenant_id' => $conversation->tenant_id, 'conversation_id' => $conversation->id,
            'user_id' => $user?->id, 'kind' => $kind, 'body' => mb_substr($body, 0, 2000), 'created_at' => now(),
        ]);

        return DB::table('conversation_notes')->where('id', $id)->first();
    }

    public static function add(object $conversation, string $body, User $user): object
    {
        return self::insert($conversation, 'note', trim($body), $user);
    }

    public static function event(object $conversation, string $text, ?User $user = null): object
    {
        return self::insert($conversation, 'event', $text, $user);
    }

    public static function present(object $row, ?string $name): array
    {
        return ['id' => $row->id, 'kind' => $row->kind, 'body' => $row->body, 'user' => $name, 'created_at' => Carbon::parse($row->created_at)->toIso8601String()];
    }

    public static function of(object $conversation, User $viewer): array
    {
        $readable = Visibility::inBranch($viewer, Visibility::branchOf($conversation));

        return DB::table('conversation_notes as n')->leftJoin('users as u', 'u.id', '=', 'n.user_id')
            ->where('n.tenant_id', $conversation->tenant_id)->where('n.conversation_id', $conversation->id)
            ->when(!$readable, fn ($q) => $q->where('n.kind', 'event'))
            ->orderByDesc('n.created_at')->limit(300)->get(['n.*', 'u.first_name', 'u.last_name'])->reverse()
            ->map(fn ($n) => self::present($n, $n->first_name ? Person::name($n) : null))->values()->all();
    }
}
