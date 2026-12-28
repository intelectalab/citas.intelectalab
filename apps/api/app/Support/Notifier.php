<?php

namespace App\Support;

use App\Models\Appointment;
use App\Models\AvailabilityBlock;
use App\Models\Customer;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Notifier
{
    public const ABSENCE_DAYS_AHEAD = 3;
    public const KEEP_READ_DAYS = 90;
    public const KEEP_UNREAD_DAYS = 180;

    public const CATEGORIES = [
        'appointments'  => ['label' => 'Citas nuevas, cambios y cancelaciones', 'desc' => 'Reservas en línea, citas que te agendan, reprogramaciones y cancelaciones.', 'prefixes' => ['appointment.booked', 'appointment.moved', 'appointment.cancelled', 'appointment.portal_', 'block.affected', 'class.']],
        'confirmations' => ['label' => 'Citas sin confirmar y liberadas', 'desc' => 'Citas que siguen sin confirmar y las que se liberaron por eso.', 'prefixes' => ['appointment.unconfirmed', 'appointment.released']],
        'team'          => ['label' => 'Ausencias del equipo y salas', 'desc' => 'Vacaciones y permisos que se acercan, y salas o equipos que dejan de funcionar.', 'prefixes' => ['block.soon', 'room.']],
        'walkin'        => ['label' => 'Cola sin cita y lista de espera', 'desc' => 'Quien se anota en la cola y los horarios que se liberan para la lista de espera.', 'prefixes' => ['walkin.', 'waitlist.']],
        'money'         => ['label' => 'Caja, pagos y devoluciones', 'desc' => 'Pagos en línea, diferencias de caja y devoluciones por aprobar.', 'prefixes' => ['cash.', 'refund.', 'payment.', 'wallet.']],
        'customers'     => ['label' => '{Clients}', 'desc' => 'Paquetes, membresías, presupuestos, controles, encuestas, respuestas por correo y {clients} que ya no pueden reservar.', 'prefixes' => ['package.', 'membership.', 'quote.', 'recall.', 'survey.', 'customer.', 'inbox.']],
        'stock'         => ['label' => 'Stock', 'desc' => 'Productos que se acaban y reposiciones.', 'prefixes' => ['inventory.']],
        'records'       => ['label' => 'Fichas y atenciones', 'desc' => 'Fichas sin firmar, atenciones abiertas y accesos de emergencia.', 'prefixes' => ['record.', 'attention.']],
        'summary'       => ['label' => 'Resumen de la semana', 'desc' => 'Los lunes por la mañana, si administras el negocio: lo vendido, las citas atendidas, las faltas y una idea para la semana.', 'prefixes' => ['digest.']],
    ];

    public static function categoryOf(string $type): ?string
    {
        foreach (self::CATEGORIES as $key => $category) {
            foreach ($category['prefixes'] as $prefix) {
                if (str_starts_with($type, $prefix)) {
                    return $key;
                }
            }
        }

        return null;
    }

    public static function settingsOf(User $user): array
    {
        $saved = $user->getAttribute('notice_settings');
        $own = is_array($saved) ? $saved : [];
        $tenant = $user->tenant_id ? Tenant::find($user->tenant_id) : null;
        $categories = [];
        $vocabulary = $tenant ? $tenant->vocabulary() : [];
        $words = ['{Clients}' => \Illuminate\Support\Str::ucfirst($vocabulary['clients'] ?? 'Clientes'), '{clients}' => \Illuminate\Support\Str::lower($vocabulary['clients'] ?? 'clientes')];
        $emailDefault = $tenant ? (bool) RuleCatalog::value($tenant, 'notices.email') : false;

        foreach (self::CATEGORIES as $key => $category) {
            $default = $tenant ? (bool) RuleCatalog::value($tenant, "notices.{$key}") : true;
            $chosen = $own['on'][$key] ?? null;
            $mail = $own['email'][$key] ?? null;

            $categories[] = [
                'key'           => $key,
                'label'         => strtr($category['label'], $words),
                'desc'          => strtr($category['desc'], $words),
                'on'            => is_bool($chosen) ? $chosen : $default,
                'default'       => $default,
                'own'           => is_bool($chosen),
                'email'         => is_bool($mail) ? $mail : $emailDefault,
                'email_default' => $emailDefault,
                'email_own'     => is_bool($mail),
            ];
        }

        $companyDays = $tenant ? (int) RuleCatalog::value($tenant, 'notices.absence_days') : self::ABSENCE_DAYS_AHEAD;
        $days = isset($own['absence_days']) && is_int($own['absence_days']) ? $own['absence_days'] : null;

        return [
            'categories'           => $categories,
            'absence_days'         => $days ?? $companyDays,
            'company_absence_days' => $companyDays,
            'own_absence_days'     => $days !== null,
            'ready'                => true,
            'email_address'        => $user->email ? (string) $user->email : null,
            'email_ready'          => PlatformMail::$outbox !== null || PlatformMail::ready(),
        ];
    }

    private static function ownSettings(string $userId): array
    {
        $raw = DB::table('users')->where('id', $userId)->value('notice_settings');
        $own = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);

        return is_array($own) ? $own : [];
    }

    public static function wantsEmail(string $tenantId, string $userId, string $type): bool
    {
        $category = self::categoryOf($type);

        if ($category === null) {
            return false;
        }

        $chosen = self::ownSettings($userId)['email'][$category] ?? null;

        if (is_bool($chosen)) {
            return $chosen;
        }

        $tenant = Tenant::find($tenantId);

        return $tenant ? (bool) RuleCatalog::value($tenant, 'notices.email') : false;
    }

    private static function mailOut(string $tenantId, string $userId, string $type, string $title, ?string $body, ?string $link): void
    {
        if (GatewayRefunds::rehearsing() || (PlatformMail::$outbox === null && !PlatformMail::ready()) || !self::wantsEmail($tenantId, $userId, $type) || PlatformGrowth\PlatformFlows::coversNotice($type, $tenantId)) {
            return;
        }

        $user = DB::table('users')->where('id', $userId)->where('status', 'active')->first(['email', 'first_name']);

        if (!$user || !$user->email) {
            return;
        }

        $tenant = Tenant::find($tenantId);
        $url = $link ? rtrim((string) config('app.frontend_url'), '/') . '/' . ltrim($link, '/') : null;
        $html = '<p>Hola ' . e((string) $user->first_name) . ':</p>'
            . '<p><strong>' . e($title) . '</strong></p>'
            . ($body ? '<p>' . nl2br(e($body)) . '</p>' : '')
            . ($url ? '<p><a href="' . e($url) . '">Ver en el sistema</a></p>' : '')
            . '<p style="font-size:12px;color:#64748b">Recibes este correo porque lo elegiste en Notificaciones → Qué avisos recibo. Ahí puedes apagarlo.</p>';
        $send = fn () => PlatformMail::trySend((string) $user->email, $title, $html, $tenant);

        if (PlatformMail::$outbox !== null) {
            $send();

            return;
        }

        TenantJobs::afterResponse($send, $tenantId);
    }

    public static function wants(string $tenantId, string $userId, string $type): bool
    {
        $category = self::categoryOf($type);

        if ($category === null) {
            return true;
        }

        $raw = DB::table('users')->where('id', $userId)->value('notice_settings');
        $own = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);
        $chosen = is_array($own) ? ($own['on'][$category] ?? null) : null;

        if (is_bool($chosen)) {
            return $chosen;
        }

        $tenant = Tenant::find($tenantId);

        return $tenant ? (bool) RuleCatalog::value($tenant, "notices.{$category}") : true;
    }

    public static function absenceDaysFor(Tenant $tenant, string $userId): int
    {
        $raw = DB::table('users')->where('id', $userId)->value('notice_settings');
        $own = is_string($raw) ? json_decode($raw, true) : null;

        if (is_array($own) && isset($own['absence_days']) && is_int($own['absence_days'])) {
            return $own['absence_days'];
        }

        return (int) RuleCatalog::value($tenant, 'notices.absence_days');
    }

    public static function frontDeskIds(string $tenantId, ?string $branchId, array $slugs = ['reception', 'cashier']): array
    {
        if (!$branchId || !($tenant = Tenant::find($tenantId)) || !RuleCatalog::value($tenant, 'notices.front_desk')) {
            return [];
        }

        return User::where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->whereHas('roles', fn ($r) => $r->whereIn('slug', $slugs))
            ->get()
            ->filter(fn (User $user) => in_array($branchId, Access::branchesOf($user), true))
            ->pluck('id')
            ->values()
            ->all();
    }

    public static function prune(): int
    {
        return (int) Rls::bypass(fn () => DB::table('user_notifications')
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereNotNull('read_at')->where('created_at', '<', now()->subDays(self::KEEP_READ_DAYS)))
                ->orWhere('created_at', '<', now()->subDays(self::KEEP_UNREAD_DAYS)))
            ->delete());
    }

    public static function appointmentStep(Appointment $appointment, ?string $from, string $to, User|Customer $actor): void
    {
        try {
            $byCustomer = $actor instanceof Customer;
            $created = $from === null;
            $moved = !$created && $from === $to;
            $cancelled = !$moved && $to === AppointmentFlow::CANCELLED;
            $confirmed = !$moved && !$created && $to === AppointmentFlow::CONFIRMED;

            if (!$created && !$moved && !$cancelled && !($confirmed && $byCustomer)) {
                return;
            }

            $appointment->loadMissing(['customer', 'service', 'professional', 'branch']);
            $professionalUser = $appointment->professional?->user_id;
            $admins = array_merge(self::adminIds($appointment->tenant_id), self::managerIds($appointment->tenant_id, $appointment->branch_id));
            $desk = self::frontDeskIds($appointment->tenant_id, $appointment->branch_id);

            if ($byCustomer) {
                [$type, $title] = match (true) {
                    $created   => ['appointment.portal_booked', 'Nueva reserva desde el portal'],
                    $moved     => ['appointment.portal_moved', 'Un cliente cambió su cita'],
                    $cancelled => ['appointment.portal_cancelled', 'Un cliente canceló su cita'],
                    default    => ['appointment.portal_confirmed', 'Cita confirmada por el cliente'],
                };
                $recipients = $confirmed ? [$professionalUser] : [$professionalUser, ...$admins, ...$desk];
            } else {
                [$type, $title] = match (true) {
                    $created => ['appointment.booked', 'Te agendaron una cita'],
                    $moved   => ['appointment.moved', 'Reprogramaron una cita'],
                    default  => ['appointment.cancelled', 'Cancelaron una cita'],
                };
                $recipients = match (true) {
                    $cancelled => [$professionalUser, ...$admins, ...$desk],
                    $moved     => [$professionalUser, ...$desk],
                    default    => [$professionalUser],
                };
            }

            $recipients = array_diff(array_filter($recipients), [$byCustomer ? null : $actor->id]);

            $timezone = $appointment->branch?->timezone ?: (Tenant::find($appointment->tenant_id)?->timezone ?: 'America/Lima');
            $when = Carbon::parse($appointment->starts_at)->setTimezone($timezone)->locale('es')->isoFormat('ddd D [de] MMM, HH:mm');
            $who = $appointment->customer ? \App\Support\Person::name($appointment->customer) : null;
            $with = $appointment->professional?->display_name;

            foreach (array_unique($recipients) as $userId) {
                $parts = [$who, $appointment->service?->name, $when, $userId === $professionalUser ? null : $with];

                self::send($appointment->tenant_id, $userId, $type, $title, implode(' · ', array_filter($parts)), '/agenda', 'appointment', $appointment->id);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function forgetBlock(string $blockId): void
    {
        try {
            DB::table('user_notifications')->where('type', 'block.soon')->where('entity_type', 'block')->where('entity_id', $blockId)->delete();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function upcomingAbsences(Tenant $tenant): void
    {
        try {
            $blocks = AvailabilityBlock::where('tenant_id', $tenant->id)
                ->whereNotNull('professional_id')
                ->where('starts_at', '>', now()->toIso8601String())
                ->where('starts_at', '<=', now()->addDays(30)->toIso8601String())
                ->with('professional')
                ->get();

            if ($blocks->isEmpty()) {
                return;
            }

            $daysFor = [];
            $admins = self::adminIds($tenant->id);
            $timezone = $tenant->zone();
            $format = fn ($date) => Carbon::parse($date)->setTimezone($timezone)->locale('es')->isoFormat('ddd D [de] MMM, HH:mm');

            foreach ($blocks as $block) {
                $professionalUser = $block->professional?->user_id;
                $kind = AvailabilityBlock::KINDS[$block->kind] ?? 'Ausencia';
                $range = "{$format($block->starts_at)} a {$format($block->ends_at)}";

                foreach (array_unique(array_filter([$professionalUser, ...$admins])) as $userId) {
                    $days = $daysFor[$userId] ??= self::absenceDaysFor($tenant, $userId);

                    if ($days <= 0 || Carbon::parse($block->starts_at)->gt(now()->addDays($days))) {
                        continue;
                    }

                    $own = $userId === $professionalUser;

                    self::send(
                        $tenant->id,
                        $userId,
                        'block.soon',
                        $own ? 'Tienes una ausencia próxima' : 'Ausencia próxima en el equipo',
                        implode(' · ', array_filter([$own ? null : $block->professional?->display_name, $kind, $range, $block->reason])),
                        '/blocks',
                        'block',
                        $block->id,
                        "block-soon:{$block->id}:" . Carbon::parse($block->starts_at)->format('YmdHi') . '-' . Carbon::parse($block->ends_at)->format('YmdHi'),
                    );
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function unconfirmed(Tenant $tenant, $appointments, ?int $releaseHours = null): void
    {
        try {
            $timezone = $tenant->zone();
            $local = fn (Appointment $a) => Carbon::parse($a->starts_at)->setTimezone($a->branch?->timezone ?: $timezone)->locale('es');
            $warning = $releaseHours !== null ? " · Se liberará {$releaseHours} h antes si sigue sin confirmar" : '';

            foreach ($appointments as $appointment) {
                $userId = $appointment->professional?->user_id;

                if (!$userId) {
                    continue;
                }

                $who = $appointment->customer ? \App\Support\Person::name($appointment->customer) : null;

                self::send(
                    $tenant->id,
                    $userId,
                    'appointment.unconfirmed',
                    'Cita sin confirmar',
                    implode(' · ', array_filter([$who, $appointment->service?->name, $local($appointment)->isoFormat('ddd D [de] MMM, HH:mm')])) . $warning,
                    '/agenda',
                    'appointment',
                    $appointment->id,
                    "confirm-due:{$appointment->id}",
                );
            }

            $admins = self::adminIds($tenant->id);

            foreach ($appointments->groupBy(fn (Appointment $a) => $local($a)->format('Y-m-d')) as $date => $group) {
                $count = $group->count();
                $day = Carbon::parse($date)->locale('es')->isoFormat('dddd D [de] MMMM');

                foreach ($admins as $userId) {
                    self::send(
                        $tenant->id,
                        $userId,
                        'appointment.unconfirmed',
                        $count === 1 ? 'Una cita sigue sin confirmar' : "{$count} citas siguen sin confirmar",
                        ($count === 1 ? 'Es del ' : 'Son del ') . $day . '. Conviene llamar para confirmar.' . $warning,
                        "/appointments?sin_confirmar=1&dia={$date}",
                        null,
                        null,
                        "confirm-due-day:{$date}",
                    );
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function released(Tenant $tenant, Appointment $appointment): void
    {
        try {
            $appointment->loadMissing(['customer', 'service', 'professional', 'branch']);
            $professionalUser = $appointment->professional?->user_id;
            $timezone = $appointment->branch?->timezone ?: ($tenant->zone());
            $when = Carbon::parse($appointment->starts_at)->setTimezone($timezone)->locale('es')->isoFormat('ddd D [de] MMM, HH:mm');
            $who = $appointment->customer ? \App\Support\Person::name($appointment->customer) : null;

            foreach (array_unique(array_filter([$professionalUser, ...self::adminIds($tenant->id)])) as $userId) {
                $parts = [$who, $appointment->service?->name, $when, $userId === $professionalUser ? null : $appointment->professional?->display_name];

                self::send(
                    $tenant->id,
                    $userId,
                    'appointment.released',
                    'Cita liberada por falta de confirmación',
                    implode(' · ', array_filter($parts)) . ' · El horario quedó libre',
                    '/agenda',
                    'appointment',
                    $appointment->id,
                    "confirm-released:{$appointment->id}",
                );
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function waitlistSlotFreed(Tenant $tenant, Appointment $appointment, int $count): void
    {
        try {
            $appointment->loadMissing(['service', 'professional', 'branch']);
            $timezone = $appointment->branch?->timezone ?: ($tenant->zone());
            $when = Carbon::parse($appointment->starts_at)->setTimezone($timezone)->locale('es')->isoFormat('ddd D [de] MMM, HH:mm');
            $people = $count === 1 ? 'Una persona de la lista de espera puede tomarlo' : "{$count} personas de la lista de espera pueden tomarlo";
            $actor = \Illuminate\Support\Facades\Auth::user();
            $actorId = $actor instanceof \App\Models\User ? $actor->id : null;

            foreach (self::adminIds($tenant->id) as $userId) {
                if ($userId === $actorId) {
                    continue;
                }

                self::send(
                    $tenant->id,
                    $userId,
                    'waitlist.slot_freed',
                    'Se liberó un horario',
                    implode(' · ', array_filter([$appointment->service?->name, $when, $appointment->professional?->display_name])) . '. ' . $people . '.',
                    '/waitlist',
                    null,
                    null,
                    "waitlist-freed:{$appointment->id}",
                );
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function walkinAdded(Tenant $tenant, \App\Models\WalkinEntry $entry, ?int $waitMinutes = null): void
    {
        try {
            $entry->loadMissing(['customer', 'service', 'professional']);
            $customerName = trim(($entry->customer?->first_name ?? '') . ' ' . ($entry->customer?->last_name === '-' ? '' : ($entry->customer?->last_name ?? '')));
            $waitLabel = $waitMinutes === null
                ? 'Hoy ya no alcanza'
                : ($waitMinutes <= 0 ? 'Pasa ahora' : "Espera de unos {$waitMinutes} min");
            $origin = $entry->source === 'kiosk' ? 'Se anotó en el kiosko' : 'En la cola sin cita';

            $body = implode(' · ', array_filter([
                "{$entry->ticket} {$customerName}",
                $entry->service?->name,
                $entry->professional ? "Prefiere a {$entry->professional->display_name}" : null,
                $waitLabel,
            ]));

            $recipientIds = User::where('tenant_id', $tenant->id)
                ->where('status', 'active')
                ->get()
                ->filter(fn (User $user) => self::seesWalkin($user, $entry))
                ->pluck('id')
                ->all();

            foreach ($recipientIds as $userId) {
                self::send(
                    $tenant->id,
                    $userId,
                    'walkin.added',
                    "{$origin}: {$entry->ticket}",
                    $body,
                    '/walkin',
                    'walkin_entry',
                    $entry->id,
                    "walkin-added:{$entry->id}:{$userId}",
                );
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private static function seesWalkin(User $user, \App\Models\WalkinEntry $entry): bool
    {
        if (!$user->allows('walkin.view')) {
            return false;
        }

        if (Access::ownBranchLimit($user) !== null && !Access::worksInBranch($user, $entry->branch_id)) {
            return false;
        }

        if (Access::scopeOf($user) !== 'own') {
            return true;
        }

        $own = \App\Models\Professional::where('tenant_id', $user->tenant_id)->where('user_id', $user->id)->value('id');

        return $own && ($entry->professional_id ? $entry->professional_id === $own : Access::worksAt($own, $entry->branch_id));
    }

    public static function staffWith(string $tenantId, string $permission, ?string $branchId, ?string $professionalId = null): array
    {
        $own = $professionalId ? \App\Models\Professional::where('id', $professionalId)->value('user_id') : null;

        return User::where('tenant_id', $tenantId)->where('status', 'active')->get()
            ->filter(function (User $user) use ($permission, $branchId, $own) {
                if (!$user->allows($permission)) {
                    return false;
                }

                if ($branchId && Access::ownBranchLimit($user) !== null && !Access::worksInBranch($user, $branchId)) {
                    return false;
                }

                return Access::scopeOf($user) !== 'own' || ($own && $own === $user->id);
            })
            ->pluck('id')->values()->all();
    }

    public static function quoteAnswered(Tenant $tenant, object $quote, Customer $customer, bool $accepted, ?string $reason): void
    {
        try {
            $name = Person::name($customer);
            $title = $accepted ? "{$name} aceptó el presupuesto {$quote->code}" : "{$name} rechazó el presupuesto {$quote->code}";
            $body = $accepted
                ? ($quote->sale_id ? 'Ya tiene su plan de tratamiento y su venta por cobrar.' : 'Pásalo a cobro para crear su plan de tratamiento.')
                : "Motivo: {$reason}";
            $creator = DB::table('quote_status_history')->where('quote_id', $quote->id)->whereNotNull('actor_user_id')->orderBy('created_at')->value('actor_user_id');
            $ids = array_unique(array_filter([...self::staffWith($tenant->id, 'quotes.edit', $quote->branch_id, $quote->professional_id), $creator]));

            foreach ($ids as $id) {
                self::send($tenant->id, $id, $accepted ? 'quote.accepted' : 'quote.rejected', $title, $body, "/quotes?quote={$quote->id}", 'quote', $quote->id, "quote-answer:{$quote->id}");
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function emergencyAccess(Tenant $tenant, object $record, User $actor, string $reason): void
    {
        try {
            $customer = Customer::find($record->customer_id);
            $title = Person::name($actor) . ' abrió por emergencia una ficha privada';
            $body = 'Ficha de ' . Person::name($customer) . ". Motivo: {$reason}";

            foreach (array_unique(array_filter([$record->created_by, ...self::adminIds($tenant->id)])) as $userId) {
                if ($userId === $actor->id) {
                    continue;
                }

                self::send($tenant->id, $userId, 'record.emergency', $title, $body, '/records', 'care_record', $record->id, 'emergency:' . $record->id . ':' . $actor->id . ':' . now()->format('YmdHi'));
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function packageBought(Tenant $tenant, object $package, object $sale): void
    {
        try {
            $customer = Customer::find($package->customer_id);
            $title = Person::name($customer) . " compró el {$package->name} en línea";
            $body = 'Pagó ' . Currency::format((float) $sale->total, $sale->currency ?? Currency::of($tenant)) . " (venta {$sale->code}). Ya puede reservar sus sesiones.";

            foreach (self::staffWith($tenant->id, 'packages.view', $sale->branch_id) as $id) {
                self::send($tenant->id, $id, 'package.bought', $title, $body, "/packages/{$package->id}", 'package', $package->id, "package-bought:{$package->id}");
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function giftCardBought(Tenant $tenant, object $card, object $sale, ?Customer $buyer): void
    {
        try {
            $title = ($buyer ? Person::name($buyer) : 'Un cliente') . ' compró una gift card en línea';
            $body = 'Pagó ' . Currency::format((float) $sale->total, $sale->currency ?? Currency::of($tenant)) . " (venta {$sale->code}). Es un regalo para {$card->recipient_name}.";

            foreach (self::staffWith($tenant->id, 'loyalty.view', $sale->branch_id) as $id) {
                self::send($tenant->id, $id, 'gift_card.bought', $title, $body, '/loyalty/gift-cards', 'gift_card', $card->id, "gift-bought:{$card->id}");
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function packageAlert(Tenant $tenant, object $package, string $kind, int $left, ?Carbon $expires = null): void
    {
        try {
            $who = Person::name(Customer::find($package->customer_id));
            [$title, $body, $key] = $kind === 'low'
                ? ["A {$who} le queda 1 sesión", "Del {$package->name}. Buen momento para ofrecerle renovarlo.", "package-low:{$package->id}"]
                : ["El paquete de {$who} vence pronto", "El {$package->name} vence el " . $expires?->locale('es')->isoFormat('D [de] MMMM') . ' y aún le quedan ' . Packages::sessions($left) . '.', "package-expiring:{$package->id}:" . $expires?->format('Ymd')];

            foreach (self::staffWith($tenant->id, 'packages.view', $package->branch_id ?? null) as $id) {
                self::send($tenant->id, $id, "package.{$kind}", $title, $body, "/packages/{$package->id}", 'package', $package->id, $key);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function managerIds(string $tenantId, ?string $branchId): array
    {
        if (!$branchId) {
            return [];
        }

        return User::where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->whereHas('roles', fn ($r) => $r->where('slug', 'manager'))
            ->get()
            ->filter(fn (User $user) => in_array($branchId, Access::branchesOf($user), true))
            ->pluck('id')
            ->values()
            ->all();
    }

    public static function lastTypeFor(string $userId, string $entityType, string $entityId): ?string
    {
        return DB::table('user_notifications')->where('user_id', $userId)->where('entity_type', $entityType)->where('entity_id', $entityId)
            ->orderByDesc('created_at')->value('type');
    }

    public static function planChanged(Tenant $tenant, string $plan, bool $reactivated): void
    {
        try {
            foreach (User::where('tenant_id', $tenant->id)->where('status', 'active')->where('is_owner', true)->pluck('id') as $userId) {
                self::send($tenant->id, $userId, 'plan.changed_by_platform', $reactivated ? 'Tu suscripción volvió a estar activa' : 'Cambió tu plan',
                    "La plataforma puso a tu empresa en el plan {$plan}. Revisa qué incluye. Si no lo esperabas, escríbenos.", '/companies#plan', 'tenant', $tenant->id);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function adminIds(string $tenantId): array
    {
        return User::where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->where(fn ($q) => $q->where('is_owner', true)->orWhereHas('roles', fn ($r) => $r->whereIn('slug', ['owner', 'admin'])))
            ->pluck('id')
            ->all();
    }

    public static function send(string $tenantId, string $userId, string $type, string $title, ?string $body, ?string $link, ?string $entityType = null, ?string $entityId = null, ?string $dedupeKey = null): void
    {
        if (!self::wants($tenantId, $userId, $type)) {
            return;
        }

        $inserted = DB::table('user_notifications')->insertOrIgnore([
            'id'          => (string) Str::uuid(),
            'tenant_id'   => $tenantId,
            'user_id'     => $userId,
            'type'        => $type,
            'title'       => $title,
            'body'        => $body ? mb_substr($body, 0, 500) : null,
            'link'        => $link,
            'entity_type' => $entityType,
            'entity_id'   => $entityId,
            'dedupe_key'  => $dedupeKey,
            'created_at'  => now(),
        ]);

        if ($inserted > 0) {
            self::mailOut($tenantId, $userId, $type, $title, $body, $link);
            WebPush::queue($tenantId, $userId, $title, $body, $link, $type);
        }
    }

    public static function platform(string $userId, string $type, string $title, ?string $body, ?string $link, ?string $entityType = null, ?string $entityId = null, ?string $dedupeKey = null): bool
    {
        return Rls::bypass(fn () => DB::table('user_notifications')->insertOrIgnore([
            'id'          => (string) Str::uuid(),
            'tenant_id'   => null,
            'user_id'     => $userId,
            'type'        => $type,
            'title'       => mb_substr($title, 0, 190),
            'body'        => $body ? mb_substr($body, 0, 500) : null,
            'link'        => $link,
            'entity_type' => $entityType,
            'entity_id'   => $entityId,
            'dedupe_key'  => $dedupeKey,
            'created_at'  => now(),
        ])) > 0;
    }
}
