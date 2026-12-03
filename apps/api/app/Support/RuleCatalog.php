<?php

namespace App\Support;

use App\Models\Tenant;
use App\Models\TenantSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RuleCatalog
{
    public const GROUPS = [
        'agenda'     => 'Agenda',
        'booking'    => 'Reserva en línea',
        'cancel'     => 'Cancelaciones e inasistencias',
        'reminders'  => 'Recordatorios',
        'pos'        => 'Ventas y caja',
        'invoice'    => 'Comprobantes',
        'commission' => 'Comisiones',
        'loyalty'    => 'Puntos, paquetes y membresías',
        'inventory'  => 'Inventario',
        'crm'        => 'Clientes',
        'records'    => 'Fichas y controles',
        'rubro'      => 'Según el rubro',
        'growth'     => 'Presupuestos, encuestas y asistente',
        'security'   => 'Seguridad',
    ];

    public const RULES = [
        'agenda.slot_interval' => ['group' => 'agenda', 'type' => 'select', 'def' => 15, 'label' => 'Cada cuántos minutos se ofrece un horario (min)', 'desc' => 'Por ejemplo, cada 15 minutos: 9:00, 9:15, 9:30…'],
        'agenda.respect_buffers' => ['group' => 'agenda', 'type' => 'bool', 'def' => true, 'label' => 'Respetar tiempos de preparación y limpieza', 'desc' => 'Los minutos antes/después del servicio bloquean al profesional y a la sala.'],
        'agenda.check_resources' => ['group' => 'agenda', 'type' => 'bool', 'def' => true, 'label' => 'Validar salas y equipos', 'desc' => 'Una cita solo se agenda si hay una sala libre de las marcadas en el servicio. Si se apaga, la cita se agenda igual y se le pone una sala libre si la hay.'],
        'agenda.allow_override' => ['group' => 'agenda', 'type' => 'bool', 'def' => true, 'label' => 'Permitir agendar fuera de horario con autorización', 'desc' => 'Quien tenga ese permiso puede agendar una cita fuera de horario escribiendo el motivo (nunca encima de otra cita).'],
        'agenda.require_confirmation' => ['group' => 'agenda', 'type' => 'bool', 'def' => true, 'label' => 'Las citas internas nacen pendientes de confirmar', 'desc' => 'Si se desactiva, las citas creadas en recepción nacen confirmadas.'],
        'agenda.checkin_step' => ['group' => 'agenda', 'type' => 'bool', 'def' => true, 'label' => 'Registrar la llegada del cliente', 'desc' => 'Agrega los estados «Llegó» y «En atención» antes de completar.'],
        'agenda.client_overlap' => ['group' => 'agenda', 'type' => 'bool', 'def' => true, 'label' => 'Impedir citas superpuestas del mismo cliente', 'desc' => 'Un cliente no puede tener dos citas que se crucen (salvo que se agenden encadenadas una tras otra).'],
        'agenda.waitlist_auto' => ['group' => 'agenda', 'type' => 'bool', 'def' => true, 'label' => 'Avisar a la lista de espera al liberarse un horario', 'desc' => 'Al cancelar o reprogramar, se notifica a quienes esperan ese servicio y fecha.'],
        'booking.enabled' => ['group' => 'booking', 'type' => 'bool', 'def' => true, 'label' => 'Reserva en línea encendida', 'desc' => 'Página de reservas, botón para tu web y código QR.'],
        'booking.min_lead_minutes' => ['group' => 'booking', 'type' => 'number', 'def' => 60, 'label' => 'Anticipación mínima (min)', 'desc' => 'No se ofrecen horarios que empiecen antes de este margen.', 'min' => 0, 'max' => 2880],
        'booking.max_days_ahead' => ['group' => 'booking', 'type' => 'number', 'def' => 45, 'label' => 'Días máximos de anticipación', 'desc' => 'Hasta cuántos días adelante puede reservar el cliente.', 'min' => 1, 'max' => 365],
        'booking.choose_professional' => ['group' => 'booking', 'type' => 'bool', 'def' => true, 'label' => 'El cliente puede elegir profesional', 'desc' => 'Si se desactiva, el sistema asigna al primero disponible.'],
        'booking.auto_confirm' => ['group' => 'booking', 'type' => 'bool', 'def' => false, 'label' => 'Confirmar solas las reservas en línea', 'desc' => 'Si está desactivado, la reserva queda pendiente hasta que el cliente confirme o recepción la confirme.'],
        'booking.require_deposit' => ['group' => 'booking', 'type' => 'bool', 'def' => true, 'label' => 'Cobrar adelanto al reservar', 'desc' => 'Exige un pago parcial en línea para reservar servicios marcados con adelanto.'],
        'booking.deposit_percent' => ['group' => 'booking', 'type' => 'number', 'def' => 30, 'label' => 'Porcentaje de adelanto (%)', 'desc' => 'Sobre el precio del servicio.', 'min' => 0, 'max' => 100],
        'booking.dedupe_clients' => ['group' => 'booking', 'type' => 'bool', 'def' => true, 'label' => 'Reconocer clientes existentes por celular o documento', 'desc' => 'Evita fichas duplicadas cuando un cliente reserva en línea. Si se apaga, un celular ya registrado no une fichas (por ejemplo, una mamá y su hijo con el mismo celular); el documento sí, porque no se puede repetir.'],
        'booking.ask_email' => ['group' => 'booking', 'type' => 'bool', 'def' => false, 'label' => 'Pedir correo al reservar en línea', 'desc' => 'Si se apaga, el correo queda opcional: basta con el nombre y el celular. Sin correo, el cliente no recibe avisos por correo ni entra al portal hasta que recepción lo registre.'],
        'booking.ask_document' => ['group' => 'booking', 'type' => 'bool', 'def' => false, 'label' => 'Pedir documento al reservar en línea', 'desc' => 'Si se apaga, el documento queda opcional. Si la boleta pide DNI desde cierto monto, se pide en caja al cobrar.'],
        'cancel.client_allowed' => ['group' => 'cancel', 'type' => 'bool', 'def' => true, 'label' => 'El cliente puede cancelar desde el portal', 'desc' => ''],
        'cancel.window_hours' => ['group' => 'cancel', 'type' => 'number', 'def' => 12, 'label' => 'Cancelación sin penalidad hasta (h antes)', 'desc' => 'Después de este plazo el cliente ya no puede cancelar en línea y el adelanto no se devuelve.', 'min' => 0, 'max' => 168],
        'cancel.require_reason' => ['group' => 'cancel', 'type' => 'bool', 'def' => true, 'label' => 'Motivo obligatorio al cancelar', 'desc' => ''],
        'reschedule.max_times' => ['group' => 'cancel', 'type' => 'number', 'def' => 2, 'label' => 'Reprogramaciones máximas del cliente por cita', 'desc' => '0 = el cliente no puede reprogramar en línea.', 'min' => 0, 'max' => 10],
        'noshow.grace_minutes' => ['group' => 'cancel', 'type' => 'number', 'def' => 15, 'label' => 'Minutos de espera antes de marcar «No asistió»', 'desc' => 'No se puede marcar «No asistió» antes de que pasen estos minutos desde la hora de la cita.', 'min' => 0, 'max' => 120],
        'noshow.block_after' => ['group' => 'cancel', 'type' => 'number', 'def' => 3, 'label' => 'Pedir adelanto a quien faltó varias veces', 'desc' => 'Desde cuántas faltas el cliente debe pagar un adelanto para reservar en línea. 0 = no se pide.', 'min' => 0, 'max' => 10],
        'noshow.fee_percent' => ['group' => 'cancel', 'type' => 'number', 'def' => 0, 'label' => 'Cargo por no asistir (% del servicio)', 'desc' => 'Al marcar «No asistió» queda una deuda en la cuenta del cliente (se le resta el adelanto que ya pagó). 0 = sin cargo. Se puede perdonar.', 'min' => 0, 'max' => 100],
        'cancel.late_fee_percent' => ['group' => 'cancel', 'type' => 'number', 'def' => 0, 'label' => 'Cargo por cancelar tarde (% del servicio)', 'desc' => 'Si la cita se cancela cuando ya pasó el plazo para cancelar sin costo, queda una deuda en la cuenta del cliente. 0 = sin cargo.', 'min' => 0, 'max' => 100],
        'noshow.keep_deposit' => ['group' => 'cancel', 'type' => 'bool', 'def' => true, 'label' => 'Quedarse con el adelanto si no asiste', 'desc' => 'El adelanto pagado queda como penalidad. Si se apaga, al marcar «No asistió» el adelanto se devuelve como cuando cancela a tiempo: saldo a favor o devolución, según lo elegido en Configuración.'],
        'reminders.enabled' => ['group' => 'reminders', 'type' => 'bool', 'def' => true, 'label' => 'Enviar recordatorios de cita', 'desc' => ''],
        'reminders.hours_before' => ['group' => 'reminders', 'type' => 'select', 'def' => 24, 'label' => 'Primer recordatorio (h antes)', 'desc' => ''],
        'reminders.second' => ['group' => 'reminders', 'type' => 'bool', 'def' => true, 'label' => 'Segundo recordatorio 2 h antes', 'desc' => ''],
        'reminders.channel' => ['group' => 'reminders', 'type' => 'select', 'def' => 'whatsapp', 'label' => 'Canal preferente', 'desc' => 'Si el cliente no aceptó ese canal, se usa el siguiente con consentimiento.'],
        'pos.require_open_cash' => ['group' => 'pos', 'type' => 'bool', 'def' => true, 'label' => 'Exigir caja abierta para cobrar en efectivo', 'desc' => ''],
        'pos.prices_include_tax' => ['group' => 'pos', 'type' => 'bool', 'def' => true, 'label' => 'Precios incluyen IGV', 'desc' => 'El IGV se desglosa del precio de venta.'],
        'pos.tax_rate' => ['group' => 'pos', 'type' => 'number', 'def' => 18, 'label' => 'Tasa de IGV (%)', 'desc' => '', 'min' => 0, 'max' => 30],
        'pos.tips_enabled' => ['group' => 'pos', 'type' => 'bool', 'def' => true, 'label' => 'Permitir propinas', 'desc' => 'La propina es para el profesional y no paga IGV.'],
        'pos.max_discount' => ['group' => 'pos', 'type' => 'number', 'def' => 15, 'label' => 'Descuento máximo sin autorización (%)', 'desc' => 'Un descuento mayor necesita el permiso de descuentos altos o la autorización de quien lo tenga.', 'min' => 0, 'max' => 100],
        'pos.partial_payments' => ['group' => 'pos', 'type' => 'bool', 'def' => true, 'label' => 'Permitir pagos parciales', 'desc' => 'La venta queda con saldo pendiente en la ficha del cliente.'],
        'pos.refund_days' => ['group' => 'pos', 'type' => 'number', 'def' => 7, 'label' => 'Plazo para devoluciones (días)', 'desc' => '', 'min' => 0, 'max' => 90],
        'cash.tolerance' => ['group' => 'pos', 'type' => 'number', 'def' => 5, 'label' => 'Tolerancia de diferencia en arqueo (S/)', 'desc' => 'Diferencias mayores exigen justificación y quedan para aprobación.', 'min' => 0, 'max' => 500],
        'invoice.auto_issue' => ['group' => 'invoice', 'type' => 'bool', 'def' => true, 'label' => 'Emitir comprobante al cobrar el total', 'desc' => 'Al quedar pagada la venta, sale sola la boleta, factura o nota de venta. Si se apaga, la venta queda pagada sin comprobante y se emite después con «Emitir comprobante».'],
        'invoice.default_type' => ['group' => 'invoice', 'type' => 'select', 'def' => 'boleta', 'label' => 'Comprobante por defecto', 'desc' => 'Factura exige RUC del cliente.'],
        'invoice.boleta_dni_from' => ['group' => 'invoice', 'type' => 'number', 'def' => 700, 'label' => 'Boleta: DNI obligatorio desde (S/)', 'desc' => 'Referencial; validar con el área contable.', 'min' => 0, 'max' => 5000],
        'commission.base' => ['group' => 'commission', 'type' => 'select', 'def' => 'neto', 'label' => 'Base de cálculo', 'desc' => 'Neto = después de descuentos y sin IGV.'],
        'commission.on_products' => ['group' => 'commission', 'type' => 'bool', 'def' => true, 'label' => 'Comisionar venta de productos', 'desc' => ''],
        'commission.on_package_use' => ['group' => 'commission', 'type' => 'bool', 'def' => true, 'label' => 'Comisionar sesiones consumidas de paquetes', 'desc' => 'Se comisiona al consumir la sesión, sobre su valor proporcional.'],
        'commission.auto_approve' => ['group' => 'commission', 'type' => 'bool', 'def' => false, 'label' => 'Aprobar comisiones automáticamente', 'desc' => ''],
        'loyalty.enabled' => ['group' => 'loyalty', 'type' => 'bool', 'def' => true, 'label' => 'Programa de puntos activo', 'desc' => ''],
        'loyalty.points_per_sol' => ['group' => 'loyalty', 'type' => 'number', 'def' => 1, 'label' => 'Puntos por cada S/ 1 pagado', 'desc' => '', 'min' => 0, 'max' => 20],
        'loyalty.sol_per_point' => ['group' => 'loyalty', 'type' => 'number', 'def' => 0.05, 'label' => 'Valor de canje de 1 punto (S/)', 'desc' => '', 'min' => 0, 'max' => 1],
        'loyalty.min_redeem' => ['group' => 'loyalty', 'type' => 'number', 'def' => 200, 'label' => 'Puntos mínimos para canjear', 'desc' => '', 'min' => 0, 'max' => 10000],
        'loyalty.expiry_months' => ['group' => 'loyalty', 'type' => 'number', 'def' => 12, 'label' => 'Vencimiento de puntos (meses)', 'desc' => '0 = no vencen.', 'min' => 0, 'max' => 60],
        'loyalty.vip_multiplier' => ['group' => 'loyalty', 'type' => 'number', 'def' => 2, 'label' => 'Multiplicador de puntos para VIP', 'desc' => '', 'min' => 1, 'max' => 5],
        'loyalty.tier_gold_from' => ['group' => 'loyalty', 'type' => 'number', 'def' => 3000, 'label' => 'Nivel Oro desde (S/ comprados)', 'desc' => 'Suma de las compras que dieron puntos. Debe ser mayor que el nivel Plata.', 'min' => 1, 'max' => 1000000],
        'loyalty.tier_silver_from' => ['group' => 'loyalty', 'type' => 'number', 'def' => 1200, 'label' => 'Nivel Plata desde (S/ comprados)', 'desc' => 'Por debajo de este monto, el cliente está en Bronce.', 'min' => 1, 'max' => 1000000],
        'loyalty.referral_bonus' => ['group' => 'loyalty', 'type' => 'number', 'def' => 300, 'label' => 'Bono por referido (puntos)', 'desc' => 'Se propone al registrar un referido y se puede cambiar en cada registro. Lo recibe quien recomendó, en la primera atención del nuevo cliente.', 'min' => 0, 'max' => 100000],
        'packages.allow_overdraw' => ['group' => 'loyalty', 'type' => 'bool', 'def' => false, 'label' => 'Permitir consumir paquete sin saldo', 'desc' => 'Si está desactivado, al agotarse el paquete el servicio se cobra normalmente.'],
        'membership.grace_days' => ['group' => 'loyalty', 'type' => 'number', 'def' => 5, 'label' => 'Días de gracia de membresía vencida', 'desc' => '', 'min' => 0, 'max' => 30],
        'inventory.allow_negative' => ['group' => 'inventory', 'type' => 'bool', 'def' => false, 'label' => 'Permitir stock negativo', 'desc' => ''],
        'inventory.consume_on_service' => ['group' => 'inventory', 'type' => 'bool', 'def' => true, 'label' => 'Descontar insumos al completar un servicio', 'desc' => 'Usa la receta de insumos del servicio (por ejemplo, tinte en coloración).'],
        'inventory.alert_min' => ['group' => 'inventory', 'type' => 'bool', 'def' => true, 'label' => 'Alertar stock mínimo', 'desc' => ''],
        'inventory.transfer_receipt' => ['group' => 'inventory', 'type' => 'bool', 'def' => true, 'label' => 'Transferencias en dos pasos (envío y recepción)', 'desc' => 'El stock queda «en tránsito» hasta que la sede destino confirma.'],
        'crm.inactive_days' => ['group' => 'crm', 'type' => 'number', 'def' => 60, 'label' => 'Cliente inactivo tras (días sin visita)', 'desc' => 'Dispara la automatización de recuperación.', 'min' => 15, 'max' => 365],
        'crm.vip_spend' => ['group' => 'crm', 'type' => 'number', 'def' => 1500, 'label' => 'Cliente VIP: gasto en 12 meses desde (S/)', 'desc' => '', 'min' => 0, 'max' => 100000],
        'crm.frequent_visits' => ['group' => 'crm', 'type' => 'number', 'def' => 4, 'label' => 'Cliente frecuente: visitas en 90 días', 'desc' => '', 'min' => 1, 'max' => 50],
        'crm.marketing_consent' => ['group' => 'crm', 'type' => 'bool', 'def' => true, 'label' => 'Exigir consentimiento para marketing', 'desc' => 'Las campañas excluyen a clientes sin consentimiento del canal (Ley 29733).'],
        'crm.branch_staff_all_customers' => ['group' => 'crm', 'type' => 'bool', 'def' => true, 'label' => 'Recepción ve clientes de todas las sedes', 'desc' => 'Vale para quienes trabajan en una sola sede (recepción, caja y gerente de sede). Si se apaga, ven solo los clientes de su sede, los que no tienen sede habitual y los que tienen citas en su sede. Al agendar pueden buscar a cualquiera por nombre, documento o celular.'],
        'crm.heard_from_options' => ['group' => 'crm', 'type' => 'list', 'def' => CustomerSources::FACTORY, 'label' => 'Opciones de «Cómo nos conoció»', 'desc' => 'La lista que aparece en la ficha del cliente y en la reserva en línea. Llenarla es opcional.'],
        'records.require_on_complete' => ['group' => 'records', 'type' => 'bool', 'def' => false, 'label' => 'Exigir ficha firmada para completar la atención', 'desc' => 'Solo en servicios marcados «requiere ficha». La cita no pasa a completada sin la ficha firmada.'],
        'records.lock_hours' => ['group' => 'records', 'type' => 'number', 'def' => 24, 'label' => 'Bloquear la ficha firmada tras (h)', 'desc' => 'Pasado este plazo la ficha ya no se edita: solo se agregan adendas fechadas. 0 = bloqueo inmediato al firmar.', 'min' => 0, 'max' => 720],
        'records.private_to_author' => ['group' => 'records', 'type' => 'bool', 'def' => false, 'label' => 'Fichas visibles solo para quien las escribió', 'desc' => 'Para notas confidenciales (psicología). Quien tiene permiso para ver todas las fichas las sigue viendo, y queda registrado en la auditoría.'],
        'recalls.enabled' => ['group' => 'records', 'type' => 'bool', 'def' => true, 'label' => 'Generar controles desde la ficha', 'desc' => 'El campo «próximo control» de la ficha crea un recordatorio de seguimiento (vacuna, profilaxis, retoque).'],
        'recalls.notify_days' => ['group' => 'records', 'type' => 'number', 'def' => 7, 'label' => 'Avisar el control con (días de anticipación)', 'desc' => '0 = no se avisa automáticamente; recepción lo gestiona desde «Controles por vencer».', 'min' => 0, 'max' => 60],
        'dependents.enabled' => ['group' => 'rubro', 'type' => 'bool', 'def' => false, 'label' => 'Registrar dependientes del cliente (mascotas, hijos)', 'desc' => 'Un cliente puede tener varios; la cita, la ficha y los controles se registran para el dependiente.'],
        'dependents.required' => ['group' => 'rubro', 'type' => 'bool', 'def' => false, 'label' => 'Toda cita debe indicar el dependiente', 'desc' => 'Obligatorio en veterinarias: no se agenda sin elegir la mascota.'],
        'walkin.self_checkin' => ['group' => 'rubro', 'type' => 'bool', 'def' => true, 'label' => 'Autorregistro en tableta (kiosko) para la cola sin cita', 'desc' => 'El cliente se anota con su celular y ve su turno y la espera estimada.'],
        'walkin.max_wait' => ['group' => 'rubro', 'type' => 'number', 'def' => 90, 'label' => 'Espera máxima aceptada en la cola (min)', 'desc' => 'Si la espera estimada la supera, el kiosko ofrece reservar una cita en vez de anotarse.', 'min' => 10, 'max' => 300],
        'quotes.validity_days' => ['group' => 'rubro', 'type' => 'number', 'def' => 30, 'label' => 'Vigencia de presupuestos (días)', 'desc' => 'Vencido el plazo el presupuesto pasa a «Vencido» y debe reemitirse.', 'min' => 1, 'max' => 365],
        'quotes.portal_accept' => ['group' => 'rubro', 'type' => 'bool', 'def' => true, 'label' => 'El cliente puede aceptar el presupuesto desde el portal', 'desc' => 'Al aceptar se crea el plan de tratamiento y la cuenta por cobrar.'],
        'surveys.enabled' => ['group' => 'growth', 'type' => 'bool', 'def' => true, 'label' => 'Enviar encuesta de satisfacción tras la atención', 'desc' => 'Al completar la cita se envía por WhatsApp o correo una encuesta de una pregunta (0 a 10) con comentario.'],
        'surveys.delay_hours' => ['group' => 'growth', 'type' => 'number', 'def' => 2, 'label' => 'Enviar la encuesta tras (h)', 'desc' => 'Horas después de completar la atención.', 'min' => 0, 'max' => 48],
        'surveys.google_min' => ['group' => 'growth', 'type' => 'number', 'def' => 9, 'label' => 'Invitar a reseñar en Google desde la nota', 'desc' => 'Si la nota es igual o mayor, se ofrece dejar una reseña en Google; si es baja, se avisa al administrador para recuperar al cliente.', 'min' => 6, 'max' => 10],
        'surveys.publish_reviews' => ['group' => 'growth', 'type' => 'bool', 'def' => true, 'label' => 'Mostrar reseñas aprobadas en la página de reservas', 'desc' => 'Solo las que el administrador aprueba; nunca se publican datos de salud.'],
        'ai.can_book' => ['group' => 'growth', 'type' => 'bool', 'def' => true, 'label' => 'La recepcionista con IA puede crear citas', 'desc' => 'Si se desactiva, solo responde preguntas, confirma y reprograma; las citas nuevas pasan a recepción.'],
        'ai.handoff_minutes' => ['group' => 'growth', 'type' => 'number', 'def' => 10, 'label' => 'Pasar a una persona si no se resuelve en (min)', 'desc' => 'La conversación aparece en la bandeja de recepción con el resumen de lo hablado.', 'min' => 1, 'max' => 120],
        'ai.clinical_block' => ['group' => 'growth', 'type' => 'bool', 'def' => true, 'label' => 'No responder consultas clínicas', 'desc' => 'Ante síntomas, diagnósticos o medicamentos responde que lo verá un profesional y deriva a recepción.'],
        'security.mfa_admin' => ['group' => 'security', 'type' => 'bool', 'def' => true, 'label' => 'Doble factor para administradores', 'desc' => 'Al entrar, quien administra la empresa escribe además un código que le llega a su correo.'],
        'security.lock_attempts' => ['group' => 'security', 'type' => 'number', 'def' => 5, 'label' => 'Bloqueo tras intentos fallidos', 'desc' => 'Cuántas contraseñas equivocadas seguidas se aceptan antes de bloquear la cuenta por un rato.', 'min' => 3, 'max' => 10],
    ];

    public const OPTIONS = [
        'agenda.slot_interval'   => [10 => 'Cada 10 minutos', 15 => 'Cada 15 minutos', 20 => 'Cada 20 minutos', 30 => 'Cada 30 minutos'],
        'reminders.hours_before' => [2 => '2 horas antes', 3 => '3 horas antes', 12 => '12 horas antes', 24 => '24 horas antes', 48 => '48 horas antes'],
        'reminders.channel'      => ['email' => 'Solo correo', 'whatsapp' => 'WhatsApp (si no se puede, correo)', 'both' => 'WhatsApp y correo'],
        'invoice.default_type'   => ['boleta' => 'Boleta', 'factura' => 'Factura', 'ticket' => 'Comprobante interno (nota de venta)'],
        'commission.base'        => ['net' => 'Neto: después de descuentos y sin IGV', 'gross' => 'Bruto: el total cobrado'],
    ];

    public const ALIASES = [
        'agenda.waitlist_auto'       => 'waitlist.enabled',
        'noshow.block_after'         => 'booking.miss_limit',
        'reminders.channel'          => 'whatsapp.channel',
        'loyalty.enabled'            => 'loyalty.points_enabled',
        'loyalty.points_per_sol'     => 'loyalty.amount_per_point',
        'loyalty.sol_per_point'      => 'loyalty.point_value',
        'loyalty.min_redeem'         => 'loyalty.min_redeem_points',
        'loyalty.expiry_months'      => 'loyalty.points_validity_days',
        'inventory.alert_min'        => 'inventory.alert_min_stock',
        'inventory.transfer_receipt' => 'inventory.transfer_two_step',
        'crm.marketing_consent'      => 'whatsapp.consent',
        'ai.can_book'                => 'assistant.can_book',
        'ai.handoff_minutes'         => 'assistant.handoff_minutes',
    ];

    public const MESSAGE_RULES = [
        'reminders.enabled'      => 'enabled',
        'reminders.hours_before' => 'hours',
        'reminders.second'       => 'second',
    ];

    public const DEPENDENT_RULES = [
        'dependents.enabled'  => 'enabled',
        'dependents.required' => 'required',
    ];

    public const MANAGED_ELSEWHERE = [];

    public const OWN = ['booking.ask_email', 'booking.ask_document', 'crm.branch_staff_all_customers', 'crm.heard_from_options', 'loyalty.tier_gold_from', 'loyalty.tier_silver_from', 'loyalty.referral_bonus'];

    public const LIST_LIMITS = ['items' => 20, 'length' => 40];

    public const ADMIN_ONLY = ['security.mfa_admin', 'security.lock_attempts'];

    public const DECIMALS = ['pos.tax_rate', 'pos.max_discount', 'cash.tolerance', 'loyalty.points_per_sol', 'loyalty.sol_per_point', 'loyalty.vip_multiplier', 'crm.vip_spend'];

    public const RANGES = [
        'pos.refund_days'        => [0, 365],
        'cash.tolerance'         => [0, 9999],
        'loyalty.points_per_sol' => [0.01, 10],
        'loyalty.sol_per_point'  => [0.01, 1],
        'loyalty.min_redeem'     => [1, 10000],
    ];

    public static function keys(): array
    {
        return array_keys(self::RULES);
    }

    public static function storedKey(string $key): string
    {
        return self::ALIASES[$key] ?? $key;
    }

    public static function range(string $key): ?array
    {
        if (isset(self::RANGES[$key])) {
            return self::RANGES[$key];
        }

        $rule = self::RULES[$key] ?? [];

        return isset($rule['min'], $rule['max']) ? [$rule['min'], $rule['max']] : null;
    }

    public static function options(string $key): ?array
    {
        return self::OPTIONS[$key] ?? null;
    }

    public static function value(Tenant $tenant, string $key): mixed
    {
        if (isset(self::MESSAGE_RULES[$key])) {
            return self::cast($key, self::reminder($tenant)[self::MESSAGE_RULES[$key]]);
        }

        if (isset(self::DEPENDENT_RULES[$key])) {
            return (bool) ($tenant->dependents()[self::DEPENDENT_RULES[$key]] ?? false);
        }

        if (in_array($key, self::ADMIN_ONLY, true)) {
            return self::cast($key, self::managed($tenant, $key));
        }

        $stored = self::storedKey($key);
        $raw = $tenant->rules()[$stored] ?? AppointmentFlow::RULE_DEFAULTS[$stored] ?? self::RULES[$key]['def'];

        return self::cast($key, self::toKit($key, $raw));
    }

    public static function factory(Tenant $tenant, string $key): mixed
    {
        if (isset(self::MESSAGE_RULES[$key])) {
            return self::cast($key, self::reminderFactory($tenant)[self::MESSAGE_RULES[$key]]);
        }

        if (isset(self::DEPENDENT_RULES[$key])) {
            return (bool) ($tenant->businessProfile('dependents')[self::DEPENDENT_RULES[$key]] ?? false);
        }

        if ($key === 'security.mfa_admin') {
            return (bool) \App\Models\PlatformSetting::value('mfa_tenant_admins');
        }

        if (in_array($key, self::ADMIN_ONLY, true)) {
            return self::cast($key, self::RULES[$key]['def']);
        }

        $stored = self::storedKey($key);
        $template = $tenant->businessProfile('default_rules');
        $raw = $template[$stored] ?? $template[$key] ?? AppointmentFlow::RULE_DEFAULTS[$stored] ?? self::RULES[$key]['def'];

        return self::cast($key, self::toKit($key, $raw));
    }

    public static function all(Tenant $tenant): array
    {
        $rows = [];

        foreach (self::RULES as $key => $rule) {
            $value = self::value($tenant, $key);
            $factory = self::factory($tenant, $key);
            $range = self::range($key);
            $options = self::options($key);

            $rows[] = [
                'key'         => $key,
                'group'       => $rule['group'],
                'group_label' => self::GROUPS[$rule['group']],
                'type'        => $rule['type'],
                'label'       => $rule['label'],
                'desc'        => $rule['desc'],
                'value'       => $value,
                'factory'     => $factory,
                'changed'     => $value !== $factory,
                'stored_as'   => self::ALIASES[$key] ?? null,
                'managed_in'  => self::MANAGED_ELSEWHERE[$key] ?? null,
                'admin_only'  => in_array($key, self::ADMIN_ONLY, true),
                'decimal'     => in_array($key, self::DECIMALS, true),
                'min'         => $range[0] ?? null,
                'max'         => $range[1] ?? null,
                'options'     => $options === null ? null : array_map(fn ($v, $l) => ['value' => $v, 'label' => $l], array_keys($options), array_values($options)),
            ];
        }

        return $rows;
    }

    public static function validate(string $key, mixed $value): mixed
    {
        $rule = self::RULES[$key] ?? null;

        if ($rule === null) {
            throw ValidationException::withMessages(['key' => 'Esa regla no existe.']);
        }

        if (isset(self::MANAGED_ELSEWHERE[$key])) {
            throw ValidationException::withMessages(['value' => 'Esta regla se cambia en ' . self::MANAGED_ELSEWHERE[$key] . '.']);
        }

        if ($rule['type'] === 'bool') {
            $bool = is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ($bool === null) {
                throw ValidationException::withMessages(['value' => 'Elige sí o no.']);
            }

            return $bool;
        }

        if ($rule['type'] === 'list') {
            return self::validateList($value);
        }

        if ($rule['type'] === 'select') {
            $options = array_map('strval', array_keys(self::options($key) ?? []));

            if (!is_scalar($value) || !in_array((string) $value, $options, true)) {
                throw ValidationException::withMessages(['value' => 'Elige una de las opciones de la lista.']);
            }

            return self::cast($key, $value);
        }

        if (!is_numeric($value)) {
            throw ValidationException::withMessages(['value' => 'Escribe un número.']);
        }

        $decimal = in_array($key, self::DECIMALS, true);
        $number = $decimal ? round((float) $value, 4) : (float) $value;

        if (!$decimal && floor($number) !== $number) {
            throw ValidationException::withMessages(['value' => 'Escribe un número entero, sin decimales.']);
        }

        [$min, $max] = self::range($key) ?? [0, 999999];

        if ($number < $min || $number > $max) {
            throw ValidationException::withMessages(['value' => 'Escribe un número entre ' . self::show($min) . ' y ' . self::show($max) . '.']);
        }

        return self::cast($key, $number);
    }

    public static function save(Request $request, Tenant $tenant, string $key, mixed $value): mixed
    {
        if (in_array($key, self::ADMIN_ONLY, true) && !$request->user()?->isTenantAdmin()) {
            throw ValidationException::withMessages(['value' => 'Solo el administrador de la empresa puede cambiar las reglas de seguridad.']);
        }

        $new = self::validate($key, $value);
        self::assertTiers($tenant, $key, $new);
        $old = self::value($tenant, $key);

        if (isset(self::MESSAGE_RULES[$key])) {
            self::saveReminder($tenant, self::MESSAGE_RULES[$key], $new);
        } else {
            $settings = $tenant->settings ?? new TenantSetting(['tenant_id' => $tenant->id]);
            $rules = $settings->rules ?? [];
            $rules[self::storedKey($key)] = self::fromKit($key, $new);
            $settings->rules = $rules;
            $settings->save();
        }

        $tenant->unsetRelation('settings');
        $fresh = self::value($tenant, $key);

        if ($fresh !== $old) {
            $label = self::RULES[$key]['label'];

            Audit::log($request, 'settings.changed', [
                'tenant'       => $tenant->id,
                'entity_type'  => 'settings',
                'entity_label' => 'Regla del negocio',
                'before'       => [$label => self::display($key, $old)],
                'after'        => [$label => self::display($key, $fresh)],
            ]);
        }

        return $fresh;
    }

    public static function reset(Request $request, Tenant $tenant, string $key): mixed
    {
        return self::save($request, $tenant, $key, self::factory($tenant, $key));
    }

    public static function display(string $key, mixed $value): string
    {
        $type = self::RULES[$key]['type'] ?? 'number';

        if ($type === 'bool') {
            return $value ? 'Sí' : 'No';
        }

        if ($type === 'list') {
            return implode(', ', (array) $value);
        }

        if ($type === 'select') {
            return (string) (self::options($key)[$value] ?? $value);
        }

        return self::show($value);
    }

    private static function validateList(mixed $value): array
    {
        if (!is_array($value)) {
            throw ValidationException::withMessages(['value' => 'Escribe al menos una opción.']);
        }

        $items = [];

        foreach ($value as $item) {
            $text = is_scalar($item) ? trim(preg_replace('/\s+/u', ' ', (string) $item)) : '';

            if ($text === '') {
                continue;
            }

            if (mb_strlen($text) > self::LIST_LIMITS['length']) {
                throw ValidationException::withMessages(['value' => 'Cada opción puede tener hasta ' . self::LIST_LIMITS['length'] . ' letras.']);
            }

            if (in_array(mb_strtolower($text), array_map('mb_strtolower', $items), true)) {
                throw ValidationException::withMessages(['value' => "La opción «{$text}» está repetida."]);
            }

            $items[] = $text;
        }

        if ($items === []) {
            throw ValidationException::withMessages(['value' => 'Escribe al menos una opción.']);
        }

        if (count($items) > self::LIST_LIMITS['items']) {
            throw ValidationException::withMessages(['value' => 'Puedes tener hasta ' . self::LIST_LIMITS['items'] . ' opciones.']);
        }

        return $items;
    }

    private static function assertTiers(Tenant $tenant, string $key, mixed $value): void
    {
        if ($key === 'loyalty.tier_gold_from' && $value <= self::value($tenant, 'loyalty.tier_silver_from')) {
            throw ValidationException::withMessages(['value' => 'El nivel Oro debe empezar en un monto mayor que el nivel Plata (S/ ' . self::show(self::value($tenant, 'loyalty.tier_silver_from')) . ').']);
        }

        if ($key === 'loyalty.tier_silver_from' && $value >= self::value($tenant, 'loyalty.tier_gold_from')) {
            throw ValidationException::withMessages(['value' => 'El nivel Plata debe empezar en un monto menor que el nivel Oro (S/ ' . self::show(self::value($tenant, 'loyalty.tier_gold_from')) . ').']);
        }
    }

    private static function show(mixed $number): string
    {
        return rtrim(rtrim(number_format((float) $number, 4, '.', ''), '0'), '.');
    }

    private static function cast(string $key, mixed $value): mixed
    {
        $type = self::RULES[$key]['type'] ?? 'number';

        if ($type === 'bool') {
            return (bool) $value;
        }

        if ($type === 'list') {
            return array_values(array_filter(array_map(fn ($item) => is_scalar($item) ? trim((string) $item) : '', is_array($value) ? $value : []), fn ($item) => $item !== ''));
        }

        if ($type === 'select') {
            $options = array_keys(self::options($key) ?? []);

            return isset($options[0]) && is_int($options[0]) ? (int) $value : (string) $value;
        }

        return in_array($key, self::DECIMALS, true) ? round((float) $value, 4) : (int) round((float) $value);
    }

    private static function toKit(string $key, mixed $raw): mixed
    {
        return match ($key) {
            'loyalty.points_per_sol' => (float) $raw > 0 ? round(1 / (float) $raw, 4) : 0,
            'loyalty.expiry_months'  => ((int) $raw) % 365 === 0 ? intdiv((int) $raw, 365) * 12 : (int) round((float) $raw / 30),
            'crm.marketing_consent'  => $raw !== 'unless_revoked',
            'invoice.default_type'   => $raw === 'nota_venta' ? 'ticket' : $raw,
            'commission.base'        => $raw === 'neto' ? 'net' : ($raw === 'bruto' ? 'gross' : $raw),
            default                  => $raw,
        };
    }

    private static function fromKit(string $key, mixed $value): mixed
    {
        return match ($key) {
            'loyalty.points_per_sol' => round(1 / max(0.0001, (float) $value), 4),
            'loyalty.expiry_months'  => ((int) $value) % 12 === 0 ? intdiv((int) $value, 12) * 365 : (int) $value * 30,
            'crm.marketing_consent'  => $value ? 'required' : 'unless_revoked',
            default                  => $value,
        };
    }

    private static function managed(Tenant $tenant, string $key): mixed
    {
        if ($key === 'security.lock_attempts') {
            return AccountSecurity::tenantAttempts($tenant);
        }

        if ($key === 'security.mfa_admin') {
            return AccountSecurity::adminRule($tenant);
        }

        return $tenant->rules()[$key] ?? self::RULES[$key]['def'];
    }

    private static function reminderFactory(Tenant $tenant): array
    {
        $factory = Messaging::KINDS['reminder']['options'] + ['enabled' => true];
        $hours = $tenant->businessProfile('default_rules')['reminders.hours_before'] ?? null;

        if (is_numeric($hours)) {
            $factory['hours'] = (int) $hours;
        }

        return $factory;
    }

    private static function reminderRow(Tenant $tenant): ?object
    {
        return Messaging::ready() ? DB::table('message_settings')->where('tenant_id', $tenant->id)->where('kind', 'reminder')->first() : null;
    }

    private static function optionsOf(?object $row): array
    {
        if (!$row) {
            return [];
        }

        return is_string($row->options) ? (json_decode($row->options, true) ?: []) : (array) $row->options;
    }

    private static function reminder(Tenant $tenant): array
    {
        $factory = self::reminderFactory($tenant);
        $row = self::reminderRow($tenant);

        if (!$row) {
            return $factory;
        }

        $options = self::optionsOf($row);

        return ['enabled' => (bool) $row->enabled, 'hours' => (int) ($options['hours'] ?? $factory['hours']), 'second' => (bool) ($options['second'] ?? $factory['second'])];
    }

    private static function saveReminder(Tenant $tenant, string $field, mixed $value): void
    {
        if (!Messaging::ready()) {
            throw ValidationException::withMessages(['value' => 'Los recordatorios todavía no están listos en esta empresa.']);
        }

        $current = self::reminder($tenant);
        $current[$field] = $value;
        $row = self::reminderRow($tenant);
        $options = self::optionsOf($row);
        $options['hours'] = (int) $current['hours'];
        $options['second'] = (bool) $current['second'];

        if ($row) {
            DB::table('message_settings')->where('id', $row->id)->update(['enabled' => (bool) $current['enabled'], 'options' => json_encode($options), 'updated_at' => now()]);

            return;
        }

        DB::table('message_settings')->insert([
            'id'         => (string) Str::uuid(),
            'tenant_id'  => $tenant->id,
            'kind'       => 'reminder',
            'enabled'    => (bool) $current['enabled'],
            'options'    => json_encode($options),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
