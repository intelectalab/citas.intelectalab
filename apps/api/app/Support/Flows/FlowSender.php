<?php

namespace App\Support\Flows;

use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Tenant;
use App\Support\Campaigns;
use App\Support\Currency;
use App\Support\MessageCharges;
use App\Support\Messaging;
use App\Support\PaymentLinks;
use App\Support\Promotions;
use App\Support\RichText;
use App\Support\Surveys;
use App\Support\WhatsApp;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FlowSender
{
    public const NOTICE_KIND = 'automation_notice';

    public static function permitted(string $customerId, string $channel): bool
    {
        foreach (Campaigns::channelsOf($channel) as $one) {
            if (Promotions::allowed($customerId, $one)) {
                return true;
            }
        }

        return false;
    }

    public static function skip(Tenant $tenant, object $rule, object $run, int $index, string $reason, bool $notice): void
    {
        DB::table('automation_logs')->insertOrIgnore(self::row($tenant, $rule, $run, $index, $notice) + [
            'id' => (string) Str::uuid(), 'result' => 'skipped', 'reason' => mb_substr($reason, 0, 255),
        ]);
    }

    private static function row(Tenant $tenant, object $rule, object $run, int $index, bool $notice): array
    {
        return [
            'tenant_id'          => $tenant->id,
            'automation_rule_id' => $rule->id,
            'customer_id'        => $run->customer_id,
            'appointment_id'     => $run->appointment_id,
            'run_id'             => $run->id,
            'step'               => $index,
            'is_notice'          => $notice,
            'created_at'         => now(),
        ];
    }

    public static function deliver(Tenant $tenant, object $rule, object $run, array $step, int $index): ?object
    {
        $notice = $step['purpose'] === 'notice';
        $logId = (string) Str::uuid();

        $registered = DB::table('automation_logs')->insertOrIgnore(self::row($tenant, $rule, $run, $index, $notice) + ['id' => $logId, 'result' => 'sent']);

        if (!$registered) {
            return null;
        }

        $customer = Customer::where('tenant_id', $tenant->id)->find($run->customer_id);

        if (!$customer) {
            DB::table('automation_logs')->where('id', $logId)->update(['result' => 'skipped', 'reason' => 'El cliente ya no existe.']);

            return null;
        }

        [$message, $why] = self::send($tenant, $customer, $step, self::vars($tenant, $customer, $step, $run), [
            'log_id' => $logId, 'rule_id' => $rule->id, 'name' => $rule->name, 'kind' => $notice ? self::NOTICE_KIND : 'automation',
        ]);

        [$result, $reason] = match (true) {
            !$message                                       => ['skipped', $why ?? 'No se pudo preparar el mensaje.'],
            $message->error === MessageCharges::NO_BALANCE  => ['skipped', MessageCharges::NO_BALANCE],
            $message->status === 'not_sent'                 => ['failed', (string) $message->error],
            default                                         => ['sent', null],
        };

        DB::table('automation_logs')->where('id', $logId)->update(['message_id' => $message->id ?? null, 'result' => $result, 'reason' => $reason !== null ? mb_substr($reason, 0, 255) : null]);

        if ($result === 'sent' && !empty($run->context['waitlist_entry_id'])) {
            DB::table('waitlist_entries')->where('id', $run->context['waitlist_entry_id'])->where('status', 'waiting')->update(['status' => 'notified', 'notified_at' => now(), 'updated_at' => now()]);
        }

        return $message;
    }

    public static function send(Tenant $tenant, ?Customer $customer, array $step, array $vars, array $meta): array
    {
        $promo = $step['purpose'] === 'promo';
        $test = !empty($meta['test']);
        $logId = $meta['log_id'];
        $coupon = $step['coupon_id'] ? DB::table('coupons')->where('id', $step['coupon_id'])->first() : null;
        $body = RichText::fill((string) $step['body'], $vars);

        if ($coupon && !str_contains((string) $step['body'], '[Cupón]')) {
            $body = RichText::append($body, "Usa el cupón {$coupon->code}" . ($coupon->description ? " ({$coupon->description})" : '') . ' en tu próxima visita.');
        }

        if ($promo && !$test) {
            $body = Campaigns::trackLinks($body, $logId);
            $body = RichText::append($body, "—\nSi no quieres recibir más promociones de {$vars['Empresa']}, entra aquí: " . Campaigns::unsubscribeUrl($logId));
            $body = Campaigns::openPixel($body, $logId);
        }

        $data = [
            'kind'               => $meta['kind'],
            'customer'           => $customer,
            'to'                 => $meta['to_email'] ?? null,
            'subject'            => Messaging::render((string) $step['subject'], $vars) ?: $meta['name'],
            'body'               => $body,
            'entity_type'        => $test ? null : 'automation',
            'entity_id'          => $test ? null : $meta['rule_id'],
            'automation_rule_id' => $test ? null : $meta['rule_id'],
            'dedupe_key'         => $test ? null : "flow:{$logId}",
            'user'               => $meta['user'] ?? null,
        ];
        $why = null;

        if ($step['channel'] !== 'email') {
            $template = $step['template'] ?? null;
            $why = match (true) {
                !$template => 'Este paso no tiene su plantilla de WhatsApp aprobada por Meta.',
                $test      => WhatsApp::connected($tenant->id) ? (WhatsApp::phone($meta['to_phone'] ?? null) === '' ? 'Tu cuenta no tiene un celular.' : null) : 'Tu empresa aún no conecta WhatsApp.',
                default    => WhatsApp::blocker($tenant, $customer, $meta['kind'], $promo, $template),
            };

            if ($why === null) {
                $values = $vars + ['Baja' => Campaigns::unsubscribeUrl($logId)];
                $params = collect($template['params'])->mapWithKeys(fn ($key, $i) => [(string) ($i + 1) => (string) ($values[$key] ?? '')])->all();

                return [WhatsApp::store($tenant, [
                    'to'       => $meta['to_phone'] ?? null,
                    'body'     => 'Plantilla de WhatsApp «' . $template['name'] . '»' . ($params ? ': ' . implode(' · ', array_filter($params, fn ($v) => $v !== '')) : ''),
                    'vars'     => $params,
                    'template' => ['name' => $template['name'], 'language' => $template['language']],
                    'fallback' => false,
                ] + $data), null];
            }
        }

        if ($step['channel'] === 'whatsapp') {
            return [null, $why];
        }

        if ($promo && !$test && !Promotions::allowed($customer?->id, 'email')) {
            return [null, $why ?? Promotions::NO_CONSENT['email']];
        }

        return [Messaging::store($tenant, $data), $why];
    }

    public static function vars(Tenant $tenant, Customer $customer, array $step, ?object $run = null): array
    {
        $coupon = $step['coupon_id'] ? DB::table('coupons')->where('id', $step['coupon_id'])->value('code') : null;
        $vars = [
            'Nombre'   => $customer->first_name,
            'Apellido' => (string) $customer->last_name,
            'Empresa'  => Messaging::companyName($tenant),
            'Cupón'    => (string) $coupon,
            'Portal'   => Messaging::portalUrl(),
        ];

        if (!$run) {
            return $vars;
        }

        $appointment = $run->appointment_id ? Appointment::where('tenant_id', $tenant->id)->find($run->appointment_id) : null;

        if ($appointment) {
            $about = Messaging::appointmentVars($tenant, $appointment);
            $vars += str_starts_with($run->event_key, 'slot:') ? array_intersect_key($about, array_flip(FlowSteps::SLOT_VARS)) : $about;

            if (str_contains(json_encode($step, JSON_UNESCAPED_UNICODE), 'Encuesta') && $appointment->status->value === \App\Support\AppointmentFlow::COMPLETED) {
                $vars['Encuesta'] = self::survey($tenant, $appointment);
            }
        }

        if ($linkId = $run->context['payment_link_id'] ?? null) {
            $link = DB::table('payment_links as p')->leftJoin('services as s', 's.id', '=', 'p.service_id')->where('p.id', $linkId)->first(['p.*', 's.name as service']);
            $vars += $link ? ['Servicio' => (string) $link->service, 'Monto' => Currency::format((float) $link->amount, $link->currency), 'Link' => PaymentLinks::url($link->token)] : [];
        }

        if ($recallId = $run->context['recall_id'] ?? null) {
            $recall = DB::table('recalls')->where('id', $recallId)->first();
            $vars += $recall ? ['Control' => $recall->label ?: 'control', 'Fecha' => Messaging::longDate(Carbon::parse($recall->due_date, $tenant->zone()))] : [];
        }

        return $vars;
    }

    private static function survey(Tenant $tenant, Appointment $appointment): string
    {
        $days = Surveys::config($tenant)['valid_days'];

        DB::table('surveys')->insertOrIgnore([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'appointment_id' => $appointment->id, 'customer_id' => $appointment->customer_id,
            'professional_id' => $appointment->professional_id, 'service_id' => $appointment->service_id, 'branch_id' => $appointment->branch_id,
            'token' => Str::random(40), 'status' => 'sent', 'send_at' => now(), 'sent_at' => now(), 'expires_at' => now()->addDays($days), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('surveys')->where('appointment_id', $appointment->id)->where('status', 'scheduled')
            ->update(['status' => 'sent', 'sent_at' => now(), 'expires_at' => now()->addDays($days), 'updated_at' => now()]);

        return Surveys::url((string) DB::table('surveys')->where('appointment_id', $appointment->id)->value('token'));
    }
}
