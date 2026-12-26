<?php

namespace App\Http\Controllers\Api;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Tenant;
use App\Support\AppointmentEvents;
use App\Support\AppointmentFlow;
use App\Support\AppointmentScheduler;
use App\Support\Messaging;
use App\Support\Person;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AppointmentDelayController extends AppointmentController
{
    private const WAITING = [AppointmentFlow::PENDING, AppointmentFlow::CONFIRMED, AppointmentFlow::CHECKED_IN];

    public function preview(Request $request, string $appointment)
    {
        $tenant = $this->tenant($request);
        $minutes = (int) ($request->validate(['minutes' => 'nullable|integer|min:1|max:240'])['minutes'] ?? 15);
        $current = $this->find($request, $appointment);

        if ($error = $this->notRunning($tenant, $current)) {
            return $error;
        }

        return response()->json($this->summary($tenant, $current, $minutes, $this->plan($tenant, $current, $minutes)));
    }

    public function notify(Request $request, string $appointment)
    {
        $tenant = $this->tenant($request);
        $user = $request->user();
        $validated = $request->validate([
            'minutes' => 'required|integer|min:1|max:240',
            'move'    => 'boolean',
        ]);
        $minutes = (int) $validated['minutes'];
        $move = (bool) ($validated['move'] ?? false);

        return DB::transaction(function () use ($request, $tenant, $user, $appointment, $minutes, $move) {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['appointments:' . $tenant->id]);

            $current = $this->find($request, $appointment);

            if ($error = $this->notRunning($tenant, $current)) {
                return $error;
            }

            $plan = $this->plan($tenant, $current, $minutes);

            if (!$plan) {
                return response()->json($this->summary($tenant, $current, $minutes, []) + [
                    'message' => 'Con ese tiempo la siguiente cita no se retrasa. No hace falta avisar.',
                ]);
            }

            $timezone = $this->zone($tenant, $current);
            $notified = 0;
            $moved = 0;
            $arrived = 0;

            foreach ($plan as &$item) {
                $next = $item['appointment'];
                $at = $item['new_start']->copy()->setTimezone($timezone)->format('H:i');

                if ($move) {
                    $next->update(['starts_at' => $item['new_start'], 'ends_at' => $item['new_end']]);
                    AppointmentEvents::record($next, $next->status, $next->status, $user, "Se corrió {$item['delay']} min porque la atención anterior se alargó", ['messaging', 'notify']);
                    $moved++;
                }

                $item['notified'] = false;
                $arrived += $next->status === AppointmentStatus::CheckedIn ? 1 : 0;

                if ($next->status !== AppointmentStatus::CheckedIn && $next->customer) {
                    $detail = ($move ? "a las {$at}" : "cerca de las {$at}") . ', unos ' . $item['delay'] . ' minutos después de lo previsto';
                    $message = Messaging::queue($tenant, 'appointment_delayed', $next->customer, ['Detalle' => $detail] + Messaging::appointmentVars($tenant, $next), [
                        'force'       => true,
                        'user'        => $user,
                        'branch_id'   => $next->branch_id,
                        'entity_type' => 'appointment',
                        'entity_id'   => $next->id,
                        'dedupe_key'  => "late:{$next->id}:" . $item['new_start']->timestamp,
                    ]);
                    $item['notified'] = $message !== null && ($message->status ?? '') !== 'not_sent';
                    $notified += $item['notified'] ? 1 : 0;
                }
            }
            unset($item);

            $this->auditAppointment($request, 'appointment.running_late', $current, [
                'late_minutes'  => $minutes,
                'late_moved'    => $moved,
                'late_notified' => $notified,
            ]);

            $parts = [];
            if ($moved) {
                $parts[] = $moved === 1 ? 'Se corrió 1 cita' : "Se corrieron {$moved} citas";
            }
            $waiting = count($plan) - $arrived;
            $parts[] = match (true) {
                $waiting === 0  => ($arrived === 1 ? 'no se mandó mensaje porque ya llegó' : 'no se mandó mensaje porque ya llegaron'),
                $notified === 0 => 'no se pudo avisar a nadie por mensaje (revisa sus datos de contacto o el correo de la empresa)',
                $notified === 1 => 'se avisó a 1 cliente',
                default         => "se avisó a {$notified} clientes",
            };

            return response()->json($this->summary($tenant, $current, $minutes, $plan) + [
                'message' => ucfirst(implode(' y ', $parts)) . '.',
            ]);
        });
    }

    private function notRunning(Tenant $tenant, Appointment $current)
    {
        if ($current->status === AppointmentStatus::InProgress) {
            return null;
        }

        return response()->json([
            'message' => 'Solo se avisa al siguiente mientras la cita está «' . AppointmentFlow::name($tenant, AppointmentFlow::IN_PROGRESS) . '».',
            'code'    => 'INVALID_STATE',
        ], 422);
    }

    private function zone(Tenant $tenant, Appointment $appointment): string
    {
        return AppointmentScheduler::timezone($appointment->branch instanceof Branch ? $appointment->branch : new Branch(), $tenant);
    }

    private function plan(Tenant $tenant, Appointment $current, int $minutes): array
    {
        $timezone = $this->zone($tenant, $current);
        $dayEnd = $current->starts_at->copy()->setTimezone($timezone)->endOfDay();
        $cursor = $this->roundUp(now()->addMinutes($minutes));

        $following = Appointment::where('tenant_id', $current->tenant_id)
            ->where('professional_id', $current->professional_id)
            ->where('id', '!=', $current->id)
            ->whereIn('status', self::WAITING)
            ->where('starts_at', '>=', $current->starts_at)
            ->where('starts_at', '<=', $dayEnd)
            ->with(['customer', 'dependent', 'service', 'professional', 'branch'])
            ->orderBy('starts_at')
            ->get();

        $plan = [];

        foreach ($following as $next) {
            if ($current->rest_starts_at && $current->rest_ends_at
                && $next->starts_at->gte($current->rest_starts_at) && $next->ends_at->lte($current->rest_ends_at)) {
                continue;
            }

            if ($next->starts_at->gte($cursor)) {
                break;
            }

            $length = (int) $next->starts_at->diffInMinutes($next->ends_at);
            $start = $cursor->copy();
            $plan[] = [
                'appointment' => $next,
                'old_start'   => $next->starts_at->copy(),
                'delay'       => (int) $next->starts_at->diffInMinutes($start),
                'new_start'   => $start,
                'new_end'     => $start->copy()->addMinutes($length),
            ];
            $cursor = $start->copy()->addMinutes($length);
        }

        return $plan;
    }

    private function roundUp(Carbon $moment): Carbon
    {
        $moment = $moment->copy()->startOfMinute();
        $extra = (5 - $moment->minute % 5) % 5;

        return $moment->addMinutes($extra);
    }

    private function summary(Tenant $tenant, Appointment $current, int $minutes, array $plan): array
    {
        $timezone = $this->zone($tenant, $current);
        $local = fn (\Carbon\CarbonInterface $date) => $date->copy()->setTimezone($timezone)->format('Y-m-d\TH:i');
        $expected = $this->roundUp(now()->addMinutes($minutes));

        return [
            'minutes'      => $minutes,
            'expected_end' => $local($expected),
            'planned_end'  => $local($current->ends_at),
            'affected'     => array_map(fn (array $item) => [
                'id'            => $item['appointment']->id,
                'code'          => $item['appointment']->code,
                'customer'      => Person::name($item['appointment']->customer),
                'status'        => $item['appointment']->status,
                'here'          => $item['appointment']->status === AppointmentStatus::CheckedIn,
                'starts_at'     => $local($item['old_start']),
                'new_starts_at' => $local($item['new_start']),
                'delay_minutes' => $item['delay'],
                'notified'      => $item['notified'] ?? null,
            ], $plan),
        ];
    }
}
