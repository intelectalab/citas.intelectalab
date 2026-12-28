<?php

namespace App\Support;

use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Backups\Restorer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class Messaging
{
    public const NOT_CONFIGURED = 'No enviado: tu empresa aún no configura su correo (Configuración → Correo).';

    public const NO_MARKETING_CONSENT = 'No enviado: el cliente ya no acepta recibir promociones por correo.';

    public const MAX_ATTEMPTS = 3;

    private const CLAIM_MINUTES = 10;

    public const STATUS_LABELS = [
        'scheduled' => 'Programado',
        'queued'    => 'Por enviar',
        'sent'      => 'Enviado',
        'simulated' => 'Simulado',
        'delivered' => 'Entregado',
        'read'      => 'Leído',
        'failed'    => 'Falló',
        'not_sent'  => 'No enviado',
        'cancelled' => 'Cancelado',
    ];

    public const VARIABLES = [
        'Nombre'      => 'Nombre del cliente',
        'Servicio'    => 'Servicio',
        'Fecha'       => 'Fecha',
        'Hora'        => 'Hora',
        'Profesional' => 'Profesional',
        'Sede'        => 'Sede',
        'Código'      => 'Código de la cita',
        'Empresa'     => 'Tu empresa',
        'Paquete'     => 'Paquete',
        'Sesiones'    => 'Sesiones que le quedan',
        'Vence'       => 'Fecha de vencimiento',
        'Monto'       => 'Monto',
        'Detalle'     => 'Detalle de la compra',
        'Comprobante' => 'Número de comprobante',
        'Link'        => 'Link de pago',
        'Portal'      => 'Dirección del portal',
        'Correo'      => 'Correo del cliente',
        'Control'     => 'Nombre del control',
        'Presupuesto' => 'Título del presupuesto',
        'Condiciones' => 'Condiciones del paquete',
        'Regala'      => 'Quien regala',
        'Para'        => 'Quien recibe el regalo',
        'Mensaje'     => 'Mensaje de quien regala',
        'Enlace'      => 'Enlace para confirmar o cancelar la cita',
        'Membresía'   => 'Nombre de la membresía',
        'Encuesta'    => 'Enlace para responder la encuesta',
        'Videollamada' => 'Enlace de la videollamada (si la cita es en línea)',
        'Turno'       => 'Número de turno en la cola sin cita',
        'Espera'      => 'Espera aproximada en minutos',
        'Delante'     => 'Personas que esperan antes',
        'Motivo'      => 'Motivo del rechazo',
        'Paciente'    => 'Para quién es la cita: el nombre del dependiente, o el del cliente si es para él',
        'Mascota'     => 'Nombre de la mascota (es lo mismo que [Paciente])',
    ];

    public const KINDS = [
        'booking_confirmation' => [
            'label' => 'Confirmación de reserva',
            'when'  => 'Al agendar una cita, también desde el portal. No se envía si la cita empieza dentro de la próxima hora (el cliente ya está ahí).',
            'vars'  => ['Nombre', 'Paciente', 'Mascota', 'Servicio', 'Fecha', 'Hora', 'Profesional', 'Sede', 'Código', 'Enlace', 'Videollamada', 'Empresa'],
            'subject' => 'Tu cita del [Fecha] está agendada',
            'body'  => "Hola [Nombre]:\n\nTu cita de [Servicio] quedó agendada para el [Fecha] a las [Hora] con [Profesional], en [Sede].\n\nCódigo de tu cita: [Código].\n\nPara confirmar o cancelar tu cita: [Enlace]\n\n[Empresa]",
        ],
        'appointment_confirmed' => [
            'label' => 'Cita confirmada por la sede',
            'when'  => 'Cuando tu equipo confirma una cita que el cliente reservó en línea y estaba pendiente. No se envía si la confirma el propio cliente.',
            'vars'  => ['Nombre', 'Paciente', 'Mascota', 'Servicio', 'Fecha', 'Hora', 'Profesional', 'Sede', 'Código', 'Enlace', 'Videollamada', 'Empresa'],
            'subject' => 'Tu cita del [Fecha] está confirmada',
            'body'  => "Hola [Nombre]:\n\nConfirmamos tu cita de [Servicio] el [Fecha] a las [Hora] con [Profesional], en [Sede].\n\nCódigo de tu cita: [Código].\n\nSi no puedes venir, cancélala aquí para darle el horario a otra persona: [Enlace]\n\n[Empresa]",
        ],
        'reminder' => [
            'label' => 'Recordatorio de cita',
            'when'  => 'Antes de cada cita pendiente o confirmada.',
            'vars'  => ['Nombre', 'Paciente', 'Mascota', 'Servicio', 'Fecha', 'Hora', 'Profesional', 'Sede', 'Código', 'Enlace', 'Videollamada', 'Empresa'],
            'subject' => 'Recordatorio: tu cita es el [Fecha] a las [Hora]',
            'body'  => "Hola [Nombre]:\n\nTe recordamos tu cita de [Servicio] el [Fecha] a las [Hora] con [Profesional], en [Sede].\n\nPara confirmar tu asistencia, o cancelar si no puedes ir y darle el horario a otra persona: [Enlace]\n\n[Empresa]",
            'options' => ['hours' => 24, 'second' => false],
        ],
        'appointment_cancelled' => [
            'label' => 'Cita cancelada',
            'when'  => 'Al cancelar una cita, la cancele la sede o el cliente.',
            'vars'  => ['Nombre', 'Paciente', 'Mascota', 'Servicio', 'Fecha', 'Hora', 'Código', 'Empresa'],
            'subject' => 'Tu cita del [Fecha] se canceló',
            'body'  => "Hola [Nombre]:\n\nTu cita de [Servicio] del [Fecha] a las [Hora] quedó cancelada.\n\nSi quieres una nueva cita, escríbenos o resérvala en nuestro portal: [Portal]\n\n[Empresa]",
            'text_vars' => ['Portal'],
        ],
        'appointment_released' => [
            'label' => 'Cita liberada por no confirmar',
            'when'  => 'Cuando la cita se libera sola porque el cliente no la confirmó a tiempo (Configuración → Confirmación de citas).',
            'vars'  => ['Nombre', 'Paciente', 'Mascota', 'Servicio', 'Fecha', 'Hora', 'Código', 'Empresa'],
            'subject' => 'Tu cita del [Fecha] se liberó',
            'body'  => "Hola [Nombre]:\n\nComo no confirmamos tu asistencia a tiempo, tu cita de [Servicio] del [Fecha] a las [Hora] se liberó y el horario quedó para otra persona.\n\nSi aún quieres venir, escríbenos o reserva otra cita en nuestro portal: [Portal]\n\n[Empresa]",
            'text_vars' => ['Portal'],
        ],
        'booking_strike' => [
            'label' => 'Falta a una cita reservada en línea',
            'when'  => 'Cuando el cliente no asiste (o cancela tarde) una cita que reservó en línea y la empresa limita la reserva en línea por faltas.',
            'vars'  => ['Nombre', 'Paciente', 'Mascota', 'Servicio', 'Fecha', 'Hora', 'Detalle', 'Empresa'],
            'subject' => 'No llegaste a tu cita del [Fecha]',
            'body'  => "Hola [Nombre]:\n\nTe esperábamos el [Fecha] a las [Hora] para tu cita de [Servicio].\n\n[Detalle]\n\n[Empresa]",
        ],
        'class_cancelled' => [
            'label' => 'Clase cancelada',
            'when'  => 'Al cancelar una clase grupal: le llega a cada inscrito y a quien estaba en espera.',
            'vars'  => ['Nombre', 'Servicio', 'Fecha', 'Hora', 'Sede', 'Detalle', 'Empresa'],
            'subject' => 'Se canceló tu clase del [Fecha]',
            'body'  => "Hola [Nombre]:\n\nLa clase de [Servicio] del [Fecha] a las [Hora] en [Sede] se canceló. [Detalle]\n\nDisculpa las molestias. Puedes escribirnos o inscribirte en otra clase en nuestro portal: [Portal]\n\n[Empresa]",
            'text_vars' => ['Portal'],
        ],
        'class_moved' => [
            'label' => 'Clase que cambió',
            'when'  => 'Al cambiar la fecha, la hora, la sede o quién da una clase grupal: le llega a cada inscrito y a quien está en espera. No se envía si solo cambian las notas, la sala o los cupos.',
            'vars'  => ['Nombre', 'Servicio', 'Fecha', 'Hora', 'Sede', 'Profesional', 'Detalle', 'Portal', 'Empresa'],
            'subject' => 'Cambió tu clase de [Servicio]',
            'body'  => "Hola [Nombre]:\n\nCambió la clase de [Servicio] en la que te anotaste. Ahora es el [Fecha] a las [Hora] en [Sede], con [Profesional].\n\n[Detalle]\n\nSi ya no puedes ir, escríbenos o sal de la clase en nuestro portal: [Portal]\n\n[Empresa]",
        ],
        'class_spot' => [
            'label' => 'Entraste a la clase',
            'when'  => 'Cuando alguien sale de una clase llena y el primero de la lista de espera toma su cupo.',
            'vars'  => ['Nombre', 'Servicio', 'Fecha', 'Hora', 'Sede', 'Empresa'],
            'subject' => 'Tienes cupo en la clase del [Fecha]',
            'body'  => "Hola [Nombre]:\n\nSe liberó un cupo y ya estás inscrito en la clase de [Servicio] del [Fecha] a las [Hora] en [Sede].\n\nSi ya no puedes ir, avísanos para darle el cupo a otra persona.\n\n[Empresa]",
        ],
        'appointment_rescheduled' => [
            'label' => 'Cita reprogramada',
            'when'  => 'Al cambiar la fecha o la hora de una cita.',
            'vars'  => ['Nombre', 'Paciente', 'Mascota', 'Servicio', 'Fecha', 'Hora', 'Profesional', 'Sede', 'Código', 'Enlace', 'Videollamada', 'Empresa'],
            'subject' => 'Tu cita cambió al [Fecha] a las [Hora]',
            'body'  => "Hola [Nombre]:\n\nTu cita de [Servicio] ahora es el [Fecha] a las [Hora] con [Profesional], en [Sede].\n\nCódigo de tu cita: [Código].\n\n[Empresa]",
        ],
        'appointment_affected' => [
            'label' => 'Cita que hay que mover',
            'when'  => 'Cuando el equipo pulsa «Avisar a los clientes» en un bloqueo (ausencia, cierre de sede o sala fuera de uso) que cae sobre citas ya agendadas.',
            'vars'  => ['Nombre', 'Paciente', 'Mascota', 'Servicio', 'Fecha', 'Hora', 'Profesional', 'Sede', 'Código', 'Detalle', 'Enlace', 'Empresa'],
            'subject' => 'Tenemos que mover tu cita del [Fecha]',
            'body'  => "Hola [Nombre]:\n\nTu cita de [Servicio] del [Fecha] a las [Hora] en [Sede] no podrá atenderse en ese horario: [Detalle].\n\nTe escribiremos para darte otro horario. Si prefieres cancelarla, puedes hacerlo aquí: [Enlace]\n\nDisculpa las molestias.\n\n[Empresa]",
        ],
        'appointment_delayed' => [
            'label' => 'Cita que empezará más tarde',
            'when'  => 'Cuando el equipo pulsa «Avisar al siguiente» porque la atención anterior se está alargando.',
            'vars'  => ['Nombre', 'Paciente', 'Mascota', 'Servicio', 'Fecha', 'Hora', 'Profesional', 'Sede', 'Código', 'Detalle', 'Enlace', 'Empresa'],
            'subject' => 'Tu cita empezará un poco más tarde',
            'body'  => "Hola [Nombre]:\n\nLa atención anterior se está alargando. Tu cita de [Servicio] con [Profesional] en [Sede] empezará [Detalle].\n\nCódigo de tu cita: [Código].\n\nDisculpa las molestias.\n\n[Empresa]",
        ],
        'receipt' => [
            'label' => 'Comprobante de pago',
            'when'  => 'Al pagarse una venta, con su boleta o factura. Por correo va con el comprobante en PDF adjunto.',
            'vars'  => ['Nombre', 'Detalle', 'Monto', 'Comprobante', 'Empresa'],
            'subject' => 'Tu comprobante [Comprobante]',
            'body'  => "Hola [Nombre]:\n\nGracias por tu pago. Este es el detalle:\n\n[Detalle]\n\nTotal pagado: [Monto]\nComprobante: [Comprobante]\n\n[Empresa]",
        ],
        'payment_link' => [
            'label' => 'Link de pago',
            'when'  => 'Cuando alguien del personal pulsa "Enviar por correo" en el panel de cobro.',
            'vars'  => ['Nombre', 'Detalle', 'Monto', 'Link', 'Vence', 'Empresa'],
            'subject' => 'Tu link de pago de [Empresa]',
            'body'  => "Hola [Nombre]:\n\nPuedes pagar [Monto] por [Detalle] desde este link:\n[Link]\n\nEl link vence el [Vence].\n\n[Empresa]",
            'manual' => true,
        ],
        'package_low' => [
            'label' => 'Te queda 1 sesión',
            'when'  => 'Al descontarse la penúltima sesión de un paquete.',
            'vars'  => ['Nombre', 'Paquete', 'Vence', 'Empresa'],
            'subject' => 'Te queda 1 sesión de tu paquete',
            'body'  => "Hola [Nombre]:\n\nUsaste una sesión de tu paquete [Paquete]. Te queda 1 sesión, válida hasta el [Vence].\n\nSi quieres renovarlo, pregúntanos en tu próxima visita.\n\n[Empresa]",
        ],
        'package_expiring' => [
            'label' => 'Tu paquete vence pronto',
            'when'  => 'Unos días antes de que venza un paquete con sesiones sin usar.',
            'vars'  => ['Nombre', 'Paquete', 'Sesiones', 'Vence', 'Empresa'],
            'subject' => 'Tu paquete vence el [Vence]',
            'body'  => "Hola [Nombre]:\n\nTu paquete [Paquete] vence el [Vence] y aún te quedan [Sesiones]. Reserva tus citas antes de esa fecha para no perderlas.\n\n[Empresa]",
            'options' => ['days' => 7],
        ],
        'membership_expiring' => [
            'label' => 'Tu membresía vence pronto',
            'when'  => 'Unos días antes de que venza una membresía vigente.',
            'vars'  => ['Nombre', 'Membresía', 'Vence', 'Empresa'],
            'subject' => 'Tu membresía vence el [Vence]',
            'body'  => "Hola [Nombre]:

Tu membresía [Membresía] vence el [Vence]. Renuévala en tu próxima visita para seguir con tus beneficios.

[Empresa]",
            'options' => ['days' => 7],
        ],
        'waitlist_slot' => [
            'label' => 'Se liberó un horario',
            'when'  => 'Cuando se libera un horario que le sirve a alguien de la lista de espera.',
            'vars'  => ['Nombre', 'Servicio', 'Fecha', 'Hora', 'Sede', 'Empresa'],
            'subject' => 'Se liberó un horario el [Fecha]',
            'body'  => "Hola [Nombre]:\n\nEstás en nuestra lista de espera para [Servicio]. Se liberó un horario el [Fecha] a las [Hora] en [Sede]. Si te interesa, escríbenos o resérvalo en nuestro portal: [Portal]\n\nEl primero que lo toma se lo queda.\n\n[Empresa]",
            'text_vars' => ['Portal'],
        ],
        'recall_due' => [
            'label' => 'Control por vencer',
            'when'  => 'Unos días antes de la fecha de un control pendiente. No le llega a quien pidió no recibir correos.',
            'vars'  => ['Nombre', 'Control', 'Fecha', 'Empresa'],
            'subject' => 'Se acerca tu [Control]',
            'body'  => "Hola [Nombre]:\n\nSe acerca la fecha de tu [Control] ([Fecha]). Escríbenos o reserva tu cita en nuestro portal: [Portal]\n\n[Empresa]",
            'text_vars' => ['Portal'],
            'options' => ['days' => 3],
        ],
        'quote_sent' => [
            'label' => 'Tienes un presupuesto',
            'when'  => 'Al marcar un presupuesto como "Enviado". Si la empresa permite responderlo en línea, el cliente lo acepta o rechaza desde su portal.',
            'vars'  => ['Nombre', 'Presupuesto', 'Monto', 'Vence', 'Portal', 'Empresa'],
            'subject' => 'Tu presupuesto: [Presupuesto]',
            'body'  => "Hola [Nombre]:\n\nTe enviamos el presupuesto [Presupuesto] por [Monto], válido hasta el [Vence].\n\nPuedes verlo y responderlo en tu portal:\n[Portal]\n\n[Empresa]",
        ],
        'package_bought' => [
            'label' => 'Compraste un paquete',
            'when'  => 'Al pagarse un paquete comprado desde el portal.',
            'vars'  => ['Nombre', 'Paquete', 'Sesiones', 'Vence', 'Condiciones', 'Portal', 'Empresa'],
            'subject' => 'Tu paquete [Paquete] está listo',
            'body'  => "Hola [Nombre]:\n\nGracias por tu compra. Tu paquete [Paquete] trae [Sesiones] y vale hasta el [Vence].\n\n[Condiciones]\n\nReserva tus sesiones en tu portal:\n[Portal]\n\n[Empresa]",
        ],
        'gift_card_bought' => [
            'label' => 'Compraste una gift card',
            'when'  => 'Al pagarse una gift card comprada en línea.',
            'vars'  => ['Nombre', 'Monto', 'Para', 'Fecha', 'Portal', 'Empresa'],
            'subject' => 'Tu regalo para [Para] está listo',
            'body'  => "Hola [Nombre]:\n\nGracias por tu compra. La gift card de [Monto] para [Para] se envía [Fecha] a su correo.\n\nEn tu portal puedes ver si ya se envió o corregir el correo:\n[Portal]\n\n[Empresa]",
        ],
        'gift_card_delivery' => [
            'label' => 'Te regalaron una gift card',
            'when'  => 'En la fecha que eligió quien la compró en línea. Sale siempre: es la entrega del regalo.',
            'vars'  => ['Nombre', 'Regala', 'Monto', 'Mensaje', 'Vence', 'Enlace', 'Empresa'],
            'subject' => '[Regala] te regaló una gift card de [Empresa]',
            'body'  => "Hola [Nombre]:\n\n[Regala] te regaló una gift card de [Monto] para usar en [Empresa].\n\n[Mensaje]\n\nAbre este enlace para ver tu código:\n[Enlace]\n\nVence: [Vence].\n\nNo compartas este correo: con el enlace se puede ver el código.\n\n[Empresa]",
        ],
        'survey' => [
            'label' => 'Encuesta de satisfacción',
            'when'  => 'Unas horas después de una cita atendida, si la empresa encendió las encuestas en Encuestas y reseñas. Solo a quien aceptó recibir mensajes.',
            'vars'  => ['Nombre', 'Servicio', 'Profesional', 'Encuesta', 'Empresa'],
            'subject' => '¿Cómo te fue en [Empresa]?',
            'body'  => "Hola [Nombre]:\n\nGracias por venir a tu cita de [Servicio] con [Profesional]. ¿Nos cuentas cómo te fue? Es una sola pregunta y toma menos de un minuto:\n\n[Encuesta]\n\n[Empresa]",
        ],
        'walkin_ticket' => [
            'label' => 'Tu turno en la cola',
            'when'  => 'Al anotar a alguien en la cola sin cita, desde recepción o desde el kiosko. Viene apagado: enciéndelo si quieres que le llegue su turno.',
            'vars'  => ['Nombre', 'Turno', 'Servicio', 'Sede', 'Delante', 'Espera', 'Empresa'],
            'subject' => 'Tu turno en [Empresa]: [Turno]',
            'body'  => "Hola [Nombre]:

Tu turno es el [Turno] para [Servicio] en [Sede]. Antes de ti hay [Delante] y la espera es de unos [Espera] minutos.

Te llamaremos por tu turno. Si te retiras, avísanos en recepción.

[Empresa]",
            'off'   => true,
        ],
        'transfer_approved' => [
            'label' => 'Transferencia aprobada',
            'when'  => 'Cuando alguien del equipo revisa y aprueba el comprobante de transferencia, Yape o Plin que mandó el cliente.',
            'vars'  => ['Nombre', 'Detalle', 'Monto', 'Empresa'],
            'subject' => 'Recibimos tu pago de [Monto]',
            'body'  => "Hola [Nombre]:\n\nRevisamos tu comprobante y confirmamos tu pago de [Monto] por [Detalle]. ¡Gracias!\n\n[Empresa]",
        ],
        'transfer_rejected' => [
            'label' => 'Transferencia rechazada',
            'when'  => 'Cuando alguien del equipo rechaza el comprobante de transferencia, Yape o Plin que mandó el cliente. Le llega el motivo y el link para volver a enviarlo.',
            'vars'  => ['Nombre', 'Detalle', 'Monto', 'Motivo', 'Link', 'Empresa'],
            'subject' => 'No pudimos confirmar tu pago de [Monto]',
            'body'  => "Hola [Nombre]:\n\nRevisamos el comprobante que nos enviaste por [Detalle] ([Monto]) y no pudimos confirmarlo.\n\nMotivo: [Motivo]\n\nPuedes enviarlo de nuevo desde este link:\n[Link]\n\nSi ya pagaste, escríbenos y lo vemos juntos.\n\n[Empresa]",
        ],
        'portal_access' => [
            'label' => 'Acceso al portal',
            'when'  => 'Al darle acceso al portal a un cliente o al restablecer su contraseña.',
            'vars'  => ['Nombre', 'Portal', 'Correo', 'Empresa'],
            'subject' => 'Tu acceso al portal de [Empresa]',
            'body'  => "Hola [Nombre]:\n\nYa puedes ver tus citas y reservar en línea en:\n[Portal]\n\nEntra con tu correo ([Correo]) y, la primera vez, con tu número de documento como contraseña. Te pediremos cambiarla.\n\n[Empresa]",
        ],
    ];

    public const MANUAL_LABEL = 'Mensaje del personal';

    public const PRESETS = [
        'gmail'   => ['label' => 'Gmail', 'host' => 'smtp.gmail.com', 'port' => 587, 'security' => 'tls', 'hint' => 'Usa una "contraseña de aplicación" de tu cuenta de Google (Cuenta de Google → Seguridad → Contraseñas de aplicaciones), no tu contraseña normal.'],
        'outlook' => ['label' => 'Outlook / Microsoft 365', 'host' => 'smtp.office365.com', 'port' => 587, 'security' => 'tls', 'hint' => 'Tu cuenta debe tener activado el envío por SMTP. Si tiene verificación en dos pasos, usa una contraseña de aplicación.'],
        'elasticemail' => ['label' => 'Elastic Email', 'host' => 'smtp.elasticemail.com', 'port' => 2525, 'security' => 'tls', 'hint' => 'En Elastic Email: Settings → SMTP → crea una credencial. El usuario es el correo de la cuenta y la contraseña es la que muestra al crearla.'],
        'brevo'   => ['label' => 'Brevo', 'host' => 'smtp-relay.brevo.com', 'port' => 587, 'security' => 'tls', 'hint' => 'En Brevo: SMTP y API → SMTP. El usuario es el que muestra ahí y la contraseña es la "clave SMTP".'],
    ];

    public static function kindLabel(string $kind): string
    {
        return match ($kind) {
            'manual'   => self::MANUAL_LABEL,
            'campaign'   => 'Campaña',
            'automation' => 'Automatización',
            'automation_notice' => 'Aviso automático',
            'test'       => 'Prueba',
            default      => self::KINDS[$kind]['label'] ?? $kind,
        };
    }

    public static function integration(string $tenantId): ?object
    {
        return DB::table('tenant_integrations')->where('tenant_id', $tenantId)->where('kind', 'email')->first();
    }

    public static function emailConfig(string $tenantId): ?array
    {
        if (DemoBusinesses::is($tenantId)) {
            return null;
        }

        $own = self::ownEmailConfig($tenantId);

        if ($own && ($own['provider'] === 'simulated' || \App\Support\Mail\ApiTransport::ready($own))) {
            return $own;
        }

        return self::platformEmailConfig($tenantId, $own);
    }

    public static function platformEmailConfig(string $tenantId, ?array $own = null): ?array
    {
        if (!PlatformMail::ready()) {
            return null;
        }

        $tenant = Tenant::find($tenantId);
        $own ??= self::ownEmailConfig($tenantId);
        $ownerEmail = DB::table('users')->where('tenant_id', $tenantId)->where('is_owner', true)->orderBy('created_at')->value('email');

        return ['provider' => 'platform', 'from_name' => $tenant ? self::companyName($tenant) : PlatformMail::productName(), 'reply_to' => ($own['reply_to'] ?? null) ?: ($own['from_address'] ?? null) ?: $ownerEmail] + PlatformMail::config();
    }

    public static function ownEmailConfig(string $tenantId): ?array
    {
        $row = self::integration($tenantId);

        if (!$row) {
            return null;
        }

        $settings = is_string($row->settings) ? json_decode($row->settings, true) : (array) $row->settings;
        $secret = $row->credentials ? json_decode(Crypt::decryptString($row->credentials), true) : [];

        return $settings + ['provider' => $row->provider, 'password' => $secret['password'] ?? null, 'updated_at' => $row->updated_at];
    }

    public static function emailReady(string $tenantId): bool
    {
        $config = self::emailConfig($tenantId);

        return $config && ($config['provider'] === 'simulated' || \App\Support\Mail\ApiTransport::ready($config));
    }

    public static function settings(string $tenantId): array
    {
        $saved = DB::table('message_settings')->where('tenant_id', $tenantId)->get()->keyBy('kind');
        $result = [];

        foreach (self::KINDS as $kind => $def) {
            if ($kind === 'recall_due') {
                $def['options'] = ['days' => Recalls::noticeDays(\App\Models\Tenant::find($tenantId))];
            }

            $row = $saved[$kind] ?? null;
            $options = $row ? (is_string($row->options) ? json_decode($row->options, true) : (array) $row->options) : [];

            $result[$kind] = [
                'kind'     => $kind,
                'label'    => $def['label'],
                'when'     => $def['when'],
                'manual'   => (bool) ($def['manual'] ?? false),
                'enabled'  => $row ? (bool) $row->enabled : empty($def['off']),
                'subject'  => $row?->subject ?: $def['subject'],
                'body'     => $row?->body ?: $def['body'],
                'custom'   => (bool) ($row?->subject || $row?->body),
                'options'  => ($options ?: []) + ($def['options'] ?? []),
                'variables' => collect($def['vars'])->merge($def['text_vars'] ?? [])->map(fn ($v) => ['token' => "[{$v}]", 'label' => self::VARIABLES[$v]])->values()->all(),
            ];
        }

        return $result;
    }

    public static function render(string $text, array $vars): string
    {
        return strtr($text, collect($vars)->mapWithKeys(fn ($value, $key) => ["[{$key}]" => (string) $value])->all());
    }

    public static function companyName(Tenant $tenant): string
    {
        $company = DB::table('companies')->where('tenant_id', $tenant->id)->orderBy('created_at')->first();

        return $company->trade_name ?? $company->legal_name ?? $tenant->name;
    }

    public static function longDate(Carbon $date): string
    {
        return $date->copy()->locale('es')->isoFormat('dddd D [de] MMMM');
    }

    public static function branchPlace(?\App\Models\Branch $branch): string
    {
        if (!$branch) {
            return '';
        }

        $where = implode(', ', array_filter([trim((string) $branch->address), trim((string) $branch->district)]));

        return $where !== '' && !str_contains($branch->name, $where) ? $branch->name . ' (' . $where . ')' : $branch->name;
    }

    public static function appointmentVars(Tenant $tenant, Appointment $appointment): array
    {
        $appointment->loadMissing(['customer', 'service', 'professional', 'branch', 'dependent']);
        $local = $appointment->starts_at->copy()->setTimezone(AppointmentScheduler::timezone($appointment->branch ?? new \App\Models\Branch(), $tenant));
        $patient = ($appointment->dependent instanceof \App\Models\CustomerDependent ? $appointment->dependent->name : null)
            ?? ($appointment->customer instanceof Customer ? $appointment->customer->first_name : null)
            ?? '';

        return [
            'Nombre'      => $appointment->customer?->first_name ?? '',
            'Servicio'    => $appointment->service?->name ?? '',
            'Fecha'       => self::longDate($local),
            'Hora'        => Packages::hour($local->format('H:i')),
            'Profesional' => $appointment->professional?->display_name ?? '',
            'Sede'        => self::branchPlace($appointment->branch instanceof \App\Models\Branch ? $appointment->branch : null),
            'Código'      => $appointment->code,
            'Enlace'      => AppointmentLinks::url($appointment),
            'Videollamada' => VideoLinks::for($appointment) ?? '',
            'Empresa'     => self::companyName($tenant),
            'Paciente'    => $patient,
            'Mascota'     => $patient,
            'Portal'      => self::portalUrl(),
        ];
    }

    public static function queue(Tenant $tenant, string $kind, ?Customer $customer, array $vars, array $extra = []): ?object
    {
        try {
            $settings = self::settings($tenant->id)[$kind] ?? null;

            if (!$settings || (!$settings['enabled'] && empty($extra['force']))) {
                return null;
            }

            $vars += ['Empresa' => self::companyName($tenant), 'Nombre' => $customer?->first_name ?? '', 'Correo' => $customer?->email ?? '', 'Portal' => self::portalUrl()];

            if (!empty($vars['Videollamada']) && in_array($kind, ['booking_confirmation', 'appointment_confirmed', 'reminder', 'appointment_rescheduled'], true) && !str_contains($settings['body'], '[Videollamada]')) {
                $settings['body'] = RichText::append($settings['body'], 'Enlace de la videollamada: [Videollamada]');
            }

            foreach ($extra['must'] ?? [] as $token => $line) {
                if (!str_contains($settings['body'], "[{$token}]")) {
                    $settings['body'] = RichText::append($settings['body'], $line);
                }
            }

            if (!empty($extra['append'])) {
                $settings['body'] = RichText::append($settings['body'], (string) $extra['append']);
            }

            $data = [
                'kind'        => $kind,
                'customer'    => $customer,
                'to'          => $extra['to'] ?? null,
                'to_name'     => $extra['to_name'] ?? null,
                'subject'     => self::render($settings['subject'], $vars),
                'body'        => RichText::fill($settings['body'], $vars),
                'scheduled_at' => $extra['scheduled_at'] ?? null,
                'branch_id'   => $extra['branch_id'] ?? null,
                'entity_type' => $extra['entity_type'] ?? null,
                'entity_id'   => $extra['entity_id'] ?? null,
                'dedupe_key'  => $extra['dedupe_key'] ?? null,
                'user'        => $extra['user'] ?? null,
            ];

            $channel = WhatsApp::channel($tenant);

            if ($channel !== 'email' && $data['dedupe_key'] && DB::table('messages')->where('tenant_id', $tenant->id)->whereIn('dedupe_key', [$data['dedupe_key'], 'wa:' . $data['dedupe_key']])->exists()) {
                return null;
            }

            if ($channel !== 'email' && WhatsApp::blocker($tenant, $customer, $kind) === null) {
                $whatsapp = WhatsApp::store($tenant, $data + ['vars' => $vars, 'fallback' => $channel === 'whatsapp']);

                if ($channel === 'whatsapp') {
                    return $whatsapp;
                }
            }

            return self::store($tenant, $data);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    public static function store(Tenant $tenant, array $data): ?object
    {
        $customer = $data['customer'];
        $email = trim((string) ($customer?->email ?? $data['to'] ?? ''));
        $scheduled = $data['scheduled_at'] ?? null;
        [$status, $error] = match (true) {
            $email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) => ['not_sent', 'No enviado: el cliente no tiene un correo registrado.'],
            !self::emailReady($tenant->id) => ['not_sent', self::NOT_CONFIGURED],
            EmailBounces::suppressed($tenant->id, $email) => ['not_sent', EmailBounces::NOT_SENT],
            $scheduled && Carbon::parse($scheduled)->isFuture() => ['scheduled', null],
            default => ['queued', null],
        };

        if ($data['dedupe_key'] && DB::table('messages')->where('tenant_id', $tenant->id)->where('dedupe_key', $data['dedupe_key'])->exists()) {
            return null;
        }

        if ($status === 'not_sent' && ($sms = Sms::fallback($tenant, $data))) {
            return $sms;
        }

        $id = $data['id'] ?? (string) Str::uuid();

        DB::table('messages')->insertOrIgnore([
            'id'           => $id,
            'tenant_id'    => $tenant->id,
            'customer_id'  => $customer?->id,
            'branch_id'    => $data['branch_id'] ?? null,
            'channel'      => 'email',
            'kind'         => $data['kind'],
            'status'       => $status,
            'to_address'   => $email ?: null,
            'to_name'      => $customer ? \App\Support\Person::name($customer) : ($data['to_name'] ?? null),
            'subject'      => mb_substr((string) $data['subject'], 0, 255),
            'body'         => $data['body'],
            'scheduled_at' => $scheduled ? Carbon::parse($scheduled)->utc() : null,
            'error'        => $error,
            'entity_type'  => $data['entity_type'] ?? null,
            'entity_id'    => $data['entity_id'] ?? null,
            'dedupe_key'   => $data['dedupe_key'] ?? null,
            'created_by'   => $data['user']?->id,
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);

        $message = DB::table('messages')->where('id', $id)->first();
        $message = $message ? MessageCharges::attach($tenant, $message) : null;

        if ($message?->status === 'queued') {
            self::kick($tenant->id);
        }

        return $message;
    }

    public static function kick(string $tenantId): void
    {
        $attributes = request()->attributes;
        $pending = $attributes->get('messaging_kick', []);

        if (isset($pending[$tenantId])) {
            return;
        }

        $attributes->set('messaging_kick', $pending + [$tenantId => true]);
        Queues::run(new \App\Jobs\ProcessMessagesJob($tenantId), fn () => self::process($tenantId), $tenantId);
    }

    public static function due(?string $tenantId = null)
    {
        return DB::table('messages')
            ->when($tenantId, fn ($q, $id) => $q->where('tenant_id', $id))
            ->whereNotIn('tenant_id', Restorer::pausedTenants())
            ->where(fn ($q) => $q->where('status', 'queued')->where(fn ($q) => $q->whereNull('scheduled_at')->orWhere('scheduled_at', '<=', now()->toIso8601String()))
                ->orWhere(fn ($q) => $q->where('status', 'scheduled')->where('scheduled_at', '<=', now()->toIso8601String())));
    }

    public static function notTaken($query)
    {
        return $query->whereNot(fn ($q) => $q->where('attempts', '>', 0)->whereNull('error')->where('scheduled_at', '>', now()->toIso8601String()));
    }

    public static function process(?string $tenantId = null, int $limit = 40): array
    {
        $done = ['sent' => 0, 'failed' => 0, 'not_sent' => 0];

        foreach (self::due($tenantId)->orderBy('created_at')->limit($limit)->get() as $message) {
            if ($opening = Promotions::holdUntil($message) ?? WhatsAppBrake::holdUntil($message)) {
                DB::table('messages')->where('id', $message->id)->where('status', $message->status)
                    ->update(['status' => 'scheduled', 'scheduled_at' => $opening, 'updated_at' => now()]);

                continue;
            }

            $claimed = DB::table('messages')->where('id', $message->id)->where('status', $message->status)->where('attempts', $message->attempts)
                ->update(['attempts' => $message->attempts + 1, 'scheduled_at' => now()->addMinutes(self::CLAIM_MINUTES), 'error' => null, 'updated_at' => now()]);

            if (!$claimed) {
                continue;
            }

            $result = Rls::asTenant($message->tenant_id, fn () => self::deliver($message));
            DB::table('messages')->where('id', $message->id)->whereNotIn('status', ['queued', 'scheduled'])->update(['scheduled_at' => $message->scheduled_at]);

            if ($result !== 'sent' && MessageCharges::active() && DB::table('messages')->where('id', $message->id)->whereIn('status', ['failed', 'not_sent'])->exists()) {
                Rls::asTenant($message->tenant_id, fn () => MessageCharges::dropped($message->id, 'No se envió.'));
            }

            $done[$result]++;
        }

        return $done;
    }

    private static function deliver(object $message): string
    {
        if ($message->channel === 'whatsapp') {
            return WhatsApp::deliver($message);
        }

        if ($message->channel === 'sms') {
            return Sms::deliver($message);
        }

        $config = self::emailConfig($message->tenant_id);

        if (!$config || !self::emailReady($message->tenant_id)) {
            DB::table('messages')->where('id', $message->id)->update(['status' => 'not_sent', 'error' => self::NOT_CONFIGURED, 'updated_at' => now()]);

            return 'not_sent';
        }

        $capTenant = $message->kind === 'campaign' ? Tenant::find($message->tenant_id) : null;

        if (Promotions::is($message) && !Promotions::allowed($message->customer_id, 'email')) {
            DB::table('messages')->where('id', $message->id)->update(['status' => 'not_sent', 'error' => self::NO_MARKETING_CONSENT, 'updated_at' => now()]);

            return 'not_sent';
        }

        if ($capTenant && MessageQuota::reached($capTenant, 'campaign_email')) {
            DB::table('messages')->where('id', $message->id)->update(['status' => 'not_sent', 'error' => MessageQuota::stopReason($capTenant, 'campaign_email'), 'updated_at' => now()]);
            MessageQuota::warn($capTenant, 'campaign_email');

            return 'not_sent';
        }

        if (($tenant = $capTenant ?? Tenant::find($message->tenant_id)) && ($why = MessageCharges::gate($tenant, $message))) {
            DB::table('messages')->where('id', $message->id)->update(['status' => 'not_sent', 'error' => mb_substr($why, 0, 500), 'updated_at' => now()]);

            return 'not_sent';
        }

        if ($config['provider'] === 'simulated') {
            DB::table('messages')->where('id', $message->id)->update(['status' => 'simulated', 'provider' => 'simulated', 'sent_at' => now(), 'error' => null, 'updated_at' => now()]);
            MessageCharges::sent($message->id, 'email');
            $capTenant && MessageQuota::warn($capTenant, 'campaign_email');

            return 'sent';
        }

        if ($config['provider'] === 'platform' && EmailBounces::suppressed(null, (string) $message->to_address)) {
            DB::table('messages')->where('id', $message->id)->update(['status' => 'not_sent', 'error' => EmailBounces::NOT_SENT, 'updated_at' => now()]);

            return 'not_sent';
        }

        try {
            $provider = self::sendWithBackup($config, $message->to_address, $message->to_name, (string) $message->subject, $message->body, $message->tenant_id, array_filter([SaleReceipts::attachment($message)]), Promotions::unsubscribeHeaders($message), !(MessageWallet::enabled() && Promotions::is($message)));
            DB::table('messages')->where('id', $message->id)->update(['status' => 'sent', 'provider' => $provider, 'sent_at' => now(), 'error' => null, 'updated_at' => now()]);
            MessageCharges::sent($message->id, 'email');
            $capTenant && MessageQuota::warn($capTenant, 'campaign_email');

            return 'sent';
        } catch (\Throwable $e) {
            $attempts = (int) $message->attempts + 1;
            $final = $attempts >= self::MAX_ATTEMPTS;

            DB::table('messages')->where('id', $message->id)->update([
                'status'       => $final ? 'failed' : 'queued',
                'scheduled_at' => $final ? $message->scheduled_at : now()->addMinutes(5 * $attempts),
                'error'        => mb_substr(self::explain($e), 0, 500),
                'updated_at'   => now(),
            ]);

            return 'failed';
        }
    }

    public static function explain(\Throwable $e): string
    {
        $raw = $e->getMessage();

        if ($e instanceof \App\Support\Mail\ApiMailException) {
            return $raw;
        }

        return match (true) {
            str_contains($raw, '535') || stripos($raw, 'authentication') !== false || stripos($raw, 'Username and Password not accepted') !== false
                => 'El servidor de correo no aceptó el usuario o la contraseña. Revisa los datos en Configuración → Correo (en Gmail se usa una contraseña de aplicación).',
            stripos($raw, 'Connection could not be established') !== false || stripos($raw, 'getaddrinfo') !== false || stripos($raw, 'timed out') !== false
                => 'No se pudo conectar con el servidor de correo. Revisa el servidor y el puerto, y que haya internet.',
            stripos($raw, 'certificate') !== false || stripos($raw, 'SSL') !== false || stripos($raw, 'TLS') !== false
                => 'Falló la conexión segura con el servidor de correo. Prueba con la otra opción de seguridad (TLS con puerto 587 o SSL con puerto 465).',
            stripos($raw, 'sender') !== false || stripos($raw, 'from') !== false
                => 'El servidor de correo no acepta ese correo remitente. Usa el mismo correo de la cuenta.',
            default => 'El servidor de correo respondió con un error: ' . mb_substr($raw, 0, 300),
        };
    }

    public static function sendWithBackup(array $config, string $to, ?string $toName, string $subject, string $body, string $tenantId, array $attachments = [], array $headers = [], bool $useBackup = true): string
    {
        try {
            self::send($config, $to, $toName, $subject, $body, $tenantId, $attachments, $headers);

            return $config['provider'] === 'platform' ? 'platform' : 'smtp';
        } catch (\Throwable $e) {
            $backup = $config['provider'] === 'platform' || !$useBackup ? null : self::platformEmailConfig($tenantId);

            if (!$backup || EmailBounces::suppressed(null, $to)) {
                throw $e;
            }

            self::send($backup, $to, $toName, $subject, $body, $tenantId, $attachments, $headers);
            IntegrationLog::write($tenantId, 'email', 'smtp', 'send', false, 'Tu correo falló (' . mb_substr(self::explain($e), 0, 200) . '): el mensaje salió por el correo de la plataforma.');

            return 'platform';
        }
    }

    public static function send(array $config, string $to, ?string $toName, string $subject, string $body, string $tenantId, array $attachments = [], array $headers = []): void
    {
        if (DemoBusinesses::is($tenantId)) {
            return;
        }

        $mailer = Mail::build(\App\Support\Mail\ApiTransport::mailer($config, 'tls'));

        $tenant = Tenant::with(['settings', 'businessType'])->find($tenantId);
        $logo = EmailDesign::logoPath($tenantId);
        $html = EmailDesign::render($tenant, $body, null, $logo ? EmailDesign::LOGO_PLACEHOLDER : '');

        $mailer->html($html, function ($mail) use ($config, $to, $toName, $subject, $logo, $html, $body, $attachments, $tenantId, $headers) {
            foreach ($attachments as $file) {
                $mail->attachData($file['data'], $file['name'], ['mime' => $file['mime']]);
            }

            $mail->to($to, $toName)->from($config['from_address'], $config['from_name'] ?? null)->subject($subject);

            foreach ($headers as $name => $value) {
                $mail->getHeaders()->addTextHeader($name, $value);
            }

            if ($logo) {
                $mail->html(str_replace(EmailDesign::LOGO_PLACEHOLDER, $mail->embed(\App\Support\Files::localPath($logo)), $html));
            }

            $mail->text(RichText::toText($body));

            if ($inbox = EmailInbox::address($tenantId)) {
                $mail->replyTo($inbox, $config['from_name'] ?? null);
            } elseif (!empty($config['reply_to'])) {
                $mail->replyTo($config['reply_to'], $config['from_name'] ?? null);
            }
        });
    }

    public static function present(object $message, ?object $customer = null, ?string $by = null): array
    {
        $iso = fn ($value) => $value ? Carbon::parse($value)->toIso8601String() : null;

        return [
            'id'           => $message->id,
            'kind'         => $message->kind,
            'kind_label'   => self::kindLabel($message->kind),
            'channel'      => $message->channel,
            'status'       => $message->status,
            'status_label' => self::STATUS_LABELS[$message->status] ?? $message->status,
            'to'           => $message->to_address,
            'to_name'      => $message->to_name,
            'customer'     => $customer ? ['id' => $customer->id, 'name' => \App\Support\Person::name($customer)] : null,
            'subject'      => $message->subject,
            'body'         => $message->body,
            'scheduled_at' => $iso($message->scheduled_at),
            'sent_at'      => $iso($message->sent_at),
            'delivered_at' => $iso($message->delivered_at ?? null),
            'read_at'      => $iso($message->read_at ?? null),
            'created_at'   => $iso($message->created_at),
            'attempts'     => (int) $message->attempts,
            'error'        => $message->error,
            'by'           => $by,
            'editable'     => $message->status === 'scheduled',
            'retryable'    => in_array($message->status, ['failed', 'not_sent'], true),
        ];
    }

    private static ?array $held = null;

    public static function hold(callable $work): array
    {
        $previous = self::$held;
        self::$held = [];

        try {
            $work();

            return self::$held;
        } finally {
            self::$held = $previous;
        }
    }

    public static function releaseSeries(Tenant $tenant, array $held, string $seriesKey, ?string $label = null): void
    {
        try {
            $booked = collect($held)->filter(fn (array $h) => $h['from'] === null && in_array($h['to'], [AppointmentFlow::PENDING, AppointmentFlow::CONFIRMED], true))->pluck('appointment');
            $cancelled = collect($held)->filter(fn (array $h) => $h['to'] === AppointmentFlow::CANCELLED && $h['from'] !== $h['to'] && $h['appointment']->starts_at->isFuture())->pluck('appointment');
            $other = collect($held)->reject(fn (array $h) => ($h['from'] === null && in_array($h['to'], [AppointmentFlow::PENDING, AppointmentFlow::CONFIRMED], true)) || $h['to'] === AppointmentFlow::CANCELLED);

            foreach ($other as $h) {
                self::appointmentChanged($tenant, $h['appointment'], $h['from'], $h['to']);
            }

            foreach (['booking_confirmation' => $booked, 'appointment_cancelled' => $cancelled] as $kind => $list) {
                $list = $list->sortBy(fn (Appointment $a) => $a->starts_at->timestamp)->values();

                if ($list->isEmpty()) {
                    continue;
                }

                if ($list->count() === 1) {
                    $only = $list->first();
                    self::appointmentChanged($tenant, $only, $kind === 'booking_confirmation' ? null : AppointmentFlow::CONFIRMED, $kind === 'booking_confirmation' ? $only->status : AppointmentFlow::CANCELLED);
                    continue;
                }

                $first = $list->first();
                $first->loadMissing(['customer', 'branch']);

                if (!$first->customer) {
                    continue;
                }

                $timezone = AppointmentScheduler::timezone($first->branch ?? new \App\Models\Branch(), $tenant);
                $lines = $list->take(12)->map(fn (Appointment $a) => '• ' . ucfirst(self::longDate($a->starts_at->copy()->setTimezone($timezone))) . ' a las ' . Packages::hour($a->starts_at->copy()->setTimezone($timezone)->format('H:i')));
                $more = $list->count() > 12 ? "\n• y " . ($list->count() - 12) . ' fechas más' : '';
                $intro = $kind === 'booking_confirmation'
                    ? 'Esta cita se repite' . ($label ? ' ' . mb_strtolower($label) : '') . '. Quedaron agendadas ' . $list->count() . ' fechas:'
                    : 'También se cancelaron las demás fechas de la serie. En total, ' . $list->count() . ' citas:';

                self::queue($tenant, $kind, $first->customer, self::appointmentVars($tenant, $first), [
                    'branch_id'   => $first->branch_id,
                    'entity_type' => 'appointment',
                    'entity_id'   => $first->id,
                    'dedupe_key'  => ($kind === 'booking_confirmation' ? 'series:' : 'series-cancel:') . $seriesKey,
                    'append'      => $intro . "\n" . $lines->implode("\n") . $more,
                ]);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function appointmentChanged(Tenant $tenant, Appointment $appointment, ?string $from, string $to, bool $byStaff = false): void
    {
        try {
            if (!$appointment->customer_id) {
                return;
            }

            if (self::$held !== null) {
                if ($to === AppointmentFlow::CANCELLED) {
                    self::cancelPendingFor($tenant->id, $appointment->id);
                }

                self::$held[] = ['appointment' => $appointment, 'from' => $from, 'to' => $to];

                return;
            }

            $appointment->loadMissing('customer');
            $customer = $appointment->customer;
            $base = ['branch_id' => $appointment->branch_id, 'entity_type' => 'appointment', 'entity_id' => $appointment->id];

            if ($from === null && in_array($to, [AppointmentFlow::PENDING, AppointmentFlow::CONFIRMED], true)) {
                if ($appointment->starts_at->lte(now()->addHour())) {
                    return;
                }

                self::queue($tenant, 'booking_confirmation', $customer, self::appointmentVars($tenant, $appointment), $base + ['dedupe_key' => "booking:{$appointment->id}"]);

                return;
            }

            if ($byStaff && $customer instanceof Customer && $from === AppointmentFlow::PENDING && $to === AppointmentFlow::CONFIRMED && $appointment->source === 'online') {
                if ($appointment->starts_at->isFuture()) {
                    self::queue($tenant, 'appointment_confirmed', $customer, self::appointmentVars($tenant, $appointment), $base + ['dedupe_key' => "confirmed:{$appointment->id}"]);
                }

                return;
            }

            if ($to === AppointmentFlow::CANCELLED && $from !== $to) {
                if ($appointment->starts_at->isPast()) {
                    return;
                }

                self::cancelPendingFor($tenant->id, $appointment->id);
                self::queue($tenant, 'appointment_cancelled', $customer, self::appointmentVars($tenant, $appointment), $base + ['dedupe_key' => "cancel:{$appointment->id}"]);

                return;
            }

            if ($from !== null && $from === $to && in_array($to, AppointmentFlow::RESCHEDULABLE, true)) {
                self::queue($tenant, 'appointment_rescheduled', $customer, self::appointmentVars($tenant, $appointment), $base + ['dedupe_key' => "move:{$appointment->id}:" . $appointment->starts_at->timestamp]);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function cancelPendingFor(string $tenantId, string $appointmentId): void
    {
        DB::table('messages')->where('tenant_id', $tenantId)->where('entity_type', 'appointment')->where('entity_id', $appointmentId)
            ->where('kind', 'reminder')->whereIn('status', ['scheduled', 'queued'])
            ->update(['status' => 'cancelled', 'error' => 'La cita se canceló antes del envío.', 'updated_at' => now()]);
    }

    public static function receipt(Tenant $tenant, object $sale, ?User $user = null, bool $force = false): ?object
    {
        try {
            if (!$sale->customer_id) {
                return null;
            }

            $customer = Customer::find($sale->customer_id);
            $invoice = Invoicing::ofSale($sale->id);
            $lines = DB::table('sale_items')->where('sale_id', $sale->id)->get(['description', 'quantity', 'total']);
            $currency = $sale->currency ?? Currency::of($tenant);

            return self::queue($tenant, 'receipt', $customer, [
                'Detalle'     => $lines->map(fn ($l) => '• ' . ((float) $l->quantity > 1 ? (int) $l->quantity . ' × ' : '') . $l->description . ': ' . Currency::format((float) $l->total, $currency))->implode("\n"),
                'Monto'       => Currency::format((float) $sale->total, $currency),
                'Comprobante' => $invoice ? sprintf('%s-%08d', $invoice->serie, $invoice->number) . ($invoice->simulated ? ' (comprobante de prueba: no se envió a SUNAT y no tiene validez tributaria)' : '') : $sale->code,
            ], [
                'branch_id'   => $sale->branch_id,
                'entity_type' => 'sale',
                'entity_id'   => $sale->id,
                'dedupe_key'  => $force ? null : "receipt:{$sale->id}",
                'user'        => $user,
                'force'       => $force,
            ]);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    public static function packageLow(Tenant $tenant, object $package): void
    {
        $left = (int) DB::table('customer_package_items')->where('customer_package_id', $package->id)->selectRaw('sum(sessions_total - sessions_used) as left_count')->value('left_count');

        if ($left !== 1) {
            return;
        }

        Notifier::packageAlert($tenant, $package, 'low', 1);

        $customer = Customer::find($package->customer_id);
        $expires = Carbon::parse($package->expires_at)->setTimezone($tenant->zone());

        self::queue($tenant, 'package_low', $customer, ['Paquete' => $package->name, 'Vence' => self::longDate($expires)], [
            'entity_type' => 'package', 'entity_id' => $package->id, 'dedupe_key' => "pkglow:{$package->id}",
        ]);
    }

    public static function walkinTicket(Tenant $tenant, object $entry, ?array $estimate): ?object
    {
        $customer = $entry->customer_id ? Customer::find($entry->customer_id) : null;

        if (!$customer) {
            return null;
        }

        $ahead = max(0, (int) ($estimate['position'] ?? 1) - 1);

        return self::queue($tenant, 'walkin_ticket', $customer, [
            'Turno'    => (string) $entry->ticket,
            'Servicio' => (string) (DB::table('services')->where('id', $entry->service_id)->value('name') ?? ''),
            'Sede'     => (string) (DB::table('branches')->where('id', $entry->branch_id)->value('name') ?? ''),
            'Delante'  => $ahead === 0 ? 'nadie' : ($ahead === 1 ? '1 persona' : "{$ahead} personas"),
            'Espera'   => (string) max(0, (int) ($estimate['wait_minutes'] ?? 0)),
        ], [
            'branch_id' => $entry->branch_id, 'entity_type' => 'walkin', 'entity_id' => $entry->id, 'dedupe_key' => "walkin:{$entry->id}",
        ]);
    }

    public static function waitlistSlot(Tenant $tenant, Appointment $appointment, ?\App\Models\WaitlistEntry $only = null): void
    {
        try {
            if (!$appointment->starts_at->isFuture()) {
                return;
            }

            $vars = array_intersect_key(self::appointmentVars($tenant, $appointment), array_flip(['Servicio', 'Fecha', 'Hora', 'Profesional', 'Sede', 'Empresa']));
            $entries = $only ? collect([$only->loadMissing(['customer', 'service'])]) : Waitlist::matching($tenant, $appointment)->with(['customer', 'service'])->limit(20)->get();

            foreach ($entries as $entry) {
                self::queue($tenant, 'waitlist_slot', $entry->customer, ['Servicio' => $entry->service?->name ?? $vars['Servicio']] + $vars, [
                    'branch_id' => $appointment->branch_id, 'entity_type' => 'waitlist', 'entity_id' => $entry->id,
                    'dedupe_key' => "waitlist:{$entry->id}:{$appointment->id}:" . $appointment->starts_at->timestamp,
                ]);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function waitlistNotice(Tenant $tenant, \App\Models\WaitlistEntry $entry, ?User $user): array
    {
        $entry->loadMissing(['customer', 'service', 'branch', 'professional']);
        $day = Waitlist::slots($tenant, $entry, 1)['days'][0] ?? null;
        $group = $day['groups'][0] ?? null;

        if (!$day || !$group) {
            return ['sent' => false, 'blocked' => true, 'message' => 'No hay horarios libres que le sirvan en las próximas 3 semanas, así que no se le envió nada. Vuelve a intentarlo cuando se libere uno.'];
        }

        $timezone = AppointmentScheduler::timezone($entry->branch, $tenant);
        $message = self::queue($tenant, 'waitlist_slot', $entry->customer, [
            'Servicio'    => $entry->service?->name ?? '',
            'Fecha'       => self::longDate(Carbon::parse($day['date'], $timezone)),
            'Hora'        => Packages::hour($group['slots'][0]),
            'Sede'        => $entry->branch?->name ?? '',
            'Profesional' => $group['professional']['display_name'] ?? '',
        ], ['force' => true, 'user' => $user, 'branch_id' => $entry->branch_id, 'entity_type' => 'waitlist', 'entity_id' => $entry->id]);

        return self::noticeResult($message);
    }

    public static function recallNotice(Tenant $tenant, \App\Models\Recall $recall, ?User $user): array
    {
        $recall->loadMissing('customer');
        $message = self::queue($tenant, 'recall_due', $recall->customer, [
            'Control' => $recall->label ?: 'control',
            'Fecha'   => self::longDate(Carbon::parse($recall->due_date->format('Y-m-d'), $tenant->zone())),
        ], ['force' => true, 'user' => $user, 'entity_type' => 'recall', 'entity_id' => $recall->id]);

        return self::noticeResult($message);
    }

    private static function noticeResult(?object $message): array
    {
        if (!$message) {
            return ['sent' => false, 'message' => 'No se pudo preparar el aviso. Inténtalo otra vez.'];
        }

        if (($message->status ?? '') === 'not_sent') {
            return ['sent' => false, 'message' => 'Se marcó como avisado, pero el mensaje no salió: ' . lcfirst(preg_replace('/^No enviado:\s*/u', '', (string) ($message->error ?: 'no se pudo enviar.')))];
        }

        $channel = match ($message->channel ?? 'email') { 'whatsapp' => 'por WhatsApp', 'sms' => 'por SMS', default => 'por correo' };

        return ['sent' => true, 'channel' => $message->channel ?? 'email', 'message' => "Se le envió el aviso {$channel}."];
    }

    public static function portalUrl(): string
    {
        return rtrim((string) config('app.frontend_url'), '/') . '/login';
    }

    public static function quoteSent(Tenant $tenant, object $quote, ?User $user, bool $again = false): ?object
    {
        $customer = Customer::find($quote->customer_id);

        if (!$customer) {
            return null;
        }

        return self::queue($tenant, 'quote_sent', $customer, [
            'Presupuesto' => "{$quote->title} ({$quote->code})",
            'Monto'       => Currency::format((float) $quote->total, Currency::of($tenant)),
            'Vence'       => $quote->valid_until ? self::longDate(Carbon::parse($quote->valid_until, $tenant->zone())) : 'sin fecha de vencimiento',
            'Portal'      => self::portalUrl(),
        ], ['branch_id' => $quote->branch_id, 'entity_type' => 'quote', 'entity_id' => $quote->id, 'dedupe_key' => $again ? "quote-resent:{$quote->id}:" . now()->format('YmdHisu') : "quote-sent:{$quote->id}:" . substr((string) $quote->updated_at, 0, 19), 'user' => $user, 'force' => $again]);
    }

    public static function transferReviewed(object $voucher, ?User $user): void
    {
        try {
            $customer = $voucher->customer_id ? Customer::find($voucher->customer_id) : null;
            $link = DB::table('payment_links')->where('id', $voucher->payment_link_id)->first();
            $tenant = Tenant::find($voucher->tenant_id);

            if (!$customer || !$link || !$tenant) {
                return;
            }

            $sale = $link->sale_id ? DB::table('sales')->where('id', $link->sale_id)->value('code') : null;
            $approved = $voucher->status === 'approved';

            self::queue($tenant, $approved ? 'transfer_approved' : 'transfer_rejected', $customer, [
                'Detalle' => $link->description ?? ($sale ? "la venta {$sale}" : 'tu compra'),
                'Monto'   => Currency::format((float) $voucher->amount, $voucher->currency ?: Currency::of($tenant)),
                'Motivo'  => (string) ($voucher->reason ?? ''),
                'Link'    => PaymentLinks::url($link->token),
            ], ['branch_id' => $voucher->branch_id, 'entity_type' => 'payment_voucher', 'entity_id' => $voucher->id, 'dedupe_key' => 'voucher-' . ($approved ? 'ok' : 'no') . ":{$voucher->id}", 'user' => $user]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function packageBought(Tenant $tenant, object $package): void
    {
        $customer = Customer::find($package->customer_id);

        if (!$customer) {
            return;
        }

        $sessions = (int) DB::table('customer_package_items')->where('customer_package_id', $package->id)->sum('sessions_total');
        $conditions = is_string($package->conditions) ? (json_decode($package->conditions, true) ?: []) : (array) $package->conditions;

        self::queue($tenant, 'package_bought', $customer, [
            'Paquete'     => $package->name,
            'Sesiones'    => Packages::sessions($sessions),
            'Vence'       => self::longDate(Carbon::parse($package->expires_at)->setTimezone($tenant->zone())),
            'Condiciones' => (string) ($conditions['terms_text'] ?? ''),
            'Portal'      => self::portalUrl(),
        ], ['branch_id' => $package->branch_id, 'entity_type' => 'package', 'entity_id' => $package->id, 'dedupe_key' => "package-bought:{$package->id}"]);
    }

    public static function portalAccess(Tenant $tenant, Customer $customer, ?User $user): ?object
    {
        return self::queue($tenant, 'portal_access', $customer, [
            'Portal' => rtrim((string) config('app.frontend_url'), '/') . '/login',
            'Correo' => $customer->email,
        ], ['entity_type' => 'customer', 'entity_id' => $customer->id, 'user' => $user]);
    }

    public static function generate(Tenant $tenant, bool $force = false): void
    {
        try {
            if ((!self::emailReady($tenant->id) && !(WhatsApp::connected($tenant->id) && WhatsApp::channel($tenant) !== 'email') && !Sms::connected($tenant->id)) || (!$force && !Cache::add(TenantKeys::for($tenant->id, 'messaging-generate'), 1, 300))) {
                return;
            }

            $settings = self::settings($tenant->id);
            $timezone = $tenant->zone();

            if ($settings['reminder']['enabled']) {
                $windows = [['key' => 'reminder', 'hours' => max(1, (int) ($settings['reminder']['options']['hours'] ?? 24))]];

                if (!empty($settings['reminder']['options']['second'])) {
                    $windows[] = ['key' => 'reminder2', 'hours' => 2];
                }

                foreach ($windows as $window) {
                    Appointment::where('tenant_id', $tenant->id)
                        ->whereIn('status', [AppointmentFlow::PENDING, AppointmentFlow::CONFIRMED])
                        ->where('starts_at', '>', now()->toIso8601String())
                        ->where('starts_at', '<=', now()->addHours($window['hours'])->toIso8601String())
                        ->whereRaw('created_at < starts_at - make_interval(hours => ?)', [$window['hours']])
                        ->with(['customer', 'service', 'professional', 'branch'])
                        ->limit(300)
                        ->get()
                        ->each(fn (Appointment $a) => self::queue($tenant, 'reminder', $a->customer, self::appointmentVars($tenant, $a), [
                            'branch_id' => $a->branch_id, 'entity_type' => 'appointment', 'entity_id' => $a->id,
                            'dedupe_key' => "{$window['key']}:{$a->id}:" . $a->starts_at->timestamp,
                        ]));
                }
            }

            $days = max(1, (int) ($settings['package_expiring']['options']['days'] ?? 7));

            foreach (DB::table('customer_packages')->where('tenant_id', $tenant->id)->where('status', 'active')
                ->where('expires_at', '>', now()->toIso8601String())->where('expires_at', '<=', now()->addDays($days)->toIso8601String())->limit(300)->get() as $package) {
                $left = (int) DB::table('customer_package_items')->where('customer_package_id', $package->id)->selectRaw('sum(sessions_total - sessions_used) as left_count')->value('left_count');

                if ($left <= 0) {
                    continue;
                }

                Notifier::packageAlert($tenant, $package, 'expiring', $left, Carbon::parse($package->expires_at)->setTimezone($timezone));

                if (!$settings['package_expiring']['enabled']) {
                    continue;
                }

                self::queue($tenant, 'package_expiring', Customer::find($package->customer_id), [
                    'Paquete'  => $package->name,
                    'Sesiones' => Packages::sessions($left),
                    'Vence'    => self::longDate(Carbon::parse($package->expires_at)->setTimezone($timezone)),
                ], ['entity_type' => 'package', 'entity_id' => $package->id, 'dedupe_key' => "pkgexp:{$package->id}:" . Carbon::parse($package->expires_at)->format('Ymd')]);
            }

            if ($settings['membership_expiring']['enabled'] && Memberships::enabled($tenant)) {
                $days = max(1, (int) ($settings['membership_expiring']['options']['days'] ?? 7));
                $today = now($timezone)->startOfDay();

                foreach (DB::table('memberships')->where('tenant_id', $tenant->id)->where('status', 'active')
                    ->whereBetween('ends_at', [$today->toDateString(), $today->copy()->addDays($days)->toDateString()])->limit(300)->get() as $membership) {
                    self::queue($tenant, 'membership_expiring', Customer::find($membership->customer_id), [
                        'Membresía' => $membership->name,
                        'Vence'     => self::longDate(Carbon::parse($membership->ends_at, $timezone)),
                    ], ['branch_id' => $membership->branch_id, 'entity_type' => 'membership', 'entity_id' => $membership->id, 'dedupe_key' => "memexp:{$membership->id}:" . Carbon::parse($membership->ends_at)->format('Ymd')]);
                }
            }

            if ($settings['recall_due']['enabled']) {
                $days = max(0, (int) ($settings['recall_due']['options']['days'] ?? Recalls::noticeDays($tenant)));
                $today = now($timezone)->startOfDay();

                foreach (\App\Models\Recall::where('tenant_id', $tenant->id)->whereIn('status', \App\Models\Recall::OPEN)
                    ->whereBetween('due_date', [$today->format('Y-m-d'), $today->copy()->addDays($days)->format('Y-m-d')])
                    ->whereNotExists(fn ($c) => $c->select(DB::raw(1))->from('customer_consents as cc')->whereColumn('cc.customer_id', 'recalls.customer_id')->where('cc.channel', 'email')->where('cc.granted', false))
                    ->with('customer')->limit(300)->get() as $recall) {
                    self::queue($tenant, 'recall_due', $recall->customer, [
                        'Control' => $recall->label ?: 'control',
                        'Fecha'   => self::longDate(Carbon::parse($recall->due_date, $timezone)),
                    ], ['entity_type' => 'recall', 'entity_id' => $recall->id, 'dedupe_key' => "recall:{$recall->id}"]);
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
