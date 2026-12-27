<?php

namespace App\Support;

use App\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class DemoRequests
{
    public const SLOTS = ['morning' => 'en la mañana', 'noon' => 'al mediodía', 'afternoon' => 'en la tarde'];

    public const DAYS = 4;

    public const LOOK_AHEAD = 30;

    public static function openings(): array
    {
        $settings = LeadCrm::settings();
        $page = DemoPage::values();
        $day = Carbon::now(LeadCrm::ZONE)->startOfDay();
        $days = [];

        for ($step = 0; $step < self::LOOK_AHEAD && count($days) < self::DAYS; $step++) {
            $hours = LeadCrm::hoursOn($day->addDay(), $settings);
            $slots = [];

            foreach ($hours ? array_keys(self::SLOTS) : [] as $slot) {
                $from = $hours[0]->max($day->copy()->setTimeFromTimeString($page['slots'][$slot]['from']));
                $to = $hours[1]->min($day->copy()->setTimeFromTimeString($page['slots'][$slot]['to']));

                if ($from->copy()->addMinutes((int) $page['minutes'])->lte($to)) {
                    $slots[$slot] = [$from->format('H:i'), $to->format('H:i')];
                }
            }

            if ($slots) {
                $days[$day->toDateString()] = $slots;
            }
        }

        return $days;
    }

    public static function days(): array
    {
        return array_keys(self::openings());
    }

    public static function hourLabel(array $range): string
    {
        $hour = fn (string $time) => Carbon::parse($time)->format(str_ends_with($time, ':00') ? 'g' : 'g:i');

        return $hour($range[0]) . ' a ' . $hour($range[1]);
    }

    public static function describe(?string $day, ?string $slot): string
    {
        $text = $day ? Carbon::parse($day)->locale('es')->isoFormat('dddd D') : 'sin día elegido';

        return $slot ? "{$text}, " . self::SLOTS[$slot] : $text;
    }

    public static function recipients(): ?array
    {
        $stored = PlatformSetting::value('crm.demo_recipients');

        return is_array($stored) && isset($stored['mode']) ? $stored + ['user_id' => null, 'whatsapp' => false, 'email' => true] : null;
    }

    private static function nextInTurn(): ?User
    {
        $team = LeadCrm::admins();
        $last = DB::table('web_lead_tasks')->where('title', 'like', LeadTasks::CONFIRM_DEMO . '%')->whereNull('created_by')->whereIn('owner_id', $team->pluck('id'))
            ->selectRaw('owner_id, max(created_at) as at')->groupBy('owner_id')->pluck('at', 'owner_id');

        return $team->sortBy(fn (User $user) => $last[$user->id] ?? '')->first();
    }

    private static function assignee(?array $config): ?User
    {
        if (!$config) {
            return null;
        }

        $person = $config['mode'] === 'person' ? LeadCrm::team()->firstWhere('id', $config['user_id']) : null;

        return $person ?? self::nextInTurn();
    }

    public static function submit(array $values): string
    {
        [$leadId, $task, $assignee, $changed] = Rls::bypass(fn () => DB::transaction(fn () => self::register($values)));

        if ($task && $changed) {
            TenantJobs::afterResponse(fn () => Rls::bypass(fn () => self::notify($leadId, $assignee)));
        }

        return $leadId;
    }

    private static function register(array $values): array
    {
        DB::statement("select pg_advisory_xact_lock(hashtext('web-lead-demo'))");
        $lead = WebLeads::byPhone($values['phone'], LeadCrm::OPEN);
        $assignee = null;
        $text = self::describe($values['preferred_on'], $values['preferred_slot']);
        $title = LeadTasks::CONFIRM_DEMO . $text;
        $changed = !$lead || $lead->demo_preferred_on !== $values['preferred_on'] || $lead->demo_preferred_slot !== $values['preferred_slot'];

        if ($lead) {
            $active = $lead->owner_id && LeadCrm::team()->contains('id', $lead->owner_id);
            $assignee = $active ? LeadCrm::team()->firstWhere('id', $lead->owner_id) : self::assignee(self::recipients());
            DB::table('web_leads')->where('id', $lead->id)->update([
                'owner_id'            => $assignee?->id,
                'business'            => $lead->business ?: ($values['business'] ?? null),
                'business_type'       => $lead->business_type ?: ($values['business_type'] ?? null),
                'demo_preferred_on'   => $values['preferred_on'],
                'demo_preferred_slot' => $values['preferred_slot'],
                'updated_at'          => now(),
            ]);
            $id = $lead->id;

            if ($changed) {
                WebLeads::event($id, 'note', null, null, "Pidió una demostración: {$text}.");
            }
        } else {
            $assignee = self::assignee(self::recipients());
            $id = WebLeads::create([
                'source'              => 'demo',
                'owner_id'            => $assignee?->id,
                'demo_preferred_on'   => $values['preferred_on'],
                'demo_preferred_slot' => $values['preferred_slot'],
                'note'                => "Pidió una demostración: {$text}.",
            ] + $values);
        }

        $open = DB::table('web_lead_tasks')->where('lead_id', $id)->whereNull('done_at')->whereNull('created_by')->where('title', 'like', LeadTasks::CONFIRM_DEMO . '%')->first();

        if ($open) {
            DB::table('web_lead_tasks')->where('id', $open->id)->update(['title' => mb_substr($title, 0, 80), 'updated_at' => now()->toIso8601String()]);
        }

        $task = $open->id ?? ($changed ? LeadTasks::create($id, $title, self::deadline(now(), LeadCrm::settings()), $assignee?->id, null, false) : null);

        return [$id, $task, $assignee, $changed];
    }

    public static function notify(string $leadId, ?User $assignee): void
    {
        $lead = DB::table('web_leads')->where('id', $leadId)->first();

        if (!$lead) {
            return;
        }

        $config = self::recipients() ?? ['whatsapp' => false, 'email' => true];
        $people = $assignee ? collect([$assignee]) : LeadCrm::admins();
        $wanted = self::describe($lead->demo_preferred_on, $lead->demo_preferred_slot);
        $link = "/admin/funnel/{$lead->id}";
        $url = rtrim((string) config('app.frontend_url'), '/') . $link;
        $body = trim("{$lead->name}, " . ($lead->business ?: 'sin nombre de negocio')) . ". Prefiere {$wanted}.";
        $key = "lead.demo:{$lead->id}:{$lead->demo_preferred_on}:{$lead->demo_preferred_slot}";

        foreach ($people as $user) {
            if (!Notifier::platform($user->id, 'lead.demo', 'Pidieron una demostración', $body, $link, 'web_lead', $lead->id, $key)) {
                continue;
            }

            if ($config['email'] && $user->email) {
                PlatformMail::trySend($user->email, "Pidieron una demostración: {$lead->name}", '<p>' . e($body) . '</p><p><a href="' . e($url) . '">Ver al interesado</a></p>');
            }

            if ($config['whatsapp'] && $user->phone) {
                $params = [$lead->name, $lead->business ?: 'sin nombre de negocio', $wanted, $url];
                PlatformWhatsApp::direct($user->phone, PlatformWhatsApp::text('demo', $params), PlatformWhatsApp::template('demo'), $params);
            }
        }
    }

    public static function deadline(Carbon $from, array $settings): Carbon
    {
        $left = (int) $settings['demo_wait_hours'] * 60;
        $at = $from->copy()->setTimezone(LeadCrm::ZONE)->startOfMinute();

        for ($day = 0; $day < 30; $day++) {
            [$open, $close] = LeadCrm::hoursOn($at, $settings) ?? [null, null];
            $start = $open ? $at->max($open) : $at;

            if ($close && $start->lt($close)) {
                $minutes = (int) $start->diffInMinutes($close, true);

                if ($minutes >= $left) {
                    return $start->copy()->addMinutes($left);
                }

                $left -= $minutes;
            }

            $at = $at->copy()->addDay()->startOfDay();
        }

        return $at;
    }

    public static function escalate(): int
    {
        return Rls::bypass(function () {
            $settings = LeadCrm::settings();
            $tasks = DB::table('web_lead_tasks as k')->join('web_leads as l', 'l.id', '=', 'k.lead_id')->whereNull('k.done_at')->whereNull('k.created_by')
                ->where('k.title', 'like', LeadTasks::CONFIRM_DEMO . '%')->where('l.stage', 'new')->where('k.created_at', '>=', now()->subDays(15)->toIso8601String())
                ->whereNotExists(fn ($q) => $q->from('web_lead_events as e')->whereColumn('e.lead_id', 'l.id')->whereNotNull('e.user_id')->whereColumn('e.created_at', '>=', 'k.created_at'))
                ->get(['k.id', 'k.title', 'k.created_at', 'l.id as lead_id', 'l.name']);
            $sent = 0;

            foreach ($tasks as $task) {
                if (self::deadline(Carbon::parse($task->created_at), $settings)->isFuture()) {
                    continue;
                }

                foreach (LeadCrm::admins() as $admin) {
                    $sent += Notifier::platform($admin->id, 'lead.demo_late', 'Nadie atendió un pedido de demostración', "{$task->name}. {$task->title}.", "/admin/funnel/{$task->lead_id}", 'web_lead', $task->lead_id, "lead.demo_late:{$task->id}") ? 1 : 0;
                }
            }

            return $sent;
        });
    }
}
