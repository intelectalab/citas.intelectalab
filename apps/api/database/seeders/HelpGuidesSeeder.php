<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class HelpGuidesSeeder extends Seeder
{
    public const CATEGORY = 'Primeros pasos';

    public static function guides(): array
    {
        return [
            [
                'slug'    => 'primeros-pasos-administrador',
                'title'   => 'Primeros pasos para el administrador',
                'summary' => 'Lo que conviene dejar listo el primer día para que el equipo pueda trabajar.',
                'roles'   => ['owner'],
                'link'    => '/companies',
                'body'    => '<p>Como administrador puedes ver y cambiar todo. Te recomendamos seguir este orden la primera vez:</p>'
                    . '<ol>'
                    . '<li><strong>Datos de la empresa</strong> (menú <strong>Empresa</strong>): nombre comercial, RUC, logo, colores y el texto de la política de privacidad que verán tus clientes.</li>'
                    . '<li><strong>Sedes</strong> (menú <strong>Sucursales</strong>): dirección, teléfono y horario de atención de cada local.</li>'
                    . '<li><strong>Servicios</strong>: nombre, duración, precio y si se pueden reservar en línea.</li>'
                    . '<li><strong>Equipo</strong>: registra a cada profesional, sus servicios y su horario en <strong>Horarios del equipo</strong>.</li>'
                    . '<li><strong>Usuarios y roles</strong>: invita a recepción, caja y profesionales. Cada rol ve solo lo que necesita.</li>'
                    . '<li><strong>Reglas del negocio</strong> (en <strong>Configuración</strong>): adelantos, cancelaciones tardías, recordatorios y lo que se cobra si alguien no asiste.</li>'
                    . '<li><strong>Página de reservas</strong>: comparte el enlace con tus clientes y en tus redes.</li>'
                    . '</ol>'
                    . '<p>Si ya tenías clientes en otro sistema o en Excel, súbelos desde <strong>Clientes → Importar</strong>. Cada mes revisa <strong>Reportes</strong> y la <strong>Auditoría</strong> para ver quién hizo cada cambio.</p>',
            ],
            [
                'slug'    => 'primeros-pasos-gerente',
                'title'   => 'Primeros pasos para el gerente de sede',
                'summary' => 'Cómo llevar el día a día de tu sede: agenda, equipo, caja y resultados.',
                'roles'   => ['manager'],
                'link'    => '/agenda',
                'body'    => '<p>Ves y manejas la información de tu sede. Una rutina sencilla para cada día:</p>'
                    . '<ol>'
                    . '<li><strong>Al abrir</strong>: revisa la <strong>Agenda</strong> del día y confirma las citas pendientes. Si falta alguien del equipo, registra su ausencia en <strong>Bloqueos y ausencias</strong> para que no le entren citas.</li>'
                    . '<li><strong>Durante el día</strong>: atiende la <strong>Cola sin cita</strong> y la <strong>Lista de espera</strong>; cuando se libera un horario, el sistema avisa a quienes esperan.</li>'
                    . '<li><strong>Caja</strong>: verifica que cada cajero abra su caja con el monto inicial. Al cierre, revisa los arqueos con diferencia y apruébalos o pide la explicación.</li>'
                    . '<li><strong>Al terminar la semana</strong>: mira <strong>Reportes</strong> (ingresos, asistencia, servicios más vendidos) y <strong>Comisiones</strong> para aprobar lo que corresponde a cada profesional.</li>'
                    . '</ol>'
                    . '<p>Puedes ajustar servicios, horarios del equipo y usuarios de tu sede. Los cambios de reglas de toda la empresa los hace el administrador.</p>',
            ],
            [
                'slug'    => 'primeros-pasos-recepcion',
                'title'   => 'Primeros pasos para recepción',
                'summary' => 'Agendar, recibir a quien llega, cobrar y avisar a los clientes.',
                'roles'   => ['reception'],
                'link'    => '/agenda',
                'body'    => '<p>Recepción es el primer contacto con el cliente. Estos son los pasos de cada atención:</p>'
                    . '<ol>'
                    . '<li><strong>Agendar</strong>: en la <strong>Agenda</strong>, elige el horario libre, busca al cliente (o regístralo con nombre, documento y celular) y el servicio.</li>'
                    . '<li><strong>Confirmar</strong>: un día antes el sistema envía el recordatorio. Si el cliente responde por teléfono, marca la cita como confirmada.</li>'
                    . '<li><strong>Recibir</strong>: cuando el cliente llega, marca <strong>Llegó</strong>. Si viene sin cita, anótalo en la <strong>Cola sin cita</strong>.</li>'
                    . '<li><strong>Cobrar</strong>: desde la cita o en <strong>Punto de venta</strong>. Revisa que tu caja esté abierta antes del primer cobro.</li>'
                    . '<li><strong>Reprogramar o cancelar</strong>: abre la cita y elige la acción; escribe el motivo. Si es tarde, el sistema aplica la regla de la empresa.</li>'
                    . '</ol>'
                    . '<p>Recepción no elimina registros ni devuelve dinero: si hace falta, pídeselo al gerente o al administrador.</p>',
            ],
            [
                'slug'    => 'primeros-pasos-caja',
                'title'   => 'Primeros pasos para caja',
                'summary' => 'Abrir la caja, cobrar, entregar comprobantes y cerrar el día.',
                'roles'   => ['cashier'],
                'link'    => '/cash',
                'body'    => '<p>Tu trabajo es que cada cobro quede registrado y que la caja cuadre al final del día:</p>'
                    . '<ol>'
                    . '<li><strong>Abrir la caja</strong> (menú <strong>Caja</strong>): escribe el monto con el que empiezas.</li>'
                    . '<li><strong>Cobrar</strong>: desde la cita ya atendida o en <strong>Punto de venta</strong>. Elige el medio de pago (efectivo, tarjeta, Yape o Plin, transferencia) y, si es efectivo, el monto recibido para calcular el vuelto.</li>'
                    . '<li><strong>Comprobante</strong>: elige boleta o factura. Para factura necesitas el RUC del cliente.</li>'
                    . '<li><strong>Cerrar la caja</strong>: cuenta el efectivo y escribe el monto. Si hay diferencia, explica el motivo; el gerente la revisará.</li>'
                    . '</ol>'
                    . '<p>Puedes ver la agenda y los clientes, pero no cambiarlos. Las anulaciones y devoluciones las aprueba el gerente.</p>',
            ],
            [
                'slug'    => 'primeros-pasos-profesional',
                'title'   => 'Primeros pasos para el profesional',
                'summary' => 'Ver tus citas, atender, llenar la ficha y revisar tus comisiones.',
                'roles'   => ['professional'],
                'link'    => '/agenda',
                'body'    => '<p>Ves solo tus propias citas y tus clientes atendidos:</p>'
                    . '<ol>'
                    . '<li><strong>Tu día</strong>: en <strong>Inicio</strong> y en la <strong>Agenda</strong> ves quién viene y a qué hora.</li>'
                    . '<li><strong>Atender</strong>: al empezar, marca la cita <strong>En atención</strong>; al terminar, <strong>Atendida</strong>.</li>'
                    . '<li><strong>Ficha de atención</strong>: si tu servicio la usa, llénala y fírmala antes de terminar. Una ficha firmada ya no se edita: si necesitas corregir, agrega una adenda.</li>'
                    . '<li><strong>Controles</strong>: si el cliente debe volver, deja el control en <strong>Controles y seguimiento</strong> para que recepción lo agende.</li>'
                    . '<li><strong>Ausencias</strong>: registra tus permisos en <strong>Bloqueos y ausencias</strong> para que no te agenden en esas horas.</li>'
                    . '</ol>'
                    . '<p>Tus fichas son privadas: solo tú y quien tenga permiso para ver todas las fichas pueden leerlas.</p>',
            ],
            [
                'slug'    => 'primeros-pasos-portal-cliente',
                'title'   => 'Primeros pasos en tu portal',
                'summary' => 'Reserva, confirma o cambia tus citas y revisa tus datos.',
                'roles'   => ['customer'],
                'link'    => null,
                'body'    => '<p>En tu portal puedes hacer sin llamar:</p>'
                    . '<ol>'
                    . '<li><strong>Reservar</strong>: elige el servicio, el profesional (o cualquiera disponible), el día y la hora.</li>'
                    . '<li><strong>Confirmar tu cita</strong>: en <strong>Inicio</strong> verás tu próxima cita con el botón para confirmar asistencia.</li>'
                    . '<li><strong>Reprogramar o cancelar</strong>: desde <strong>Mis citas</strong>, dentro del plazo que permite el negocio.</li>'
                    . '<li><strong>Paquetes, membresías y beneficios</strong>: revisa cuántas sesiones o puntos te quedan.</li>'
                    . '<li><strong>Mis datos</strong>: actualiza tu celular y correo, cambia tu contraseña y elige qué mensajes quieres recibir.</li>'
                    . '</ol>'
                    . '<p>Tus datos personales los trata el negocio solo para atenderte. Puedes pedir que los corrijan o eliminen desde <strong>Mis datos</strong>.</p>',
            ],
        ];
    }

    public function run(): void
    {
        if (!Schema::hasTable('help_articles')) {
            return;
        }

        $hasRoles = Schema::hasColumn('help_articles', 'roles');

        foreach (self::guides() as $order => $guide) {
            if (DB::table('help_articles')->where('slug', $guide['slug'])->exists()) {
                continue;
            }

            DB::table('help_articles')->insert(array_filter([
                'id'         => (string) Str::uuid(),
                'slug'       => $guide['slug'],
                'title'      => $guide['title'],
                'category'   => self::CATEGORY,
                'summary'    => $guide['summary'],
                'body'       => $guide['body'],
                'link'       => $guide['link'],
                'roles'      => $hasRoles ? json_encode($guide['roles']) : null,
                'is_active'  => true,
                'sort_order' => $order,
                'created_at' => now(),
                'updated_at' => now(),
            ], fn ($value) => $value !== null));
        }
    }
}
