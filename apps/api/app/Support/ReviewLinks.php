<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReviewLinks
{
    public const DAYS = 60;

    public const ANSWER = 'Si te atendiste aquí hace poco, te enviamos el enlace.';

    public static function send(Tenant $tenant, string $contact): bool
    {
        $customers = self::customers($tenant, $contact);
        $visit = $customers === [] ? null : DB::table('appointments as a')->leftJoin('surveys as s', 's.appointment_id', '=', 'a.id')
            ->where('a.tenant_id', $tenant->id)->whereIn('a.customer_id', $customers)->where('a.status', AppointmentFlow::COMPLETED)
            ->where('a.starts_at', '>=', now()->subDays(self::DAYS)->toIso8601String())
            ->where(fn ($q) => $q->whereNull('s.id')->orWhere('s.status', '<>', 'answered'))
            ->orderByDesc('a.starts_at')->first(['a.id', 'a.customer_id', 'a.professional_id', 'a.service_id', 'a.branch_id']);

        if (!$visit) {
            return false;
        }

        $survey = self::survey($tenant, $visit);
        $message = Messaging::queue($tenant, 'survey', Customer::find($visit->customer_id), [
            'Servicio'    => (string) DB::table('services')->where('id', $visit->service_id)->value('name'),
            'Profesional' => (string) DB::table('professionals')->where('id', $visit->professional_id)->value('display_name'),
            'Encuesta'    => Surveys::url($survey->token),
        ], [
            'branch_id'   => $visit->branch_id,
            'entity_type' => 'survey',
            'entity_id'   => $survey->id,
            'dedupe_key'  => "survey-ask:{$survey->id}:" . now($tenant->zone())->toDateString(),
            'force'       => true,
        ]);

        if (!$message || ($message->status ?? null) === 'not_sent') {
            return false;
        }

        DB::table('surveys')->where('id', $survey->id)->update(['status' => 'sent', 'sent_at' => now(), 'message_id' => $message->id, 'skip_reason' => null, 'updated_at' => now()]);

        return true;
    }

    private static function customers(Tenant $tenant, string $contact): array
    {
        $contact = trim($contact);
        $query = DB::table('customers')->where('tenant_id', $tenant->id)->whereNull('deleted_at');

        if (filter_var($contact, FILTER_VALIDATE_EMAIL)) {
            return $query->whereRaw('lower(trim(email)) = ?', [mb_strtolower($contact)])->pluck('id')->all();
        }

        $digits = PublicBooking::digits($contact);

        return strlen($digits) < 6 ? [] : $query->whereNotNull('phone')->whereRaw("right(regexp_replace(phone, '\\D', '', 'g'), 9) = ?", [substr($digits, -9)])->pluck('id')->all();
    }

    private static function survey(Tenant $tenant, object $visit): object
    {
        $expires = now()->addDays(Surveys::config($tenant)['valid_days']);
        DB::table('surveys')->insertOrIgnore([
            'id'              => (string) Str::uuid(),
            'tenant_id'       => $tenant->id,
            'appointment_id'  => $visit->id,
            'customer_id'     => $visit->customer_id,
            'professional_id' => $visit->professional_id,
            'service_id'      => $visit->service_id,
            'branch_id'       => $visit->branch_id,
            'token'           => Str::random(40),
            'status'          => 'scheduled',
            'send_at'         => now(),
            'expires_at'      => $expires,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);
        DB::table('surveys')->where('appointment_id', $visit->id)->where('status', '<>', 'answered')
            ->update(['expires_at' => $expires, 'status' => DB::raw("case when status in ('expired', 'skipped') then 'scheduled' else status end"), 'updated_at' => now()]);

        return DB::table('surveys')->where('appointment_id', $visit->id)->first(['id', 'token']);
    }
}
