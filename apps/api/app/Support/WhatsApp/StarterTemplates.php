<?php

namespace App\Support\WhatsApp;

use App\Models\Tenant;
use App\Models\User;
use App\Support\Automations;
use App\Support\Messaging;
use App\Support\WhatsApp;
use App\Support\WhatsAppTemplates;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StarterTemplates
{
    public const LANGUAGE = 'es';

    public const DEFINITIONS = [
        'reminder' => [
            'label' => 'Recordatorio de cita', 'when' => 'Antes de cada cita.', 'category' => 'UTILITY', 'name' => 'recordatorio_de_cita',
            'notice' => 'reminder', 'tokens' => ['Nombre', 'Paciente', 'Servicio', 'Fecha', 'Hora', 'Profesional', 'Sede', 'Código', 'Enlace', 'Empresa'],
        ],
        'confirmation' => [
            'label' => 'Confirmación de reserva', 'when' => 'Al agendar una cita.', 'category' => 'UTILITY', 'name' => 'confirmacion_de_cita',
            'notice' => 'booking_confirmation', 'tokens' => ['Nombre', 'Paciente', 'Servicio', 'Fecha', 'Hora', 'Profesional', 'Sede', 'Código', 'Enlace', 'Empresa'],
        ],
        'survey' => [
            'label' => 'Pedir comentario', 'when' => 'Después de atenderse, si enciendes las encuestas.', 'category' => 'UTILITY', 'name' => 'pedir_comentario',
            'notice' => 'survey', 'tokens' => ['Nombre', 'Servicio', 'Profesional', 'Encuesta', 'Empresa'],
        ],
        'waitlist' => [
            'label' => 'Turno liberado', 'when' => 'Cuando se libera un horario que le sirve a alguien en espera.', 'category' => 'UTILITY', 'name' => 'turno_liberado',
            'notice' => 'waitlist_slot', 'tokens' => ['Nombre', 'Servicio', 'Fecha', 'Hora', 'Sede', 'Empresa'],
        ],
        'inactive' => [
            'label' => 'Te extrañamos', 'when' => 'Cuando alguien deja de venir, si enciendes esa automatización.', 'category' => 'MARKETING', 'name' => 'te_extranamos',
            'rule' => 'inactive', 'tokens' => ['Nombre', 'Portal', 'Empresa'],
        ],
        'birthday' => [
            'label' => 'Cumpleaños', 'when' => 'El día de su cumpleaños, si enciendes esa automatización.', 'category' => 'MARKETING', 'name' => 'feliz_cumpleanos',
            'rule' => 'birthday', 'tokens' => ['Nombre', 'Portal', 'Empresa'],
        ],
    ];

    public const FOR_RECIPES = [
        'reminder_second' => ['label' => 'Segundo recordatorio', 'when' => 'Dentro de su automatización.', 'category' => 'UTILITY', 'name' => 'segundo_recordatorio', 'tokens' => ['Nombre', 'Paciente', 'Fecha', 'Hora', 'Enlace', 'Empresa']],
        'no_show' => ['label' => 'No pudo venir', 'when' => 'Dentro de su automatización.', 'category' => 'UTILITY', 'name' => 'no_pudiste_venir', 'tokens' => ['Nombre', 'Paciente', 'Fecha', 'Portal', 'Empresa']],
        'inactive_coupon' => ['label' => 'Te extrañamos, con cupón', 'when' => 'Dentro de su automatización.', 'category' => 'MARKETING', 'name' => 'te_extranamos_cupon', 'tokens' => ['Nombre', 'Cupón', 'Portal', 'Empresa']],
        'recall' => ['label' => 'Próximo control', 'when' => 'Dentro de su automatización.', 'category' => 'UTILITY', 'name' => 'proximo_control', 'tokens' => ['Nombre', 'Control', 'Fecha', 'Portal', 'Empresa']],
        'first_thanks' => ['label' => 'Gracias por tu primera visita', 'when' => 'Dentro de su automatización.', 'category' => 'MARKETING', 'name' => 'gracias_primera_visita', 'tokens' => ['Nombre', 'Portal', 'Empresa']],
        'first_return' => ['label' => 'Invitación a volver', 'when' => 'Dentro de su automatización.', 'category' => 'MARKETING', 'name' => 'vuelve_pronto', 'tokens' => ['Nombre', 'Portal', 'Empresa']],
        'birthday_soon' => ['label' => 'Se acerca tu cumpleaños', 'when' => 'Dentro de su automatización.', 'category' => 'MARKETING', 'name' => 'se_acerca_tu_cumpleanos', 'tokens' => ['Nombre', 'Portal', 'Empresa']],
        'birthday_after' => ['label' => 'Recuerdo de cumpleaños', 'when' => 'Dentro de su automatización.', 'category' => 'MARKETING', 'name' => 'recuerdo_de_cumpleanos', 'tokens' => ['Nombre', 'Portal', 'Empresa']],
        'visits_gift' => ['label' => 'Premio por tus visitas', 'when' => 'Dentro de su automatización.', 'category' => 'MARKETING', 'name' => 'premio_por_tus_visitas', 'tokens' => ['Nombre', 'Cupón', 'Portal', 'Empresa']],
        'package_low' => ['label' => 'Paquete por acabarse', 'when' => 'Dentro de su automatización.', 'category' => 'UTILITY', 'name' => 'paquete_por_acabarse', 'tokens' => ['Nombre', 'Portal', 'Empresa']],
        'deposit' => ['label' => 'Adelanto sin pagar', 'when' => 'Dentro de su automatización.', 'category' => 'UTILITY', 'name' => 'adelanto_sin_pagar', 'tokens' => ['Nombre', 'Servicio', 'Monto', 'Link', 'Empresa']],
    ];

    private const TOKEN_LABELS = [
        'Nombre' => 'Nombre de tu cliente', 'Paciente' => 'A quién se atiende', 'Servicio' => 'Servicio', 'Fecha' => 'Fecha', 'Hora' => 'Hora', 'Profesional' => 'Quién atiende', 'Sede' => 'Sede',
        'Código' => 'Código de la cita', 'Enlace' => 'Enlace para confirmar o cancelar', 'Encuesta' => 'Enlace para dejar un comentario', 'Portal' => 'Enlace a tu portal', 'Empresa' => 'Nombre de tu negocio',
        'Cupón' => 'Código del cupón', 'Control' => 'Nombre del control', 'Monto' => 'Monto del adelanto', 'Link' => 'Enlace para pagar',
    ];

    public const STOP = 'Si ya no quieres recibir promociones, responde BAJA.';

    private const DEFAULT_RUBRO = ['visit' => 'cita', 'service' => 'Servicio de prueba', 'companion' => null, 'private' => false, 'back' => 'Hace un tiempo que no te vemos en [Empresa] y nos gustaría atenderte otra vez.', 'gift' => 'Te esperamos en tu próxima visita.'];

    private const RUBROS = [
        'salon'        => ['service' => 'Corte y peinado', 'back' => 'Hace un tiempo que no te vemos en [Empresa]. ¿Le damos un cambio a tu cabello?', 'gift' => 'Ven a consentirte cuando quieras.'],
        'barber'       => ['service' => 'Corte y barba', 'back' => 'Ya te toca un corte. En [Empresa] tenemos horarios para ti.', 'gift' => 'Te esperamos para dejarte listo para celebrar.'],
        'nails'        => ['service' => 'Manicure semipermanente', 'back' => 'Hace un tiempo que no te vemos en [Empresa]. ¿Renovamos tus uñas?', 'gift' => 'Ven a consentirte cuando quieras.'],
        'aesthetics'   => ['service' => 'Limpieza facial', 'private' => true, 'back' => 'Hace un tiempo que no te vemos en [Empresa]. Cuando quieras, retomamos tu cuidado.', 'gift' => 'Date un momento para ti cuando quieras.'],
        'tattoo'       => ['visit' => 'sesión', 'service' => 'Tatuaje pequeño', 'back' => 'Hace un tiempo que no pasas por [Empresa]. Si tienes una idea nueva, cuéntanosla.', 'gift' => 'Si tienes una idea nueva, nos encantará verla.'],
        'dental'       => ['service' => 'Limpieza dental', 'private' => true, 'back' => 'Hace un tiempo que no vienes a [Empresa]. Un control a tiempo evita molestias.', 'gift' => 'Te deseamos una gran sonrisa todo el año.'],
        'medical'      => ['service' => 'Consulta médica', 'private' => true, 'back' => 'Hace un tiempo que no vienes a [Empresa]. Si necesitas un control, tenemos horarios.', 'gift' => 'Te deseamos mucha salud este año.'],
        'podiatry'     => ['service' => 'Quiropodia', 'private' => true, 'back' => 'Hace un tiempo que no vienes a [Empresa]. Si te toca tu control, tenemos horarios.', 'gift' => 'Te deseamos mucha salud este año.'],
        'nutrition'    => ['service' => 'Control de nutrición', 'private' => true, 'back' => 'Hace un tiempo que no vienes a [Empresa]. Cuando quieras, retomamos tu plan.', 'gift' => 'Te deseamos mucha salud este año.'],
        'physio'       => ['visit' => 'sesión', 'service' => 'Terapia física', 'private' => true, 'back' => 'Hace un tiempo que no vienes a [Empresa]. Si quieres retomar tus sesiones, tenemos horarios.', 'gift' => 'Te deseamos mucha salud este año.'],
        'psychology'   => ['visit' => 'sesión', 'service' => 'Sesión individual', 'private' => true, 'back' => 'Si quieres retomar tus sesiones en [Empresa], tenemos horarios para ti.', 'gift' => 'Te deseamos un día tranquilo y en buena compañía.'],
        'kids_therapy' => ['visit' => 'sesión', 'service' => 'Terapia de lenguaje', 'companion' => 'Mateo', 'private' => true, 'back' => 'Hace un tiempo que no nos visitan en [Empresa]. Si quieren retomar las sesiones, tenemos horarios.', 'gift' => 'Te deseamos un lindo día en familia.'],
        'fitness'      => ['visit' => 'clase', 'service' => 'Pilates', 'back' => 'Hace un tiempo que no entrenas con nosotros en [Empresa]. Retoma a tu ritmo, te esperamos.', 'gift' => 'Te esperamos para celebrarlo en movimiento.'],
        'vet'          => ['service' => 'Consulta veterinaria', 'companion' => 'Luna', 'pet' => true, 'back' => 'Hace un tiempo que no vemos a tu mascota en [Empresa]. Puede tocarle un control o una vacuna.', 'gift' => 'Un saludo también para tu mascota.'],
        'grooming'     => ['service' => 'Baño y corte', 'companion' => 'Luna', 'pet' => true, 'back' => 'Hace un tiempo que no vemos a tu mascota en [Empresa]. ¿Le toca un baño?', 'gift' => 'Un saludo también para tu mascota.'],
        'dog_training' => ['visit' => 'clase', 'service' => 'Obediencia básica', 'companion' => 'Luna', 'pet' => true, 'back' => 'Hace un tiempo que no entrenamos con tu perro en [Empresa]. Podemos retomar cuando quieras.', 'gift' => 'Un saludo también para tu perro.'],
    ];

    public static function rubro(Tenant $tenant): array
    {
        $slug = (string) DB::table('business_types')->where('id', $tenant->business_type_id)->value('slug');

        return (self::RUBROS[$slug] ?? []) + self::DEFAULT_RUBRO + ['pet' => false];
    }

    public static function body(Tenant $tenant, string $key): string
    {
        $rubro = self::rubro($tenant);
        $words = $tenant->vocabulary();
        $visit = $rubro['visit'];
        $pro = mb_strtolower((string) $words['pro']);
        $whose = $rubro['companion'] ? "la {$visit} de [Paciente]" : "tu {$visit}";
        $service = $rubro['private'] ? '' : ' de [Servicio]';
        $what = $rubro['companion'] ? $whose : $whose . $service;

        return match ($key) {
            'reminder'     => "Hola, [Nombre]. Te recordamos {$what} el [Fecha] a las [Hora] en [Empresa]. Confirma o cancela aquí: [Enlace] Si tienes una duda, responde a este mensaje.",
            'confirmation' => 'Hola, [Nombre]. ' . ($rubro['companion'] ? "La {$visit} de [Paciente]" : "Tu {$visit}") . " en [Empresa] quedó agendada para el [Fecha] a las [Hora]. " . ($words['pro_gender'] === 'f' ? 'La' : 'El') . " {$pro} será [Profesional]. Puedes ver los detalles o cancelarla aquí: [Enlace] Te esperamos.",
            'survey'       => 'Hola, [Nombre]. Gracias por ' . match (true) {
                $rubro['pet']                 => 'traer a tu mascota a [Empresa]',
                (bool) $rubro['companion']    => 'confiar en [Empresa]',
                default                       => "venir a tu {$visit} en [Empresa]",
            } . '. ¿Nos cuentas cómo te fue? Es una sola pregunta: [Encuesta] Tu opinión nos ayuda a mejorar.',
            'waitlist'     => 'Hola, [Nombre]. Se liberó un horario' . ($rubro['private'] ? '' : ' para [Servicio]') . ' en [Empresa]: [Fecha] a las [Hora]. Si lo quieres, responde a este mensaje. Se lo queda quien lo tome primero.',
            'inactive'     => "Hola, [Nombre]. {$rubro['back']} Elige tu horario aquí: [Portal] " . self::STOP,
            'birthday'     => "¡Feliz cumpleaños, [Nombre]! Todo el equipo de [Empresa] te desea un gran día. {$rubro['gift']} " . self::STOP,
            'reminder_second' => "Hola, [Nombre]. Todavía no confirmas {$whose} del [Fecha] a las [Hora] en [Empresa]. Confirma o cancela aquí: [Enlace] Así cuidamos tu horario.",
            'no_show'         => "Hola, [Nombre]. Te esperamos el [Fecha] en [Empresa] y no pudimos atenderte. Si quieres reprogramar {$whose}, elige otro horario aquí: [Portal] Con gusto te ayudamos.",
            'inactive_coupon' => 'Hola, [Nombre]. En [Empresa] queremos verte de nuevo. Usa el cupón [Cupón] en tu próxima visita. Elige tu horario aquí: [Portal] ' . self::STOP,
            'recall'          => 'Hola, [Nombre]. Se acerca la fecha de [Control]: [Fecha]. Agenda tu horario en [Empresa] aquí: [Portal] Si ya lo hiciste, no tienes que hacer nada más.',
            'first_thanks'    => 'Hola, [Nombre]. Gracias por elegir [Empresa] por primera vez. Cuando quieras volver, tu horario se elige aquí: [Portal] ' . self::STOP,
            'first_return'    => "Hola, [Nombre]. ¿Agendamos tu próxima {$visit} en [Empresa]? Mira los horarios disponibles aquí: [Portal] " . self::STOP,
            'birthday_soon'   => "Hola, [Nombre]. Se acerca tu cumpleaños y en [Empresa] queremos celebrarlo contigo. {$rubro['gift']} Elige tu horario aquí: [Portal] " . self::STOP,
            'birthday_after'  => 'Hola, [Nombre]. Esperamos que hayas tenido un lindo cumpleaños. En [Empresa] todavía puedes darte ese gusto. Elige tu horario aquí: [Portal] ' . self::STOP,
            'visits_gift'     => 'Hola, [Nombre]. Gracias por confiar tantas veces en [Empresa]. Te regalamos el cupón [Cupón] para tu próxima visita. Elige tu horario aquí: [Portal] ' . self::STOP,
            'package_low'     => 'Hola, [Nombre]. A tu paquete en [Empresa] le quedan pocas sesiones. Revisa cuántas tienes y renuévalo aquí: [Portal] Si tienes una duda, responde a este mensaje.',
            'deposit'         => 'Hola, [Nombre]. Tu reserva' . ($rubro['private'] ? '' : ' de [Servicio]') . ' en [Empresa] espera el adelanto de [Monto]. Págalo aquí para no perder tu horario: [Link] Si ya pagaste, no tienes que hacer nada.',
            default        => '',
        };
    }

    public static function examples(Tenant $tenant): array
    {
        $rubro = self::rubro($tenant);
        $front = rtrim((string) config('app.frontend_url'), '/');

        return [
            'Nombre'      => 'Lucía',
            'Paciente'    => $rubro['companion'] ?? 'Lucía',
            'Servicio'    => $rubro['service'],
            'Fecha'       => 'viernes 16 de enero',
            'Hora'        => '4:30 p. m.',
            'Profesional' => 'Ana Torres',
            'Sede'        => 'Sede principal',
            'Código'      => 'CIT-0001',
            'Enlace'      => $front . '/cita/ejemplo',
            'Encuesta'    => $front . '/encuesta/ejemplo',
            'Portal'      => $front . '/login',
            'Empresa'     => Messaging::companyName($tenant),
            'Cupón'       => 'VUELVE10',
            'Control'     => 'tu control de seis meses',
            'Monto'       => \App\Support\Currency::format(30, \App\Support\Currency::of($tenant)),
            'Link'        => $front . '/pagar/ejemplo',
        ];
    }

    public static function definitions(): array
    {
        return self::DEFINITIONS + self::FOR_RECIPES;
    }

    public static function list(Tenant $tenant, ?array $keys = null): array
    {
        $examples = self::examples($tenant);
        $rows = DB::table('whatsapp_templates')->where('tenant_id', $tenant->id)->whereNotNull('starter')->orderBy('submitted_at')->get()->keyBy('starter');
        $names = DB::table('whatsapp_templates')->where('tenant_id', $tenant->id)->where('language', self::LANGUAGE)->pluck('name')->all();

        $definitions = $keys === null ? self::DEFINITIONS : array_intersect_key(self::definitions(), array_flip($keys));

        return collect($definitions)->map(function ($def, $key) use ($tenant, $examples, $rows, $names) {
            $row = $rows[$key] ?? null;

            return [
                'key'            => $key,
                'label'          => $def['label'],
                'when'           => $def['when'],
                'category'       => $def['category'],
                'category_label' => $def['category'] === 'MARKETING' ? 'Promoción' : 'Aviso',
                'name'           => self::freeName($def['name'], $names),
                'body'           => self::body($tenant, $key),
                'tokens'         => array_map(fn ($token) => ['token' => "[{$token}]", 'label' => self::TOKEN_LABELS[$token], 'example' => $examples[$token]], $def['tokens']),
                'template'       => $row && $row->status !== 'DELETED' ? WhatsAppTemplates::present($row) : null,
            ];
        })->values()->all();
    }

    private static function freeName(string $name, array $taken): string
    {
        $free = $name;

        for ($i = 2; in_array($free, $taken, true); $i++) {
            $free = "{$name}_{$i}";
        }

        return $free;
    }

    public static function compile(string $key, string $body): array
    {
        $allowed = self::definitions()[$key]['tokens'];
        $vars = [];

        if (preg_match('/\{\{|\}\}/', $body)) {
            throw ValidationException::withMessages(['body' => 'Usa los datos con su nombre, por ejemplo [Nombre]. No uses llaves.']);
        }

        $text = preg_replace_callback('/\[([^\[\]]{1,40})\]/u', function ($found) use ($allowed, &$vars) {
            if (!in_array($found[1], $allowed, true)) {
                throw ValidationException::withMessages(['body' => "El dato [{$found[1]}] no se puede usar en este mensaje. Elige uno de la lista."]);
            }

            $vars[] = $found[1];

            return '{{' . count($vars) . '}}';
        }, trim($body));

        return ['body' => (string) $text, 'vars' => $vars];
    }

    public static function submit(Tenant $tenant, string $key, string $name, string $body, ?User $user): array
    {
        $def = self::definitions()[$key];
        $compiled = self::compile($key, $body);
        $examples = self::examples($tenant);

        $row = WhatsAppTemplates::submit($tenant, [
            'name'     => $name,
            'language' => self::LANGUAGE,
            'category' => $def['category'],
            'body'     => $compiled['body'],
            'examples' => array_map(fn ($var) => $examples[$var], $compiled['vars']),
            'vars'     => $compiled['vars'],
            'starter'  => $key,
        ], $user);

        Recipes::templateChanged($tenant, $key, $row, $compiled['vars']);

        return [$row, isset(self::FOR_RECIPES[$key]) || self::assign($tenant, $key, $row, $compiled['vars'])];
    }

    private static function assign(Tenant $tenant, string $key, object $row, array $vars): bool
    {
        $def = self::DEFINITIONS[$key];

        if (isset($def['notice'])) {
            $config = WhatsApp::config($tenant->id);
            $current = WhatsApp::template($config, $def['notice']);
            $old = $current ? WhatsAppTemplates::find($tenant->id, $current['name'], $current['language']) : null;

            if ($current && (!$old || !in_array($old->status, ['REJECTED', 'DISABLED', 'DELETED'], true))) {
                return false;
            }

            $templates = (array) ($config['templates'] ?? []);
            $templates[$def['notice']] = ['name' => $row->name, 'language' => $row->language];
            $integration = WhatsApp::integration($tenant->id);
            $settings = json_decode((string) $integration->settings, true) ?: [];

            return DB::table('tenant_integrations')->where('id', $integration->id)->update(['settings' => json_encode(['templates' => $templates] + $settings), 'updated_at' => now()]) > 0;
        }

        if (!$tenant->hasModule('automations')) {
            return false;
        }

        $rule = Automations::rules($tenant)[$def['rule']];
        $current = Automations::template($rule);
        $old = $current ? WhatsAppTemplates::find($tenant->id, $current['name'], $current['language']) : null;

        if ($current && (!$old || !in_array($old->status, ['REJECTED', 'DISABLED', 'DELETED'], true))) {
            return false;
        }

        return DB::table('automation_rules')->where('id', $rule->id)->update([
            'whatsapp' => json_encode(['template' => $row->name, 'language' => $row->language, 'params' => $vars]), 'updated_at' => now(),
        ]) > 0;
    }
}
