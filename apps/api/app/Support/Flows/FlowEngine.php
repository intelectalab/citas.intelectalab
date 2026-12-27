<?php

namespace App\Support\Flows;

use App\Models\Appointment;
use App\Models\Customer;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Support\AppointmentFlow;
use App\Support\Backups\Restorer;
use App\Support\CustomerConditions;
use App\Support\Promotions;
use App\Support\Rls;
use App\Support\Waitlist;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FlowEngine
{
    public const SWITCH = 'growth.flows';

    public const BATCH = 200;

    public const LATE_HOURS = 24;

    public const MAX_ATTEMPTS = 5;

    public const REASONS = [
        'booked'                => 'Ya reservó',
        'confirmed'             => 'Ya confirmó',
        'paid'                  => 'Ya pagó',
        'renewed'               => 'Ya renovó',
        'replied'               => 'Respondió',
        'slot_taken'            => 'El turno se ocupó',
        'condition'             => 'No cumplía la condición',
        'unsubscribed'          => 'Pidió no recibir promociones',
        'no_permission'         => 'No aceptó promociones',
        'appointment_cancelled' => 'Se canceló la cita',
        'rule_off'              => 'Se apagó la automatización',
        'late'                  => 'Ya había pasado la hora',
        'next_person'           => 'Pasó a la siguiente persona',
        'error'                 => 'No se pudo completar',
    ];

    public static function enabled(): bool
    {
        return (bool) PlatformSetting::value(self::SWITCH);
    }

    public static function handles(object $rule): bool
    {
        return self::enabled() && FlowSteps::of($rule) !== null;
    }

    public static function runDue(): array
    {
        $done = ['entered' => 0, 'steps' => 0];

        if (!self::enabled()) {
            return $done;
        }

        $ids = DB::table('automation_rules')->where('is_active', true)->whereNotNull('steps')->distinct()->pluck('tenant_id')
            ->merge(DB::table('automation_runs')->where('status', 'waiting')->distinct()->pluck('tenant_id'))->unique()->values();

        foreach (Tenant::whereIn('id', $ids)->whereNotIn('id', Restorer::pausedTenants())->where('status', 'active')->with('settings')->get() as $tenant) {
            try {
                foreach (Rls::asTenant($tenant->id, fn () => self::run($tenant)) as $key => $count) {
                    $done[$key] += $count;
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $done;
    }

    public static function run(Tenant $tenant): array
    {
        if (!self::enabled() || !$tenant->hasModule('automations')) {
            return ['entered' => 0, 'steps' => 0];
        }

        self::sync($tenant);

        $entered = 0;

        foreach (DB::table('automation_rules')->where('tenant_id', $tenant->id)->where('is_active', true)->whereNotNull('enabled_at')->whereNull('deleted_at')->whereNotNull('steps')->get() as $rule) {
            try {
                $entered += self::admit($tenant, $rule);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return ['entered' => $entered, 'steps' => self::advanceDue($tenant)];
    }

    private static function admit(Tenant $tenant, object $rule): int
    {
        $steps = FlowSteps::of($rule);

        if (!$steps) {
            return 0;
        }

        $promoOnly = FlowSteps::onlyPromo($steps);
        $entered = 0;

        foreach (FlowTriggers::facts($tenant, $rule) as $fact) {
            if ($promoOnly && !Promotions::allowed($fact->customer_id, 'email') && !Promotions::allowed($fact->customer_id, 'whatsapp')) {
                continue;
            }

            $entered += self::enter($tenant, $rule, $steps, $fact) ? 1 : 0;
        }

        return $entered;
    }

    public static function enter(Tenant $tenant, object $rule, array $steps, object $fact): bool
    {
        return DB::table('automation_runs')->insertOrIgnore([
            'id'                 => (string) Str::uuid(),
            'tenant_id'          => $tenant->id,
            'automation_rule_id' => $rule->id,
            'customer_id'        => $fact->customer_id,
            'appointment_id'     => $fact->appointment_id,
            'event_key'          => mb_substr($fact->event_key, 0, 120),
            'context'            => json_encode((object) ($fact->context + ['promo' => FlowSteps::isPromo($steps), 'version' => (int) $rule->version])),
            'steps'              => json_encode($steps),
            'status'             => 'waiting',
            'next_at'            => now(),
            'entered_at'         => now(),
        ]) > 0;
    }

    public static function advanceDue(Tenant $tenant): int
    {
        $count = 0;
        $seen = [];

        do {
            $ids = DB::table('automation_runs')->where('tenant_id', $tenant->id)->where('status', 'waiting')->where('next_at', '<=', now()->toIso8601String())
                ->whereNotIn('id', $seen)->orderBy('next_at')->limit(self::BATCH)->pluck('id')->all();

            foreach ($ids as $id) {
                $seen[] = $id;

                try {
                    for ($i = 0; $i <= FlowSteps::MAX * 2 && self::advance($tenant, $id); $i++) {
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

    private static function retry(string $runId): void
    {
        DB::update("UPDATE automation_runs SET attempts = attempts + 1,
            status = CASE WHEN attempts + 1 >= ? THEN 'failed' ELSE status END,
            stop_reason = CASE WHEN attempts + 1 >= ? THEN 'error' ELSE stop_reason END,
            finished_at = CASE WHEN attempts + 1 >= ? THEN now() ELSE finished_at END,
            next_at = ? WHERE id = ? AND status = 'waiting'", [self::MAX_ATTEMPTS, self::MAX_ATTEMPTS, self::MAX_ATTEMPTS, now()->addMinutes(5)->toIso8601String(), $runId]);
    }

    public static function advance(Tenant $tenant, string $runId): bool
    {
        return DB::transaction(function () use ($tenant, $runId) {
            $run = DB::selectOne("SELECT * FROM automation_runs WHERE id = ? AND status = 'waiting' AND next_at <= ? FOR UPDATE SKIP LOCKED", [$runId, now()->toIso8601String()]);

            if (!$run) {
                return false;
            }

            $rule = DB::table('automation_rules')->where('id', $run->automation_rule_id)->first();

            if (!$rule || !$rule->is_active || $rule->deleted_at) {
                return self::finish($run, 'stopped', 'rule_off');
            }

            $steps = json_decode($run->steps, true) ?: [];
            $run->context = json_decode($run->context, true) ?: [];
            $step = $steps[(int) $run->step] ?? null;

            if (!$step) {
                return self::finish($run, 'done');
            }

            return match ($step['type']) {
                'wait'    => self::wait($tenant, $run, $step, $steps),
                'send'    => self::send($tenant, $rule, $run, $step, $steps),
                'stop_if' => self::happened($run, $rule, $step['what']) ? self::finish($run, 'stopped', $step['what']) : self::move($run),
                'only_if' => self::meets($tenant, $run, $step) ? self::move($run) : self::finish($run, 'stopped', 'condition'),
                'task'    => self::task($tenant, $rule, $run, $step),
                'tag'     => self::tag($tenant, $run, $step),
                'next'    => self::next($tenant, $rule, $run),
                default   => self::move($run),
            };
        });
    }

    private static function save(object $run, array $values): bool
    {
        DB::table('automation_runs')->where('id', $run->id)->update($values);

        return true;
    }

    private static function move(object $run, ?int $to = null, bool $now = false): bool
    {
        return self::save($run, ['step' => $to ?? (int) $run->step + 1, 'waited' => false, 'attempts' => 0] + ($now ? ['next_at' => now()] : []));
    }

    private static function finish(object $run, string $status, ?string $reason = null): bool
    {
        self::save($run, ['status' => $status, 'stop_reason' => $reason, 'finished_at' => now(), 'next_at' => null]);

        return false;
    }

    private static function wait(Tenant $tenant, object $run, array $step, array $steps): bool
    {
        if ($run->waited) {
            return self::move($run);
        }

        if ($step['mode'] === 'for') {
            self::save($run, ['waited' => true, 'next_at' => now()->addMinutes((int) $step['minutes'])]);

            return false;
        }

        $appointment = $run->appointment_id ? DB::table('appointments')->where('id', $run->appointment_id)->first(['starts_at']) : null;

        if (!$appointment) {
            return self::finish($run, 'stopped', 'appointment_cancelled');
        }

        $target = self::target($step, $appointment->starts_at);

        if ($target->isFuture()) {
            self::save($run, ['waited' => true, 'next_at' => $target, 'anchor_at' => $appointment->starts_at]);

            return false;
        }

        self::save($run, ['anchor_at' => $appointment->starts_at]);

        for ($i = (int) $run->step + 1; $i < count($steps); $i++) {
            if ($steps[$i]['type'] === 'wait') {
                return self::move($run, $i, true);
            }
        }

        return self::finish($run, 'done', 'late');
    }

    private static function target(array $step, string $startsAt): Carbon
    {
        $minutes = (int) $step['minutes'];

        return ($step['direction'] ?? 'before') === 'after' ? Carbon::parse($startsAt)->addMinutes($minutes) : Carbon::parse($startsAt)->subMinutes($minutes);
    }

    private static function beforeAppointment(array $steps, int $index): bool
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            if ($steps[$i]['type'] === 'wait' && $steps[$i]['mode'] === 'appointment') {
                return ($steps[$i]['direction'] ?? 'before') === 'before';
            }
        }

        return false;
    }

    private static function send(Tenant $tenant, object $rule, object $run, array $step, array $steps): bool
    {
        $index = (int) $run->step;

        if ($step['purpose'] === 'notice') {
            $late = Carbon::parse($run->next_at)->lt(now()->subHours(self::LATE_HOURS));
            $gone = self::beforeAppointment($steps, $index) && DB::table('appointments')->where('id', $run->appointment_id)->where('starts_at', '<=', now()->toIso8601String())->exists();

            if ($late || $gone) {
                FlowSender::skip($tenant, $rule, $run, $index, $gone ? 'La cita ya había empezado.' : 'Se pasó la hora de este aviso.', true);

                return self::move($run, null, true);
            }
        } else {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 7))', [$run->customer_id]);

            if (($opening = Promotions::nextOpening($tenant)) || ($opening = self::nextDayIfReached($tenant, $run->customer_id))) {
                self::save($run, ['next_at' => $opening]);

                return false;
            }

            if (!FlowSender::permitted($run->customer_id, $step['channel'])) {
                FlowSender::skip($tenant, $rule, $run, $index, 'La persona no aceptó recibir promociones por este canal.', false);

                return self::finish($run, 'stopped', 'no_permission');
            }
        }

        FlowSender::deliver($tenant, $rule, $run, $step, $index);

        return self::move($run, null, true);
    }

    private static function nextDayIfReached(Tenant $tenant, string $customerId): ?Carbon
    {
        $start = now($tenant->zone())->startOfDay();
        $reached = DB::table('messages')->where('tenant_id', $tenant->id)->where('customer_id', $customerId)
            ->where(fn ($q) => $q->whereIn('kind', Promotions::KINDS)->orWhereIn('entity_type', Promotions::ENTITIES))
            ->whereNotIn('status', ['cancelled', 'not_sent', 'failed'])
            ->whereRaw('coalesce(sent_at, scheduled_at, created_at) >= ?', [$start->toIso8601String()])->exists();

        return $reached ? $start->addDay()->setTime(Promotions::hours()['from'], 0)->utc() : null;
    }

    private static function happened(object $run, object $rule, string $what): bool
    {
        $since = Carbon::parse($run->entered_at)->toIso8601String();
        $link = $run->context['payment_link_id'] ?? null;

        return match ($what) {
            'booked' => DB::table('appointments')->where('customer_id', $run->customer_id)->where('created_at', '>=', $since)
                ->whereNotIn('status', AppointmentFlow::RELEASED)
                ->when($run->appointment_id && !str_starts_with($run->event_key, 'slot:'), fn ($q) => $q->where('id', '!=', $run->appointment_id))->exists(),
            'confirmed' => $run->appointment_id && DB::table('appointments')->where('id', $run->appointment_id)
                ->where(fn ($q) => $q->whereNotIn('status', [AppointmentFlow::PENDING])->orWhereNotNull('confirmed_at'))->exists(),
            'paid' => $link
                ? DB::table('payment_links')->where('id', $link)->whereIn('status', ['paid', 'confirming', 'review'])->exists()
                : DB::table('sales')->where('customer_id', $run->customer_id)->whereIn('status', ['paid', 'partial'])->where('paid', '>', 0)
                    ->where(fn ($q) => $q->where('paid_at', '>=', $since)->orWhere('created_at', '>=', $since)
                        ->when($run->appointment_id, fn ($q, $id) => $q->orWhere('appointment_id', $id)))->exists(),
            'renewed' => DB::table('customer_packages')->where('customer_id', $run->customer_id)->where('created_at', '>=', $since)->where('status', '!=', 'cancelled')->exists()
                || DB::table('memberships')->where('customer_id', $run->customer_id)->where('created_at', '>=', $since)->where('status', '!=', 'cancelled')->exists(),
            'replied' => DB::table('whatsapp_conversations')->where('customer_id', $run->customer_id)->where('last_inbound_at', '>=', $since)->exists(),
            'slot_taken' => !($appointment = self::appointment($run)) || !Waitlist::stillFree($appointment),
            default => false,
        };
    }

    private static function meets(Tenant $tenant, object $run, array $step): bool
    {
        return match ($step['what']) {
            'accepts_promos' => FlowSender::permitted($run->customer_id, 'both'),
            'rating_lte'     => $run->appointment_id && DB::table('surveys')->where('appointment_id', $run->appointment_id)->whereNotNull('score')->where('score', '<=', (int) $step['value'] * 2)->exists(),
            default          => CustomerConditions::meets($tenant, $run->customer_id, $step['condition']),
        };
    }

    private static function task(Tenant $tenant, object $rule, object $run, array $step): bool
    {
        TeamTasks::create($tenant, [
            'customer_id'        => $run->customer_id,
            'run_id'             => $run->id,
            'automation_rule_id' => $rule->id,
            'title'              => $step['title'],
            'assigned_to'        => $step['assigned_to'],
            'due_at'             => now()->addHours((int) $step['due_hours']),
        ]);

        return self::move($run, null, true);
    }

    private static function tag(Tenant $tenant, object $run, array $step): bool
    {
        if (DB::table('customer_tags')->where('tenant_id', $tenant->id)->where('id', $step['tag_id'])->exists()) {
            $step['action'] === 'remove'
                ? DB::table('customer_tag_assignments')->where('customer_id', $run->customer_id)->where('customer_tag_id', $step['tag_id'])->delete()
                : DB::table('customer_tag_assignments')->insertOrIgnore(['tenant_id' => $tenant->id, 'customer_id' => $run->customer_id, 'customer_tag_id' => $step['tag_id'], 'created_at' => now()]);
        }

        return self::move($run, null, true);
    }

    private static function next(Tenant $tenant, object $rule, object $run): bool
    {
        $appointment = self::appointment($run);
        $fact = $appointment ? FlowTriggers::nextInLine($tenant, $rule->id, $appointment) : null;

        if ($fact) {
            self::enter($tenant, $rule, json_decode($run->steps, true), $fact);
        }

        return self::finish($run, 'done', 'next_person');
    }

    private static function appointment(object $run): ?Appointment
    {
        return $run->appointment_id ? Appointment::with(['branch', 'service', 'professional'])->find($run->appointment_id) : null;
    }

    public static function sync(Tenant $tenant): void
    {
        DB::update("UPDATE automation_runs r SET status = 'stopped', stop_reason = 'rule_off', finished_at = now(), next_at = NULL
            FROM automation_rules ru WHERE ru.id = r.automation_rule_id AND r.tenant_id = ? AND r.status = 'waiting' AND (NOT ru.is_active OR ru.deleted_at IS NOT NULL)", [$tenant->id]);

        DB::update("UPDATE automation_runs r SET status = 'stopped', stop_reason = 'appointment_cancelled', finished_at = now(), next_at = NULL
            FROM appointments a WHERE a.id = r.appointment_id AND r.tenant_id = ? AND r.status = 'waiting' AND r.event_key LIKE 'booked:%' AND a.status IN (?, ?)", [$tenant->id, ...AppointmentFlow::RELEASED]);

        DB::update("UPDATE automation_runs r SET status = 'stopped', stop_reason = 'replied', finished_at = now(), next_at = NULL
            WHERE r.tenant_id = ? AND r.status = 'waiting' AND r.context->>'promo' = 'true' AND EXISTS (
                SELECT 1 FROM automation_logs l JOIN whatsapp_conversations w ON w.customer_id = l.customer_id
                WHERE l.run_id = r.id AND l.result = 'sent' AND w.last_inbound_at > l.created_at)", [$tenant->id]);

        $marks = implode(', ', array_fill(0, count(Promotions::WITHDRAWN), '?'));
        DB::update("UPDATE automation_runs r SET status = 'stopped', stop_reason = 'unsubscribed', finished_at = now(), next_at = NULL
            WHERE r.tenant_id = ? AND r.status = 'waiting' AND r.context->>'promo' = 'true'
              AND EXISTS (SELECT 1 FROM customer_consents c WHERE c.customer_id = r.customer_id AND c.channel IN ('email', 'marketing') AND NOT c.granted AND c.source IN ({$marks}) AND c.revoked_at >= r.entered_at)
              AND NOT EXISTS (SELECT 1 FROM customer_consents c WHERE c.customer_id = r.customer_id AND c.channel IN ('email', 'marketing') AND c.granted)", [$tenant->id, ...Promotions::WITHDRAWN]);

        self::follow($tenant);
    }

    private static function follow(Tenant $tenant): void
    {
        $moved = DB::table('automation_runs as r')->join('appointments as a', 'a.id', '=', 'r.appointment_id')
            ->where('r.tenant_id', $tenant->id)->whereNotNull('r.anchor_at')->whereColumn('r.anchor_at', '!=', 'a.starts_at')
            ->where(fn ($q) => $q->where('r.status', 'waiting')->orWhere(fn ($q) => $q->where('r.status', 'done')->where('r.event_key', 'like', 'booked:%')))
            ->whereIn('a.status', [AppointmentFlow::PENDING, AppointmentFlow::CONFIRMED])->where('a.starts_at', '>', now()->toIso8601String())
            ->limit(1000)->get(['r.id', 'r.step', 'r.waited', 'r.steps', 'a.starts_at']);

        foreach ($moved as $row) {
            DB::transaction(function () use ($row) {
                $run = DB::selectOne("SELECT id, step, waited, status FROM automation_runs WHERE id = ? AND status IN ('waiting', 'done') FOR UPDATE SKIP LOCKED", [$row->id]);

                if (!$run || (int) $run->step !== (int) $row->step) {
                    return;
                }

                $steps = json_decode($row->steps, true) ?: [];
                $current = $steps[(int) $run->step] ?? null;

                if ($run->status === 'waiting' && $run->waited && $current && $current['type'] === 'wait' && $current['mode'] === 'appointment') {
                    $target = self::target($current, $row->starts_at);

                    if ($target->isFuture()) {
                        self::save($run, ['next_at' => $target, 'anchor_at' => $row->starts_at]);

                        return;
                    }
                }

                foreach ($steps as $i => $step) {
                    if ($step['type'] === 'wait' && $step['mode'] === 'appointment') {
                        $shift = (intdiv((int) DB::table('automation_logs')->where('run_id', $run->id)->max('step'), 100) + 1) * 100;
                        DB::table('automation_logs')->where('run_id', $run->id)->where('step', '>=', $i)->where('step', '<', 100)->update(['step' => DB::raw("step + {$shift}")]);
                        self::save($run, ['step' => $i, 'waited' => false, 'status' => 'waiting', 'stop_reason' => null, 'finished_at' => null, 'next_at' => now(), 'anchor_at' => $row->starts_at]);

                        return;
                    }
                }
            });
        }
    }

    public static function inside(string $ruleId): int
    {
        return DB::table('automation_runs')->where('automation_rule_id', $ruleId)->where('status', 'waiting')->count();
    }

    public static function stopTenant(string $tenantId): int
    {
        return Rls::bypass(fn () => DB::table('automation_runs')->where('tenant_id', $tenantId)->where('status', 'waiting')
            ->update(['status' => 'stopped', 'stop_reason' => 'rule_off', 'finished_at' => now(), 'next_at' => null]));
    }

    public static function stopRule(string $ruleId, string $reason = 'rule_off'): int
    {
        return DB::table('automation_runs')->where('automation_rule_id', $ruleId)->where('status', 'waiting')
            ->update(['status' => 'stopped', 'stop_reason' => $reason, 'finished_at' => now(), 'next_at' => null]);
    }
}
