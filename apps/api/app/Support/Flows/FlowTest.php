<?php

namespace App\Support\Flows;

use App\Jobs\TestAutomationJob;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Messaging;
use App\Support\Queues;
use App\Support\Rls;
use App\Support\WhatsApp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FlowTest
{
    public const WAIT_SECONDS = 5;

    private const SAMPLE = [
        'Servicio' => 'Servicio de ejemplo', 'Fecha' => 'lunes 5 de enero', 'Hora' => '10:00 a. m.', 'Profesional' => 'Tu equipo', 'Sede' => 'Tu sede', 'Código' => 'CITA-0000',
        'Monto' => 'S/ 20.00', 'Control' => 'control', 'Sesiones' => '1',
    ];

    public static function blocker(Tenant $tenant, User $user, array $steps): ?string
    {
        $sends = array_filter($steps, fn ($s) => $s['type'] === 'send');

        if (!$sends) {
            return 'Agrega al menos un mensaje para probarla contigo.';
        }

        foreach ($sends as $step) {
            if ($step['channel'] === 'whatsapp' && WhatsApp::phone($user->phone) === '') {
                return 'Agrega tu celular en Mi cuenta para recibir la prueba por WhatsApp.';
            }
        }

        return FlowSteps::blocker($tenant, $steps)['message'] ?? null;
    }

    public static function start(Tenant $tenant, User $user, object $rule, array $steps): void
    {
        $args = [$tenant->id, $user->id, $rule->id, $steps];
        Queues::run(new TestAutomationJob(...$args), function () use ($args) {
            for ($next = 0; $next !== null;) {
                $next = self::step($args[0], $args[1], $args[2], $args[3], $next);

                if ($next !== null && !app()->runningUnitTests()) {
                    sleep(self::WAIT_SECONDS);
                }
            }
        }, $tenant->id);
    }

    public static function step(string $tenantId, string $userId, string $ruleId, array $steps, int $from): ?int
    {
        return Rls::asTenant($tenantId, function () use ($tenantId, $userId, $ruleId, $steps, $from) {
            $tenant = Tenant::with('settings')->find($tenantId);
            $user = User::where('tenant_id', $tenantId)->where('status', 'active')->find($userId);
            $rule = DB::table('automation_rules')->where('tenant_id', $tenantId)->where('id', $ruleId)->first();

            if (!$tenant || !$user || !$rule) {
                return null;
            }

            for ($i = $from; $i < count($steps); $i++) {
                if ($steps[$i]['type'] === 'wait') {
                    return $i + 1;
                }

                if ($steps[$i]['type'] === 'send') {
                    self::send($tenant, $user, $rule, $steps[$i]);
                }
            }

            return null;
        });
    }

    private static function send(Tenant $tenant, User $user, object $rule, array $step): void
    {
        $portal = Messaging::portalUrl();
        $coupon = $step['coupon_id'] ? DB::table('coupons')->where('id', $step['coupon_id'])->value('code') : null;
        $vars = [
            'Nombre' => $user->first_name, 'Apellido' => (string) $user->last_name, 'Empresa' => Messaging::companyName($tenant), 'Cupón' => (string) $coupon,
            'Portal' => $portal, 'Enlace' => $portal, 'Encuesta' => $portal, 'Link' => $portal,
        ] + self::SAMPLE;
        [$message] = FlowSender::send($tenant, null, ['subject' => 'Prueba: ' . $step['subject']] + $step, $vars, [
            'log_id' => (string) Str::uuid(), 'rule_id' => $rule->id, 'name' => $rule->name, 'kind' => 'test', 'test' => true,
            'to_email' => $user->email, 'to_phone' => $user->phone, 'user' => $user,
        ]);

        if ($message && in_array($message->status, ['queued'], true)) {
            Messaging::process($tenant->id, 10);
        }
    }
}
