<?php

namespace App\Support;

use App\Models\SaaSPlan;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LeadProposals
{
    public const CHANNELS = ['whatsapp' => 'WhatsApp', 'email' => 'Correo', 'link' => 'Copiar enlace'];

    private static function amount(SaaSPlan $plan, string $cycle, ?object $coupon): float
    {
        $price = Subscriptions::price($plan, $cycle);

        if (!$coupon) {
            return $price;
        }

        return round($price - PlanCoupons::discount((object) ['percent_off' => $coupon->percent_off, 'amount_off' => $coupon->amount_off, 'cycles_left' => $coupon->months], $price, $cycle), 2);
    }

    public static function quote(string $planId, string $cycle, ?string $code): array
    {
        $plan = SaaSPlan::where('status', 'active')->where('is_public_catalog', true)->find($planId);

        if (!$plan) {
            throw ValidationException::withMessages(['plan_id' => 'Ese plan ya no se ofrece. Elige otro.']);
        }

        $price = Subscriptions::price($plan, $cycle);

        if ($price <= 0) {
            throw ValidationException::withMessages(['cycle' => 'Ese plan no tiene precio para esa forma de pago.']);
        }

        $coupon = trim((string) $code) !== '' ? PlanCoupons::check((string) $code, $plan->id, 'coupon_code') : null;
        $amount = self::amount($plan, $cycle, $coupon);

        return ['plan' => $plan, 'coupon' => $coupon, 'price' => $price, 'amount' => $amount, 'discount' => round($price - $amount, 2)];
    }

    public static function presentQuote(array $quote, string $cycle): array
    {
        $money = fn (float $value) => number_format($value, 2, '.', '');

        return [
            'plan_id'         => $quote['plan']->id,
            'plan_name'       => $quote['plan']->name,
            'cycle'           => $cycle,
            'price'           => $money($quote['price']),
            'discount'        => $money($quote['discount']),
            'amount'          => $money($quote['amount']),
            'currency'        => $quote['plan']->currency,
            'currency_symbol' => Currency::present($quote['plan']->currency)['symbol'],
            'coupon_text'     => $quote['coupon'] ? PlanCoupons::text($quote['coupon']) : null,
        ];
    }

    public static function create(object $lead, array $values, User $user): array
    {
        $quote = self::quote($values['plan_id'], $values['cycle'], $values['coupon_code'] ?? null);
        $channel = $values['channel'];

        if ($channel === 'email' && !$lead->email) {
            throw ValidationException::withMessages(['channel' => 'Este interesado no tiene correo. Anótalo o envía el enlace de otra forma.']);
        }

        if ($channel === 'whatsapp' && WhatsApp::phone($lead->phone) === '') {
            throw ValidationException::withMessages(['channel' => 'Este interesado no tiene un celular para WhatsApp.']);
        }

        $settings = LeadCrm::settings();
        $token = Str::random(40);
        $id = (string) Str::uuid();
        $expires = now()->addDays((int) $settings['proposal_days']);
        $shown = self::presentQuote($quote, $values['cycle']);

        DB::transaction(function () use ($lead, $quote, $values, $user, $settings, $token, $id, $expires, $shown, $channel) {
            DB::table('web_lead_proposals')->insert([
                'id'         => $id,
                'lead_id'    => $lead->id,
                'plan_id'    => $quote['plan']->id,
                'cycle'      => $values['cycle'],
                'coupon_id'  => $quote['coupon']->id ?? null,
                'amount'     => $quote['amount'],
                'currency'   => $quote['plan']->currency,
                'token_hash' => hash('sha256', $token),
                'channel'    => $channel,
                'expires_at' => $expires->toIso8601String(),
                'created_by' => $user->id,
                'created_at' => now()->toIso8601String(),
            ]);
            DB::table('web_leads')->where('id', $lead->id)->update([
                'plan_id'       => $quote['plan']->id,
                'monthly_value' => round($values['cycle'] === 'yearly' ? $quote['price'] / 12 : $quote['price'], 2),
                'updated_at'    => now(),
            ]);
            WebLeads::event($lead->id, 'proposal', null, null, "Propuesta del plan {$shown['plan_name']}, pago " . ($values['cycle'] === 'yearly' ? 'anual' : 'mensual') . ": primer pago de {$shown['currency_symbol']} {$shown['amount']}.", $user, ['proposal_id' => $id, 'channel' => $channel]);
            LeadTasks::closeSystem($lead->id, [LeadTasks::ASK_PROPOSAL], $user);
            LeadTasks::create($lead->id, LeadTasks::ASK_PROPOSAL, LeadTasks::dayAt((int) $settings['proposal_task_days']), $lead->owner_id ?? $user->id, null, false);
        });

        $url = rtrim((string) config('app.frontend_url'), '/') . '/register?propuesta=' . $token;
        $sent = self::deliver($lead, $channel, $shown, $url);

        if ($sent['ok'] && $channel !== 'link') {
            LeadActivity::contacted($lead, $user);
        }

        return $shown + ['id' => $id, 'url' => $url, 'expires_at' => $expires->toIso8601String(), 'sent' => $sent['ok'], 'message' => $sent['message']];
    }

    private static function deliver(object $lead, string $channel, array $shown, string $url): array
    {
        $first = Str::before(trim((string) $lead->name), ' ');
        $amount = "{$shown['currency_symbol']} {$shown['amount']}";
        $params = [$first, $shown['plan_name'], $amount, $url];

        if ($channel === 'email') {
            $body = '<p>Hola, ' . e($first) . '.</p><p>Preparamos esta propuesta para ti: plan <strong>' . e($shown['plan_name']) . '</strong>. Tu primer pago es de <strong>' . e($amount) . '</strong>, con IGV incluido.</p>'
                . '<p><a href="' . e($url) . '">Ver la propuesta y crear mi cuenta</a></p>';
            $ok = PlatformMail::trySend((string) $lead->email, 'Tu propuesta de ' . PlatformMail::productName(), $body);

            return ['ok' => $ok, 'message' => $ok ? 'Propuesta enviada por correo.' : 'La propuesta está lista, pero el correo no salió. Copia el enlace y envíalo tú.'];
        }

        if ($channel === 'whatsapp') {
            $template = PlatformWhatsApp::template('proposal');

            if (!$template && !LeadCrm::windowOpen($lead->id)) {
                return ['ok' => false, 'message' => 'La propuesta está lista, pero WhatsApp exige una plantilla aprobada para escribirle. Copia el enlace y envíalo tú.'];
            }

            $sent = PlatformWhatsApp::direct((string) $lead->phone, PlatformWhatsApp::text('proposal', $params), $template, $params);

            return ['ok' => $sent['ok'], 'message' => $sent['ok'] ? 'Propuesta enviada por WhatsApp.' : "La propuesta está lista, pero no se envió: {$sent['message']} Copia el enlace y envíalo tú."];
        }

        return ['ok' => true, 'message' => 'Enlace listo para copiar.'];
    }

    public static function forLead(string $leadId): array
    {
        return DB::table('web_lead_proposals as r')->join('saas_plans as p', 'p.id', '=', 'r.plan_id')->leftJoin('saas_coupons as c', 'c.id', '=', 'r.coupon_id')
            ->where('r.lead_id', $leadId)->orderByDesc('r.created_at')->limit(50)->get(['r.*', 'p.name as plan_name', 'c.code as coupon_code'])
            ->map(fn ($row) => [
                'id'              => $row->id,
                'plan_id'         => $row->plan_id,
                'plan_name'       => $row->plan_name,
                'cycle'           => $row->cycle,
                'coupon_code'     => $row->coupon_code,
                'amount'          => (string) $row->amount,
                'currency'        => $row->currency,
                'currency_symbol' => Currency::present($row->currency)['symbol'],
                'channel'         => $row->channel,
                'expires_at'      => LeadCrm::iso($row->expires_at),
                'seen_at'         => LeadCrm::iso($row->seen_at),
                'used_at'         => LeadCrm::iso($row->used_at),
                'created_at'      => LeadCrm::iso($row->created_at),
                'state'           => $row->used_at ? 'used' : (Carbon::parse($row->expires_at)->isPast() ? 'expired' : ($row->seen_at ? 'seen' : 'sent')),
            ])->all();
    }

    private static function read(string $token, bool $lock = false): ?array
    {
        $row = DB::table('web_lead_proposals')->where('token_hash', hash('sha256', $token))->when($lock, fn ($q) => $q->lockForUpdate())->first();

        if (!$row) {
            return null;
        }

        $plan = SaaSPlan::find($row->plan_id);
        $coupon = $row->coupon_id ? DB::table('saas_coupons')->where('id', $row->coupon_id)->first() : null;
        $offered = $plan && $plan->status === 'active' && $plan->is_public_catalog;
        $state = match (true) {
            (bool) $row->used_at                         => 'used',
            Carbon::parse($row->expires_at)->isPast()    => 'expired',
            !$offered || abs(self::amount($plan, $row->cycle, $coupon) - (float) $row->amount) >= 0.005 => 'changed',
            default                                      => 'valid',
        };

        return ['row' => $row, 'plan' => $offered ? $plan : null, 'coupon' => $coupon, 'state' => $state];
    }

    public static function open(string $token): ?array
    {
        return Rls::bypass(function () use ($token) {
            $found = self::read($token);

            if (!$found) {
                return null;
            }

            ['row' => $row, 'plan' => $plan, 'coupon' => $coupon, 'state' => $state] = $found;

            if ($state === 'valid' && !$row->seen_at && DB::table('web_lead_proposals')->where('id', $row->id)->whereNull('seen_at')->update(['seen_at' => now()->toIso8601String()])) {
                WebLeads::event($row->lead_id, 'proposal', null, null, 'Abrió la propuesta.', null, ['proposal_id' => $row->id]);
            }

            $valid = $state === 'valid';

            return [
                'state'           => $state,
                'plan_id'         => $plan?->id,
                'plan_name'       => $plan?->name,
                'cycle'           => $row->cycle,
                'price'           => $valid ? number_format(Subscriptions::price($plan, $row->cycle), 2, '.', '') : null,
                'amount'          => $valid ? (string) $row->amount : null,
                'currency_symbol' => Currency::present($row->currency)['symbol'],
                'coupon_text'     => $valid && $coupon ? PlanCoupons::text($coupon) : null,
                'expires_at'      => LeadCrm::iso($row->expires_at),
            ];
        });
    }

    public static function forSignup(?string $token, string $planId): ?array
    {
        if (!$token) {
            return null;
        }

        return Rls::bypass(function () use ($token, $planId) {
            $found = self::read($token, true);

            if (!$found) {
                return null;
            }

            return [
                'id'      => $found['row']->id,
                'lead_id' => $found['row']->lead_id,
                'honored' => $found['state'] === 'valid' && $found['row']->plan_id === $planId,
                'cycle'   => $found['row']->cycle,
                'coupon'  => $found['coupon']->code ?? null,
            ];
        });
    }

    public static function used(array $proposal): void
    {
        Rls::bypass(function () use ($proposal) {
            DB::table('web_lead_proposals')->where('id', $proposal['id'])->update(['used_at' => now()->toIso8601String()]);
            WebLeads::event($proposal['lead_id'], 'proposal', null, null, 'Creó su cuenta con la propuesta.', null, ['proposal_id' => $proposal['id']]);
        });
    }
}
