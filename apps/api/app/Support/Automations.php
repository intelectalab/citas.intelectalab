<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\Tenant;
use App\Support\Backups\Restorer;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Automations
{
    public const BOOKED_DAYS = 7;

    public const LOOKBACK_DAYS = 7;

    public const BATCH = 200;

    public const VARIABLES = [
        'Nombre'  => 'Nombre del cliente',
        'Empresa' => 'Tu empresa',
        'Cupón'   => 'Código del cupón',
        'Portal'  => 'Dirección del portal',
    ];

    public const TRIGGERS = [
        'birthday' => [
            'label'   => 'Cumpleaños',
            'when'    => 'El día de su cumpleaños.',
            'daily'   => true,
            'time'    => '09:00',
            'delay'   => 0,
            'repeat'  => 365,
            'subject' => '¡Feliz cumpleaños, [Nombre]!',
            'body'    => '<p>¡Feliz cumpleaños, [Nombre]! En [Empresa] queremos celebrarlo contigo.</p><p>Te esperamos en tu próxima visita.</p>',
        ],
        'loyal' => [
            'label'   => 'Llegó a fidelizado',
            'when'    => 'Cuando pasa a "Fidelizado" en el tablero de clientes.',
            'daily'   => true,
            'time'    => '09:00',
            'delay'   => 0,
            'repeat'  => 0,
            'subject' => 'Gracias por elegirnos, [Nombre]',
            'body'    => '<p>Hola [Nombre], gracias por elegir [Empresa] siempre. Para nosotros es un gusto atenderte.</p>',
        ],
        'inactive' => [
            'label'   => 'Cliente que dejó de venir',
            'when'    => 'Cuando cumple los días sin venir de "Grupos de clientes" y no tiene una cita próxima.',
            'daily'   => true,
            'time'    => '09:00',
            'delay'   => 0,
            'repeat'  => 90,
            'subject' => '[Nombre], te extrañamos',
            'body'    => '<p>Hola [Nombre], hace tiempo que no te vemos en [Empresa].</p><p>¿Reservamos tu próxima cita? Puedes hacerlo aquí: [Portal]</p>',
        ],
        'first_visit' => [
            'label'   => 'Primera atención',
            'when'    => 'Después de su primera cita atendida.',
            'daily'   => false,
            'time'    => null,
            'delay'   => 1440,
            'repeat'  => 0,
            'subject' => 'Gracias por venir, [Nombre]',
            'body'    => '<p>Hola [Nombre], gracias por visitarnos en [Empresa]. Esperamos que te haya gustado.</p><p>Cuando quieras volver, reserva aquí: [Portal]</p>',
        ],
        'no_show' => [
            'label'   => 'No asistió',
            'when'    => 'Después de marcarse que no asistió a su cita.',
            'daily'   => false,
            'time'    => null,
            'delay'   => 120,
            'repeat'  => 30,
            'subject' => '[Nombre], te esperábamos',
            'body'    => '<p>Hola [Nombre], hoy te esperábamos en [Empresa].</p><p>Si quieres reprogramar tu cita, puedes hacerlo aquí: [Portal]</p>',
        ],
        'appointment_cancelled' => [
            'label'   => 'Cita cancelada',
            'when'    => 'Después de que se cancela su cita y no tiene otra próxima.',
            'daily'   => false,
            'time'    => null,
            'delay'   => 60,
            'repeat'  => 30,
            'subject' => '[Nombre], ¿buscamos otro horario?',
            'body'    => '<p>Hola [Nombre], vimos que se canceló tu cita en [Empresa].</p><p>Cuando quieras, elige otro horario aquí: [Portal]</p>',
        ],
        'package_low' => [
            'label'   => 'Paquete por acabarse',
            'when'    => 'Cuando a su paquete le quedan pocas sesiones, después de usar una.',
            'daily'   => false,
            'time'    => null,
            'delay'   => 0,
            'repeat'  => 30,
            'subject' => '[Nombre], te quedan pocas sesiones',
            'body'    => '<p>Hola [Nombre], a tu paquete en [Empresa] le quedan pocas sesiones.</p><p>Si quieres seguir, puedes renovarlo en tu próxima visita.</p>',
        ],
        'membership_expiring' => [
            'label'   => 'Membresía por vencer',
            'when'    => 'Unos días antes de que venza su membresía (si no se renueva sola).',
            'daily'   => true,
            'time'    => '09:00',
            'delay'   => 0,
            'repeat'  => 30,
            'subject' => '[Nombre], tu membresía vence pronto',
            'body'    => '<p>Hola [Nombre], tu membresía en [Empresa] vence pronto.</p><p>Renuévala en tu próxima visita para no perder tus beneficios.</p>',
        ],
        'vip' => [
            'label'   => 'Llegó a cliente VIP',
            'when'    => 'Cuando una compra lo lleva al monto de cliente VIP de los últimos 12 meses.',
            'daily'   => false,
            'time'    => null,
            'delay'   => 0,
            'repeat'  => 365,
            'subject' => '[Nombre], ahora eres cliente VIP',
            'body'    => '<p>Hola [Nombre], gracias por tu confianza: ahora eres cliente VIP de [Empresa].</p><p>Te esperamos pronto.</p>',
        ],
    ];

    public const CHANNELS = ['email', 'whatsapp', 'both'];

    public const TWINS = ['package_low', 'membership_expiring'];

    public static function noticeOn(string $tenantId, string $key): bool
    {
        return in_array($key, self::TWINS, true) && (Messaging::settings($tenantId)[$key]['enabled'] ?? false);
    }

    public static function turnOffNotice(string $tenantId, string $key, ?string $userId): bool
    {
        if (!self::noticeOn($tenantId, $key)) {
            return false;
        }

        DB::table('message_settings')->upsert([[
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'kind' => $key, 'enabled' => false,
            'options' => json_encode(Messaging::settings($tenantId)[$key]['options']), 'updated_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
        ]], ['tenant_id', 'kind'], ['enabled', 'updated_by', 'updated_at']);

        return true;
    }

    public static function turnOffRule(string $tenantId, string $key, ?string $userId): bool
    {
        $ids = DB::table('automation_rules')->where('tenant_id', $tenantId)->where('is_active', true)
            ->where(fn ($q) => $q->where('replaces', $key)->when(in_array($key, self::TWINS, true), fn ($q) => $q->orWhere(fn ($q) => $q->where('trigger_event', $key)->where('is_custom', false))))
            ->pluck('id')->all();

        if (!$ids) {
            return false;
        }

        DB::table('automation_rules')->whereIn('id', $ids)->update(['is_active' => false, 'enabled_at' => null, 'updated_by' => $userId, 'updated_at' => now()]);
        array_map(fn ($id) => Flows\FlowEngine::stopRule($id, 'rule_off'), $ids);

        return true;
    }

    public const OUTCOME_SQL = "CASE WHEN m.status IN ('failed', 'not_sent') AND coalesce(m.error, '') NOT LIKE '%Se envió por correo.' THEN 'failed' WHEN m.status = 'queued' AND m.attempts > 0 THEN 'retrying' ELSE l.result END";

    public static function outcome(object $row): array
    {
        $status = $row->message_status ?? null;
        $error = (string) ($row->message_error ?? '');
        $attempts = (int) ($row->message_attempts ?? 0);

        if (in_array($status, ['failed', 'not_sent'], true) && !str_ends_with($error, 'Se envió por correo.')) {
            return ['failed', $error !== '' ? $error : $row->reason];
        }

        if ($status === 'queued' && $attempts > 0) {
            return ['retrying', 'Intento ' . $attempts . ' de ' . Messaging::MAX_ATTEMPTS . ' con error; se vuelve a intentar sola.' . ($error !== '' ? ' ' . $error : '')];
        }

        if ($row->result === 'sent' && $error !== '' && str_ends_with($error, 'Se envió por correo.')) {
            return ['sent', $error];
        }

        return [$row->result, $row->reason];
    }

    public const CONDITIONS = [
        'package_low'         => ['key' => 'remaining', 'default' => 1, 'min' => 1, 'max' => 20],
        'membership_expiring' => ['key' => 'days', 'default' => 7, 'min' => 1, 'max' => 60],
    ];

    public static function condition(object $rule, string $key): ?int
    {
        $definition = self::CONDITIONS[$key] ?? null;

        if (!$definition) {
            return null;
        }

        $conditions = is_string($rule->conditions ?? null) ? (json_decode($rule->conditions, true) ?: []) : (array) ($rule->conditions ?? []);

        return max($definition['min'], min($definition['max'], (int) ($conditions[$definition['key']] ?? $definition['default'])));
    }

    public static function channelOf(object $rule): string
    {
        return in_array($rule->channel ?? 'email', self::CHANNELS, true) ? $rule->channel : 'email';
    }

    public static function rules(Tenant $tenant): array
    {
        $existing = DB::table('automation_rules')->where('tenant_id', $tenant->id)->where('is_custom', false)->pluck('trigger_event')->all();
        $missing = array_diff(array_keys(self::TRIGGERS), $existing);

        if ($missing) {
            DB::table('automation_rules')->insertOrIgnore(array_map(fn ($key) => [
                'id'            => (string) Str::uuid(),
                'tenant_id'     => $tenant->id,
                'name'          => self::TRIGGERS[$key]['label'],
                'trigger_event' => $key,
                'channel'       => 'email',
                'subject'       => self::TRIGGERS[$key]['subject'],
                'body'          => self::TRIGGERS[$key]['body'],
                'send_time'     => self::TRIGGERS[$key]['time'],
                'delay_minutes' => self::TRIGGERS[$key]['delay'],
                'repeat_days'   => self::TRIGGERS[$key]['repeat'],
                'is_active'     => false,
                'created_at'    => now(),
                'updated_at'    => now(),
            ], array_values($missing)));
        }

        $rows = DB::table('automation_rules')->where('tenant_id', $tenant->id)->where('is_custom', false)->whereIn('trigger_event', array_keys(self::TRIGGERS))->get()->keyBy('trigger_event');

        return collect(array_keys(self::TRIGGERS))->mapWithKeys(fn ($key) => [$key => $rows[$key]])->all();
    }

    public static function runDue(): int
    {
        $sent = 0;
        $tenantIds = DB::table('automation_rules')->where('is_active', true)->distinct()->pluck('tenant_id');

        foreach (Tenant::whereIn('id', $tenantIds)->whereNotIn('id', Restorer::pausedTenants())->where('status', 'active')->with('settings')->get() as $tenant) {
            try {
                $sent += Rls::asTenant($tenant->id, fn () => self::run($tenant));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $sent;
    }

    public static function run(Tenant $tenant, bool $force = false): int
    {
        if (!$tenant->hasModule('automations') || (!Messaging::emailReady($tenant->id) && !WhatsApp::connected($tenant->id))) {
            return 0;
        }

        if (!$force && !Cache::add(TenantKeys::for($tenant->id, 'automations-run'), true, 60)) {
            return 0;
        }

        $sent = 0;

        foreach (self::rules($tenant) as $key => $rule) {
            if (!$rule->is_active || !$rule->enabled_at || self::noticeOn($tenant->id, $key) || Flows\FlowEngine::handles($rule)) {
                continue;
            }

            foreach (self::candidates($tenant, $key, $rule) as $candidate) {
                $sent += self::send($tenant, $rule, $candidate->customer_id, $candidate->appointment_id ?? null) ? 1 : 0;
            }
        }

        return $sent;
    }

    private static function eligible(Tenant $tenant, object $rule, Carbon $now): Builder
    {
        $dayStart = $now->copy()->setTimezone($tenant->zone())->startOfDay();

        return DB::table('customers as c')
            ->where('c.tenant_id', $tenant->id)
            ->whereNull('c.deleted_at')
            ->where(fn ($reach) => $reach
                ->where(fn ($mail) => $mail->whereNotNull('c.email')->whereExists(self::accepted('email')))
                ->when(self::channelOf($rule) !== 'email', fn ($q) => $q->orWhere(fn ($wa) => $wa->whereNotNull('c.phone')->whereExists(self::accepted('whatsapp'))
                    ->whereNotExists(fn ($no) => $no->select(DB::raw(1))->from('customer_consents as cv')->whereColumn('cv.customer_id', 'c.id')
                        ->where('cv.channel', 'whatsapp')->where('cv.granted', false)->whereNotNull('cv.revoked_at')))))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('automation_logs as l')
                ->whereColumn('l.customer_id', 'c.id')->where('l.tenant_id', $tenant->id)->where('l.result', 'sent')->where('l.is_notice', false)
                ->where('l.created_at', '>=', $dayStart->toIso8601String()))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('automation_logs as l')
                ->whereColumn('l.customer_id', 'c.id')->where('l.automation_rule_id', $rule->id)->where('l.result', 'sent')
                ->when((int) $rule->repeat_days > 0, fn ($q) => $q->where('l.created_at', '>=', $now->copy()->subDays((int) $rule->repeat_days)->toIso8601String())));
    }

    private static function accepted(string $channel): \Closure
    {
        return fn ($q) => $q->select(DB::raw(1))->from('customer_consents as cc')->whereColumn('cc.customer_id', 'c.id')
            ->where('cc.channel', Promotions::CONSENTS[$channel])->where('cc.granted', true);
    }

    public static function template(object $rule): ?array
    {
        $value = is_string($rule->whatsapp ?? null) ? json_decode($rule->whatsapp, true) : (array) ($rule->whatsapp ?? []);

        return empty($value['template']) ? null : ['name' => (string) $value['template'], 'language' => (string) ($value['language'] ?? 'es'), 'params' => array_values((array) ($value['params'] ?? []))];
    }

    private static function candidates(Tenant $tenant, string $key, object $rule)
    {
        return self::matching($tenant, $key, $rule, self::eligible($tenant, $rule, now()));
    }

    public static function matching(Tenant $tenant, string $key, object $rule, Builder $query)
    {
        $now = now();
        $local = $now->copy()->setTimezone($tenant->zone());
        $enabled = Carbon::parse($rule->enabled_at);

        if (self::TRIGGERS[$key]['daily'] && $local->format('H:i') < substr((string) ($rule->send_time ?: self::TRIGGERS[$key]['time']), 0, 5)) {
            return collect();
        }

        $delay = $now->copy()->subMinutes((int) $rule->delay_minutes);
        $oldest = $delay->copy()->subDays(self::LOOKBACK_DAYS);

        switch ($key) {
            case 'birthday':
                $query->whereRaw('extract(month from c.birth_date) = ? AND extract(day from c.birth_date) = ?', [$local->month, $local->day])
                    ->select('c.id as customer_id');
                break;

            case 'inactive':
                $days = (int) AppointmentFlow::rule($tenant, 'crm.inactive_days');
                $last = DB::table('appointments')->where('tenant_id', $tenant->id)->where('status', AppointmentFlow::COMPLETED)
                    ->groupBy('customer_id')->selectRaw('customer_id, max(starts_at) AS last_visit');
                $query->joinSub($last, 'v', 'v.customer_id', '=', 'c.id')
                    ->where('v.last_visit', '<=', $now->copy()->subDays($days)->toIso8601String())
                    ->where('v.last_visit', '>', $now->copy()->subDays($days + self::LOOKBACK_DAYS)->toIso8601String())
                    ->where('v.last_visit', '>=', $enabled->copy()->subDays($days)->toIso8601String())
                    ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('appointments as a')->whereColumn('a.customer_id', 'c.id')
                        ->whereIn('a.status', [AppointmentFlow::PENDING, AppointmentFlow::CONFIRMED])->where('a.starts_at', '>', $now->toIso8601String()))
                    ->select('c.id as customer_id');
                break;

            case 'loyal':
                $query->whereExists(fn ($q) => $q->select(DB::raw(1))->from('customer_stage_changes as h')
                    ->join('pipeline_stages as s', 's.id', '=', 'h.to_stage_id')
                    ->whereColumn('h.customer_id', 'c.id')->where('s.system_key', 'loyal')
                    ->where('h.created_at', '>=', $enabled->toIso8601String())
                    ->where('h.created_at', '>', $now->copy()->subDays(self::LOOKBACK_DAYS)->toIso8601String()))
                    ->select('c.id as customer_id');
                break;

            case 'first_visit':
                $query->join('appointments as a', 'a.customer_id', '=', 'c.id')
                    ->where('a.tenant_id', $tenant->id)
                    ->where('a.status', AppointmentFlow::COMPLETED)
                    ->where('a.completed_at', '>=', $enabled->toIso8601String())
                    ->where('a.completed_at', '<=', $delay->toIso8601String())
                    ->where('a.completed_at', '>', $oldest->toIso8601String())
                    ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('appointments as o')->whereColumn('o.customer_id', 'c.id')
                        ->where('o.status', AppointmentFlow::COMPLETED)->whereColumn('o.id', '!=', 'a.id')->whereColumn('o.starts_at', '<=', 'a.starts_at'))
                    ->select('c.id as customer_id', 'a.id as appointment_id');
                break;

            case 'no_show':
                $query->join('appointments as a', 'a.customer_id', '=', 'c.id')
                    ->join('appointment_status_history as h', fn ($j) => $j->on('h.appointment_id', '=', 'a.id')->where('h.to_status', '=', AppointmentFlow::NO_SHOW))
                    ->where('a.tenant_id', $tenant->id)
                    ->where('a.status', AppointmentFlow::NO_SHOW)
                    ->where('h.created_at', '>=', $enabled->toIso8601String())
                    ->where('h.created_at', '<=', $delay->toIso8601String())
                    ->where('h.created_at', '>', $oldest->toIso8601String())
                    ->select('c.id as customer_id', 'a.id as appointment_id');
                break;

            case 'appointment_cancelled':
                $query->join('appointments as a', 'a.customer_id', '=', 'c.id')
                    ->join('appointment_status_history as h', fn ($j) => $j->on('h.appointment_id', '=', 'a.id')->where('h.to_status', '=', AppointmentFlow::CANCELLED))
                    ->where('a.tenant_id', $tenant->id)
                    ->where('a.status', AppointmentFlow::CANCELLED)
                    ->where('h.created_at', '>=', $enabled->toIso8601String())
                    ->where('h.created_at', '<=', $delay->toIso8601String())
                    ->where('h.created_at', '>', $oldest->toIso8601String())
                    ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('appointments as o')->whereColumn('o.customer_id', 'c.id')
                        ->whereIn('o.status', [AppointmentFlow::PENDING, AppointmentFlow::CONFIRMED])->where('o.starts_at', '>', $now->toIso8601String()))
                    ->select('c.id as customer_id', 'a.id as appointment_id');
                break;

            case 'package_low':
                $left = DB::table('customer_package_items')->groupBy('customer_package_id')
                    ->selectRaw('customer_package_id, sum(greatest(sessions_total - sessions_used, 0)) AS left_count');
                $query->join('customer_packages as p', 'p.customer_id', '=', 'c.id')
                    ->joinSub($left, 'pl', 'pl.customer_package_id', '=', 'p.id')
                    ->where('p.tenant_id', $tenant->id)
                    ->where('p.status', 'active')
                    ->where('pl.left_count', '>', 0)
                    ->where('pl.left_count', '<=', self::condition($rule, $key))
                    ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('package_usages as u')->whereColumn('u.customer_package_id', 'p.id')
                        ->where('u.used_at', '>=', $enabled->toIso8601String())
                        ->where('u.used_at', '<=', $delay->toIso8601String())
                        ->where('u.used_at', '>', $oldest->toIso8601String()))
                    ->select('c.id as customer_id');
                break;

            case 'membership_expiring':
                $today = $local->copy()->startOfDay();
                $query->join('memberships as m', 'm.customer_id', '=', 'c.id')
                    ->where('m.tenant_id', $tenant->id)
                    ->where('m.status', 'active')
                    ->where('m.auto_renew', false)
                    ->whereBetween('m.ends_at', [$today->toDateString(), $today->copy()->addDays(self::condition($rule, $key))->toDateString()])
                    ->select('c.id as customer_id');
                break;

            case 'vip':
                $paidAt = 'coalesce(x.paid_at, x.created_at)';
                $spend = DB::table('sales')->where('tenant_id', $tenant->id)
                    ->whereIn('status', ['paid', 'partial', 'partially_refunded'])
                    ->whereNotNull('customer_id')
                    ->whereRaw('coalesce(paid_at, created_at) >= ?', [$now->copy()->subMonths(12)->toIso8601String()])
                    ->groupBy('customer_id')
                    ->selectRaw('customer_id, sum(paid) AS spent');
                $query->joinSub($spend, 's', 's.customer_id', '=', 'c.id')
                    ->where('s.spent', '>=', max(0.01, (float) AppointmentFlow::rule($tenant, 'crm.vip_spend')))
                    ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('sales as x')->whereColumn('x.customer_id', 'c.id')
                        ->where('x.tenant_id', $tenant->id)
                        ->whereIn('x.status', ['paid', 'partial', 'partially_refunded'])
                        ->whereRaw("{$paidAt} >= ?", [$enabled->toIso8601String()])
                        ->whereRaw("{$paidAt} <= ?", [$delay->toIso8601String()])
                        ->whereRaw("{$paidAt} > ?", [$oldest->toIso8601String()]))
                    ->select('c.id as customer_id');
                break;
        }

        return $query->limit(self::BATCH)->get()->unique('customer_id')->values();
    }

    public static function send(Tenant $tenant, object $rule, string $customerId, ?string $appointmentId = null): bool
    {
        $customer = Customer::where('tenant_id', $tenant->id)->find($customerId);

        if (!$customer) {
            return false;
        }

        $logId = (string) Str::uuid();
        $coupon = $rule->coupon_id ? DB::table('coupons')->where('id', $rule->coupon_id)->first() : null;
        $vars = [
            'Nombre'  => $customer->first_name,
            'Empresa' => Messaging::companyName($tenant),
            'Cupón'   => $coupon->code ?? '',
            'Portal'  => rtrim((string) config('app.frontend_url'), '/') . '/login',
        ];

        $body = RichText::fill((string) $rule->body, $vars);

        if ($coupon && !str_contains((string) $rule->body, '[Cupón]')) {
            $body = RichText::append($body, "Usa el cupón {$coupon->code}" . ($coupon->description ? " ({$coupon->description})" : '') . ' en tu próxima visita.');
        }

        $body = RichText::append($body, "—\nSi no quieres recibir más promociones de {$vars['Empresa']}, entra aquí: " . Campaigns::unsubscribeUrl($logId));

        $data = [
            'kind'        => 'automation',
            'customer'    => $customer,
            'subject'     => Messaging::render((string) $rule->subject, $vars),
            'body'        => $body,
            'entity_type' => 'automation',
            'entity_id'   => $rule->id,
            'dedupe_key'  => "automation:{$rule->id}:{$customer->id}:" . ($appointmentId ?? now($tenant->zone())->toDateString()),
            'user'        => null,
        ];

        $channel = self::channelOf($rule);
        $message = null;
        $why = null;

        if ($channel !== 'email') {
            $template = self::template($rule);
            $why = $template ? WhatsApp::blocker($tenant, $customer, 'automation', true, $template) : self::NO_TEMPLATE;

            if ($why === null) {
                $values = $vars + ['Apellido' => (string) $customer->last_name, 'Baja' => Campaigns::unsubscribeUrl($logId)];
                $message = WhatsApp::store($tenant, $data + [
                    'vars'     => collect($template['params'])->mapWithKeys(fn ($key, $i) => [(string) ($i + 1) => (string) ($values[$key] ?? '')])->all(),
                    'template' => ['name' => $template['name'], 'language' => $template['language']],
                    'fallback' => $channel === 'whatsapp',
                ]);
            }
        }

        if (($channel === 'both' || !$message) && Promotions::allowed($customer->id, 'email')) {
            $email = Messaging::store($tenant, $data);
            $message ??= $email;
        }

        if (!$message) {
            if ($why !== null && !Promotions::allowed($customer->id, 'email')) {
                self::logBlocked($tenant, $rule, $customer->id, $appointmentId, $why);
            }

            return false;
        }

        DB::table('automation_logs')->insert([
            'id'                 => $logId,
            'tenant_id'          => $tenant->id,
            'automation_rule_id' => $rule->id,
            'customer_id'        => $customer->id,
            'appointment_id'     => $appointmentId,
            'message_id'         => $message->id,
            'result'             => $message->error === MessageCharges::NO_BALANCE ? 'skipped' : ($message->status === 'not_sent' ? 'failed' : 'sent'),
            'reason'             => $message->status === 'not_sent' ? mb_substr((string) $message->error, 0, 255) : null,
            'created_at'         => now(),
        ]);

        return $message->status !== 'not_sent';
    }

    public const NO_TEMPLATE = 'Esta automatización no tiene su plantilla de WhatsApp aprobada por Meta.';

    private static function logBlocked(Tenant $tenant, object $rule, string $customerId, ?string $appointmentId, string $why): void
    {
        $known = DB::table('automation_logs')->where('tenant_id', $tenant->id)->where('automation_rule_id', $rule->id)->where('customer_id', $customerId)
            ->where('created_at', '>=', now($tenant->zone())->startOfDay()->toIso8601String())->exists();

        if ($known) {
            return;
        }

        DB::table('automation_logs')->insert([
            'id'                 => (string) Str::uuid(),
            'tenant_id'          => $tenant->id,
            'automation_rule_id' => $rule->id,
            'customer_id'        => $customerId,
            'appointment_id'     => $appointmentId,
            'result'             => 'skipped',
            'reason'             => mb_substr($why, 0, 255),
            'created_at'         => now(),
        ]);
    }

    public static function results(Tenant $tenant): array
    {
        $monthStart = now($tenant->zone())->startOfMonth()->toIso8601String();

        $sent = DB::table('automation_logs as l')
            ->join('messages as m', 'm.id', '=', 'l.message_id')
            ->where('l.tenant_id', $tenant->id)
            ->where('l.created_at', '>=', $monthStart)
            ->whereIn('m.status', ['sent', 'simulated', 'queued'])
            ->groupBy('l.automation_rule_id')
            ->selectRaw('l.automation_rule_id, count(*) AS total')
            ->pluck('total', 'l.automation_rule_id');

        $booked = DB::table('automation_logs as l')
            ->join('messages as m', 'm.id', '=', 'l.message_id')
            ->join('appointments as a', fn ($j) => $j->on('a.customer_id', '=', 'l.customer_id')
                ->whereColumn('a.created_at', '>=', 'l.created_at')
                ->whereRaw("a.created_at < l.created_at + interval '" . self::BOOKED_DAYS . " days'"))
            ->where('l.tenant_id', $tenant->id)
            ->where('l.created_at', '>=', $monthStart)
            ->whereIn('m.status', ['sent', 'simulated'])
            ->groupBy('l.automation_rule_id')
            ->selectRaw('l.automation_rule_id, count(DISTINCT l.customer_id) AS total')
            ->pluck('total', 'l.automation_rule_id');

        $last = DB::table('automation_logs')
            ->where('tenant_id', $tenant->id)
            ->where('result', 'sent')
            ->groupBy('automation_rule_id')
            ->selectRaw('automation_rule_id, max(created_at) AS at')
            ->pluck('at', 'automation_rule_id');

        $failed = DB::table('automation_logs as l')
            ->leftJoin('messages as m', 'm.id', '=', 'l.message_id')
            ->where('l.tenant_id', $tenant->id)
            ->where('l.created_at', '>=', $monthStart)
            ->whereRaw('(' . self::OUTCOME_SQL . ") = 'failed'")
            ->groupBy('l.automation_rule_id')
            ->selectRaw('l.automation_rule_id, count(*) AS total')
            ->pluck('total', 'l.automation_rule_id');

        return collect(self::rules($tenant))->mapWithKeys(fn ($rule) => [$rule->id => [
            'sent_month'   => (int) ($sent[$rule->id] ?? 0),
            'failed_month' => (int) ($failed[$rule->id] ?? 0),
            'booked_month' => (int) ($booked[$rule->id] ?? 0),
            'last_sent_at' => isset($last[$rule->id]) ? Carbon::parse($last[$rule->id])->setTimezone($tenant->zone())->format('Y-m-d\TH:i') : null,
        ]])->all();
    }
}
