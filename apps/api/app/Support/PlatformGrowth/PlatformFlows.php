<?php

namespace App\Support\PlatformGrowth;

use App\Support\Flows\FlowSteps;
use App\Support\LeadCrm;
use App\Support\LeadTasks;
use App\Support\Notifier;
use App\Support\PlatformInbox\Consents;
use App\Support\PlatformInbox\Settings;
use App\Support\PlatformWhatsApp;
use App\Support\Rls;
use App\Support\Subscriptions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PlatformFlows
{
    public const BATCH = 200;

    public const MAX_ATTEMPTS = 5;

    public const WEEK = 7;

    public const REASONS = [
        'paid'            => 'Ya pagó',
        'came_back'       => 'Volvió a entrar',
        'created_service' => 'Ya creó un servicio',
        'replied'         => 'Respondió',
        'topped_up'       => 'Ya recargó',
        'card_added'      => 'Ya puso su tarjeta en Meta',
        'answered'        => 'Ya le respondieron',
        'demo_changed'    => 'Se cambió o se quitó la demostración',
        'cancelled'       => 'Canceló o se cerró la ficha',
        'condition'       => 'No cumplía la condición',
        'no_permission'   => 'No aceptó promociones',
        'no_address'      => 'No tiene correo ni celular que sirva',
        'rule_off'        => 'Se apagó la automatización',
        'late'            => 'Ya había pasado la hora',
        'gone'            => 'Ya no existe',
        'error'           => 'No se pudo completar',
    ];

    private const NOTICES = ['subscription.ending' => 'trial_ending', 'subscription.overdue' => 'payment_failed', 'wallet.low' => 'low_wallet', 'wallet.empty' => 'low_wallet'];

    public static function runDue(): array
    {
        $done = ['entered' => 0, 'steps' => 0];

        if (!Settings::sending()) {
            return $done;
        }

        foreach (DB::table('platform_automations')->where('is_active', true)->whereNotNull('enabled_at')->orderBy('created_at')->get() as $rule) {
            try {
                foreach (Triggers::facts($rule) as $fact) {
                    $done['entered'] += self::enter($rule, $fact) ? 1 : 0;
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $done['steps'] = self::advanceDue();

        return $done;
    }

    public static function enter(object $rule, object $fact): bool
    {
        return DB::table('platform_automation_runs')->insertOrIgnore([
            'id' => (string) Str::orderedUuid(), 'automation_id' => $rule->id, 'subject_type' => $fact->type, 'subject_id' => $fact->id, 'event_key' => mb_substr($fact->key, 0, 120),
            'context' => json_encode(['at' => $fact->at, 'version' => (int) $rule->version]), 'steps' => $rule->steps, 'status' => 'waiting',
            'next_at' => now()->toIso8601String(), 'entered_at' => now()->toIso8601String(),
        ]) > 0;
    }

    private static function advanceDue(): int
    {
        $count = 0;
        $seen = [];

        do {
            $ids = DB::table('platform_automation_runs')->where('status', 'waiting')->where('next_at', '<=', now()->toIso8601String())->whereNotIn('id', $seen)->orderBy('next_at')->orderBy('id')->limit(self::BATCH)->pluck('id')->all();

            foreach ($ids as $id) {
                $seen[] = $id;

                try {
                    for ($i = 0; $i <= FlowSteps::MAX * 2 && self::advance($id); $i++) {
                        $count++;
                    }
                } catch (\Throwable $e) {
                    report($e);
                    self::retry($id);
                }
            }
        } while (count($ids) === self::BATCH && count($seen) < self::BATCH * 10);

        return $count;
    }

    private static function retry(string $id): void
    {
        $attempts = (int) DB::table('platform_automation_runs')->where('id', $id)->value('attempts') + 1;
        DB::table('platform_automation_runs')->where('id', $id)->where('status', 'waiting')->update(['attempts' => $attempts, 'next_at' => now()->addMinutes(5)]
            + ($attempts >= self::MAX_ATTEMPTS ? ['status' => 'failed', 'stop_reason' => 'error', 'finished_at' => now()] : []));
    }

    private static function advance(string $id): bool
    {
        return DB::transaction(function () use ($id) {
            $run = DB::selectOne("SELECT * FROM platform_automation_runs WHERE id = ? AND status = 'waiting' AND next_at <= ? FOR UPDATE SKIP LOCKED", [$id, now()->toIso8601String()]);

            if (!$run) {
                return false;
            }

            $rule = DB::table('platform_automations')->where('id', $run->automation_id)->first();

            if (!$rule || !$rule->is_active) {
                return self::finish($run, 'stopped', 'rule_off');
            }

            $step = (json_decode($run->steps, true) ?: [])[(int) $run->step] ?? null;

            if (!$step) {
                return self::finish($run, 'done');
            }

            $person = Audience::subject($run->subject_type, $run->subject_id);

            if (!$person) {
                return self::finish($run, 'stopped', 'gone');
            }

            if ($why = self::ended($run, $rule, $person)) {
                return self::finish($run, 'stopped', $why);
            }

            return match ($step['type']) {
                'wait'    => self::wait($run, $step, $person),
                'send'    => self::send($rule, $run, $step, $person),
                'stop_if' => self::happened($run, $step['what'], $person) ? self::finish($run, 'stopped', $step['what']) : self::move($run),
                'only_if' => self::meets($step, $person) ? self::move($run) : self::finish($run, 'stopped', 'condition'),
                'task'    => self::task($run, $step, $person),
                default   => self::move($run),
            };
        });
    }

    private static function save(object $run, array $values): bool
    {
        DB::table('platform_automation_runs')->where('id', $run->id)->update($values);

        return true;
    }

    private static function move(object $run, bool $now = false): bool
    {
        return self::save($run, ['step' => (int) $run->step + 1, 'waited' => false, 'attempts' => 0] + ($now ? ['next_at' => now()] : []));
    }

    private static function finish(object $run, string $status, ?string $reason = null): bool
    {
        self::save($run, ['status' => $status, 'stop_reason' => $reason, 'finished_at' => now(), 'next_at' => null]);

        return false;
    }

    private static function wait(object $run, array $step, object $person): bool
    {
        if ($step['mode'] === 'for') {
            if ($run->waited) {
                return self::move($run);
            }

            self::save($run, ['waited' => true, 'next_at' => now()->addMinutes((int) $step['minutes'])]);

            return false;
        }

        if (!$person->demo_at) {
            return self::finish($run, 'stopped', 'demo_changed');
        }

        $minutes = (int) $step['minutes'];
        $target = Carbon::parse($person->demo_at)->addMinutes(($step['direction'] ?? 'before') === 'after' ? $minutes : -$minutes);

        if ($target->isFuture()) {
            self::save($run, ['waited' => true, 'next_at' => $target->toIso8601String()]);

            return false;
        }

        if ($run->waited) {
            return self::move($run);
        }

        $steps = json_decode($run->steps, true) ?: [];

        for ($i = (int) $run->step + 1; $i < count($steps); $i++) {
            if ($steps[$i]['type'] === 'wait') {
                return self::save($run, ['step' => $i, 'waited' => false, 'next_at' => now()]);
            }
        }

        return self::finish($run, 'done', 'late');
    }

    private static function send(object $rule, object $run, array $step, object $person): bool
    {
        $index = (int) $run->step;
        $promo = $step['purpose'] === 'promo';
        $log = ['automation_id' => $rule->id, 'run_id' => $run->id, 'step' => $index, 'category' => $promo ? 'marketing' : 'utility'];
        $channels = $step['channel'] === 'both' ? (PlatformWhatsApp::enabled() ? ['whatsapp', 'email'] : ['email']) : [$step['channel']];

        if (!$promo && Carbon::parse($run->next_at)->lt(now()->subHours(Sender::LATE_HOURS))) {
            Sender::skip($channels[0], $channels[0] === 'email' ? $person->email : $person->phone, 'Se pasó la hora de este aviso.', $person, $log);

            return self::move($run, true);
        }

        if ($promo) {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 13))', ['platform-promos']);
            $next = Sender::opening() ?? Sender::lastPromo($person, self::WEEK)?->addDays(self::WEEK);

            if ($next?->isFuture()) {
                self::save($run, ['next_at' => $next->toIso8601String()]);

                return false;
            }
        }

        $reachable = array_filter($channels, fn ($channel) => ($channel === 'email' ? $person->email : $person->phone) !== '');

        if (!$reachable) {
            Sender::skip($channels[0], null, 'No tiene correo ni celular que sirva.', $person, $log);

            return $promo ? self::finish($run, 'stopped', 'no_address') : self::move($run, true);
        }

        $allowed = $promo ? array_filter($reachable, fn ($channel) => Consents::granted($channel, $channel === 'email' ? $person->email : $person->phone)) : $reachable;

        if (!$allowed) {
            $first = reset($reachable);
            Sender::skip($first, $first === 'email' ? $person->email : $person->phone, Consents::NO_PERMISSION[$first], $person, $log);

            return self::finish($run, 'stopped', 'no_permission');
        }

        $channel = reset($allowed);
        $id = (string) Str::orderedUuid();
        Sender::queue($id, $channel, $channel === 'email' ? $person->email : $person->phone, Texts::compose($id, $channel, $step, $person, $promo), $person, $log);

        return self::move($run, true);
    }

    private static function ended(object $run, object $rule, object $person): ?string
    {
        if ($rule->trigger_event === 'demo_scheduled' && $run->event_key !== 'demo:' . ($person->demo_at ? Carbon::parse($person->demo_at)->getTimestamp() : '-')) {
            return 'demo_changed';
        }

        if ($run->subject_type === 'lead') {
            return in_array($person->facts['stage'], ['lost', 'paid'], true) ? 'cancelled' : null;
        }

        return match (true) {
            $person->facts['state'] === 'locked' && Subscriptions::latest($person->id)?->canceled_at !== null => 'cancelled',
            (Triggers::ALL[$rule->trigger_event]['ends_on'] ?? null) === 'paid' && self::happened($run, 'paid', $person) => 'paid',
            default => null,
        };
    }

    public static function happened(object $run, string $what, object $person): bool
    {
        $since = $run->entered_at;
        $tenant = $person->tenant_ref;

        return match ($what) {
            'paid'            => $tenant && DB::table('plan_payments')->where('tenant_id', $tenant)->where('status', 'paid')->whereRaw("coalesce(intent, '') <> 'topup'")->whereRaw('coalesce(paid_at, created_at) >= ?', [Carbon::parse($since)->startOfSecond()->toIso8601String()])->exists(),
            'came_back'       => $tenant && DB::table('users')->where('tenant_id', $tenant)->where('last_login_at', '>=', $since)->exists(),
            'created_service' => $tenant && DB::table('services')->where('tenant_id', $tenant)->exists(),
            'topped_up'       => $tenant && DB::table('message_wallet_moves')->where('tenant_id', $tenant)->where('kind', 'topup')->where('created_at', '>=', $since)->exists(),
            'card_added'      => $tenant && !DB::table('tenant_integrations')->where('tenant_id', $tenant)->where('kind', 'whatsapp')->where('settings->payment_state', 'missing')->exists(),
            'answered'        => $person->lead_id && !Triggers::unansweredLead($person->lead_id),
            'replied'         => DB::table('platform_messages as m')->join('platform_conversations as c', 'c.id', '=', 'm.conversation_id')->where('m.direction', 'in')->where('m.created_at', '>=', $since)
                ->where(fn ($q) => $q->where('c.external_id', $person->phone ?: '-')->when($person->lead_id, fn ($w, $id) => $w->orWhere('c.lead_id', $id))->when($tenant, fn ($w, $id) => $w->orWhere('c.tenant_ref', $id)))->exists(),
            default           => false,
        };
    }

    private static function meets(array $step, object $person): bool
    {
        return $step['what'] === 'accepts_promos'
            ? Consents::granted('email', $person->email) || Consents::granted('whatsapp', $person->phone)
            : Audience::meets($person, $step['condition']);
    }

    private static function task(object $run, array $step, object $person): bool
    {
        $title = strtr($step['title'], collect(Texts::values($person))->mapWithKeys(fn ($value, $key) => ["[{$key}]" => $value])->all());

        if ($person->lead_id) {
            $owner = $step['assigned_to'] ?? DB::table('web_leads')->where('id', $person->lead_id)->value('owner_id');
            $task = LeadTasks::create($person->lead_id, $title, now()->addHours((int) $step['due_hours']), $owner);

            foreach ($owner ? [$owner] : LeadCrm::admins()->pluck('id')->all() as $userId) {
                Notifier::platform($userId, 'lead.task', $title, trim($person->name . ($person->business ? " · {$person->business}" : '')), "/admin/funnel/{$person->lead_id}", 'web_lead', $person->lead_id, "lead-task:{$task}:{$userId}");
            }
        } else {
            Sender::skip('email', null, 'La tarea «' . $title . '» no se creó: el negocio no tiene ficha en el CRM.', $person, ['automation_id' => $run->automation_id, 'run_id' => $run->id, 'step' => (int) $run->step]);
        }

        return self::move($run, true);
    }

    public static function stopAll(string $automationId, string $reason = 'rule_off'): int
    {
        return DB::transaction(function () use ($automationId, $reason) {
            DB::table('platform_messages')->where('automation_id', $automationId)->where('status', 'queued')->where('attempts', 0)->update(['status' => 'not_sent', 'error' => 'Se apagó la automatización.', 'scheduled_at' => null]);

            return DB::table('platform_automation_runs')->where('automation_id', $automationId)->where('status', 'waiting')->update(['status' => 'stopped', 'stop_reason' => $reason, 'finished_at' => now(), 'next_at' => null]);
        });
    }

    public static function coversNotice(string $type, string $tenantId): bool
    {
        try {
            return isset(self::NOTICES[$type]) && Rls::bypass(fn () => self::covers(self::NOTICES[$type], $tenantId));
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    public static function covers(string $trigger, string $tenantId): bool
    {
        if (!Settings::sending()) {
            return false;
        }

        $rule = DB::table('platform_automations')->where('trigger_event', $trigger)->where('is_active', true)->whereNotNull('enabled_at')->first();

        if (!$rule || !array_filter(json_decode($rule->steps, true) ?: [], fn ($step) => $step['type'] === 'send')) {
            return false;
        }

        $facts = Triggers::facts($rule, $tenantId, true);

        if (!$facts) {
            return false;
        }

        $run = DB::table('platform_automation_runs')->where('automation_id', $rule->id)->where('subject_id', $tenantId)->where('event_key', $facts[0]->key)->first();

        return !$run || $run->status === 'waiting' || DB::table('platform_messages')->where('run_id', $run->id)->whereIn('status', ['queued', ...Sender::REACHED])->exists();
    }
}
