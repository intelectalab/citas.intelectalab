<?php

namespace App\Support\PlatformInbox;

use App\Models\User;
use App\Support\LeadActivity;
use App\Support\LeadCrm;
use App\Support\Notifier;
use App\Support\Subscriptions;
use App\Support\WebLeads;
use App\Support\WhatsApp;
use Illuminate\Support\Facades\DB;

class Contacts
{
    private const OPTIONS = 10;

    public static function matches(?string $phone, ?string $email): array
    {
        $key = WebLeads::phoneKey($phone);
        $digits = strlen($key) >= 8 ? [$key, strlen($key) === 9 ? "51{$key}" : $key] : null;
        $email = mb_strtolower(trim((string) $email));

        if (!$digits && $email === '') {
            return ['leads' => collect(), 'tenants' => collect()];
        }

        $same = fn ($q) => $q->when($digits, fn ($w) => $w->orWhereRaw("regexp_replace(coalesce(phone, ''), '\\D', '', 'g') in (?, ?)", $digits))
            ->when($email !== '', fn ($w) => $w->orWhereRaw('lower(email) = ?', [$email]));
        $leads = DB::table('web_leads')->where($same)->orderByRaw("case when stage = 'lost' then 1 else 0 end")->orderByDesc('created_at')->limit(self::OPTIONS)->get(['id', 'name', 'business', 'stage', 'tenant_id']);
        $owners = User::whereNotNull('tenant_id')->where('status', 'active')->where($same)->limit(self::OPTIONS)->get(['id', 'tenant_id'])
            ->filter(fn (User $user) => in_array($user->id, Notifier::adminIds($user->tenant_id), true));
        $tenants = DB::table('tenants')->whereNull('deleted_at')->whereIn('id', $owners->pluck('tenant_id')->unique()->all())->get(['id', 'name']);

        return ['leads' => $leads, 'tenants' => $tenants];
    }

    public static function link(object $row): object
    {
        if ($row->lead_id || $row->tenant_ref) {
            return $row;
        }

        $found = self::matches($row->phone, $row->email);
        $tenants = $row->channel === 'web' ? collect() : $found['tenants'];
        $cards = $found['leads']->map(fn ($lead) => $lead->tenant_id ?: $lead->id)->merge($tenants->pluck('id'))->unique();

        if ($cards->count() !== 1 || ($row->channel === 'web' && $found['tenants']->isNotEmpty())) {
            return $row;
        }

        $lead = $found['leads']->first();
        $values = ['lead_id' => $lead?->id, 'tenant_ref' => $lead?->tenant_id ?: $tenants->first()?->id];
        DB::table('platform_conversations')->where('id', $row->id)->update($values + ['updated_at' => now()]);

        return Conversations::row($row->id);
    }

    public static function choose(object $row, ?string $leadId, ?string $tenantId, User $user): void
    {
        $lead = $leadId ? DB::table('web_leads')->where('id', $leadId)->first(['id', 'name', 'tenant_id']) : null;
        $tenant = $tenantId ? DB::table('tenants')->whereNull('deleted_at')->where('id', $tenantId)->first(['id', 'name']) : null;
        abort_unless($lead || $tenant, 404, 'Esa ficha ya no existe.');
        DB::table('platform_conversations')->where('id', $row->id)->update(array_filter([
            'lead_id' => $lead?->id, 'tenant_ref' => $tenant->id ?? $lead?->tenant_id,
        ]) + ['updated_at' => now()]);
        Notes::event($row->id, 'La conversación quedó unida a ' . ($lead->name ?? $tenant->name) . '.', $user);
    }

    public static function panel(object $row): array
    {
        $lead = $row->lead_id ? LeadCrm::find($row->lead_id) : null;
        $lead = $lead ? LeadCrm::present($lead) : null;
        $tenantId = $row->tenant_ref ?? ($lead['tenant_id'] ?? null);
        $tenant = $tenantId ? DB::table('tenants')->where('id', $tenantId)->first(['id', 'name']) : null;
        $subscription = $tenant ? Subscriptions::latest($tenant->id) : null;
        $found = $lead || $tenant ? ['leads' => collect(), 'tenants' => collect()] : self::matches($row->phone, $row->email);

        return [
            'lead'    => $lead ? array_intersect_key($lead, array_flip(['id', 'name', 'business', 'business_type_name', 'stage', 'stage_label', 'interest', 'interest_label', 'owner_name'])) : null,
            'tenant'  => $tenant ? ['id' => $tenant->id, 'name' => $tenant->name, 'plan' => $subscription?->plan?->getAttribute('name')] : null,
            'matches' => $found['leads']->map(fn ($l) => ['kind' => 'lead', 'id' => $l->id, 'name' => $l->name, 'detail' => trim(($l->business ? $l->business . ' · ' : '') . (WebLeads::STAGES[$l->stage] ?? $l->stage))])
                ->concat($found['tenants']->map(fn ($t) => ['kind' => 'tenant', 'id' => $t->id, 'name' => $t->name, 'detail' => 'Empresa que ya usa el sistema']))->values()->all(),
        ];
    }

    public static function toCrm(object $row, array $values, User $user): string
    {
        $phone = $row->phone ?: ($values['phone'] ?? null);
        $id = WebLeads::create([
            'name'          => $values['name'],
            'phone'         => $phone,
            'email'         => $values['email'] ?? $row->email,
            'business'      => $values['business'] ?? null,
            'business_type' => $values['business_type'] ?? null,
            'source'        => $row->channel === 'web' ? 'chatbot' : ($row->channel === 'whatsapp' ? 'whatsapp' : 'manual'),
            'utm'           => $row->channel === 'whatsapp' || $row->channel === 'web' ? [] : ['source' => $row->channel],
            'tenant_id'     => null,
            'note'          => 'Vino de la bandeja: ' . Conversations::channel($row->channel) . '.',
            'owner_id'      => $row->assigned_to,
        ], $user);

        DB::table('platform_conversations')->where('id', $row->id)->update(['lead_id' => $id, 'contact_name' => $row->contact_name ?: $values['name'], 'updated_at' => now()]);
        DB::table('platform_messages')->where('conversation_id', $row->id)->whereNull('lead_id')->update(['lead_id' => $id]);
        self::transcript($row, $id, $user);
        Notes::event($row->id, 'Pasó la conversación al CRM.', $user);

        return $id;
    }

    private static function transcript(object $row, string $leadId, User $user): void
    {
        $lines = DB::table('platform_messages')->where('conversation_id', $row->id)->orderByDesc('created_at')->orderByDesc('id')->limit(60)->get(['direction', 'body', 'by_assistant'])->reverse()
            ->map(fn ($m) => ($m->direction === 'in' ? 'Contacto: ' : ($m->by_assistant ? 'Asistente: ' : 'Equipo: ')) . $m->body)->implode("\n");

        if ($lines === '') {
            return;
        }

        WebLeads::event($leadId, 'chat', null, null, mb_substr($lines, 0, 20000), $user);

        if (DB::table('platform_messages')->where('conversation_id', $row->id)->where('direction', 'out')->whereNotNull('sent_by')->exists()) {
            LeadActivity::contacted(DB::table('web_leads')->where('id', $leadId)->first(), $user);
        }
    }

    public static function log(object $row, string $direction, string $body, ?User $user = null): void
    {
        if (!$row->lead_id || !($lead = DB::table('web_leads')->where('id', $row->lead_id)->first())) {
            return;
        }

        WebLeads::event($lead->id, $row->channel === 'whatsapp' ? 'whatsapp' : 'chat', null, null, $body, $user, ['direction' => $direction, 'conversation_id' => $row->id]);
        DB::table('web_leads')->where('id', $lead->id)->update(['updated_at' => now()]);

        if ($direction === 'out' && $user) {
            LeadActivity::contacted($lead, $user);
        }
    }

    public static function fromCrm(object $lead, string $body, array $sent, User $user, ?string $template): void
    {
        $phone = WhatsApp::phone($lead->phone);

        if ($phone === '') {
            return;
        }

        $row = Conversations::open('whatsapp', $phone, ['contact_name' => $lead->name]);

        if (!$row->lead_id) {
            DB::table('platform_conversations')->where('id', $row->id)->update(['lead_id' => $lead->id, 'tenant_ref' => $row->tenant_ref ?? $lead->tenant_id]);
            $row = Conversations::row($row->id);
        }

        Conversations::record($row, Outbox::sentValues($sent, $phone, $body, $template) + ['sent_by' => $user->id]);
        Share::answered($row, $user);
    }
}
