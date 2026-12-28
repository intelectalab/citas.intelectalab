<?php

namespace App\Support;

use App\Models\Tenant;
use App\Models\User;
use App\Support\Inbox\Visibility;
use Illuminate\Support\Facades\DB;

class HomeMenu
{
    public static function own(User $user): ?string
    {
        $own = Access::ownProfessionalId($user);

        return $own === 'none' ? Access::NO_BRANCH : $own;
    }

    public static function messages(Tenant $tenant, User $user): int
    {
        if (!$user->allows('messages.view') && !$user->allows('messages.own')) {
            return 0;
        }

        return Visibility::scope(DB::table('whatsapp_conversations as c')->where('c.tenant_id', $tenant->id), $user)
            ->where('c.status', '!=', 'closed')
            ->where(fn ($q) => $q->where('c.unread', '>', 0)->orWhere('c.status', 'needs_human'))
            ->count();
    }

    public static function comments(Tenant $tenant, User $user, ?string $branchId): int
    {
        if (!$tenant->hasModule('surveys') || !$user->allows('surveys.view')) {
            return 0;
        }

        return PublicReviews::visible($tenant)
            ->whereRaw("coalesce(trim(s.reply), '') = ''")
            ->when($branchId, fn ($q, $id) => $q->where('s.branch_id', $id))
            ->when(self::own($user), fn ($q, $id) => $q->where('s.professional_id', $id))
            ->count();
    }

    public static function photo(Tenant $tenant): ?string
    {
        $tenant->loadMissing('settings');

        return PublicBooking::page($tenant)['cover_url'];
    }

    public static function conversationsFirst(Tenant $tenant): bool
    {
        return match (RuleCatalog::value($tenant, 'crm.messages_open')) {
            'conversations' => true,
            'sent'          => false,
            default         => WhatsApp::connected($tenant->id) || Meta\MetaInbox::connected($tenant->id),
        };
    }

    public static function present(Tenant $tenant, User $user, ?string $branchId): array
    {
        return [
            'messages' => self::messages($tenant, $user),
            'chats_first' => self::conversationsFirst($tenant),
            'comments' => self::comments($tenant, $user, $branchId),
            'vouchers' => CustomerTransfers::pendingCount($user),
            'photo'    => self::photo($tenant),
        ];
    }
}
