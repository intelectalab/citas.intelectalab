import type { ConfiguracionSchemas } from '@/types/panel';
import { BellRing, Calculator, Eye, FileText, NotebookPen, ShieldBan, Hourglass, Lock, Minus, PowerOff, TrendingUp, Unlock, Wallet } from 'lucide-react';

export type SettingsModule = ConfiguracionSchemas['SettingsModule'];

export type SettingsPayload = ConfiguracionSchemas['TenantSettings'];

export type EquipmentDown = ConfiguracionSchemas['EquipmentDown'];
export type CostMethod = ConfiguracionSchemas['CostMethod'];

export const COST_METHOD_OPTIONS: { id: CostMethod; title: string; hint: string; icon: React.ReactNode }[] = [
  { id: 'last', title: 'Último costo de compra', hint: 'El costo del producto pasa a ser el de la última recepción de compra.', icon: <TrendingUp size={18} /> },
  { id: 'average', title: 'Costo promedio ponderado', hint: 'Promedia el stock actual con las nuevas unidades recibidas.', icon: <Calculator size={18} /> },
  { id: 'none', title: 'No cambiar automáticamente', hint: 'El costo del producto solo cambia cuando lo editas a mano.', icon: <Minus size={18} /> },
];

export const EQUIPMENT_DOWN_OPTIONS: { id: EquipmentDown; title: string; hint: string; icon: React.ReactNode }[] = [
  { id: 'none', title: 'No pasa nada', hint: 'La sala sigue en uso y no se muestra ningún aviso.', icon: <Minus size={18} /> },
  { id: 'observe', title: 'Mostrarlo como observación', hint: 'La sala sigue en uso, con una nota que dice qué equipo suyo está fuera de uso.', icon: <Eye size={18} /> },
  { id: 'disable', title: 'Dejar la sala fuera de uso', hint: 'La sala pasa sola a "Fuera de uso" mientras el equipo no vuelva, y regresa sola cuando vuelve.', icon: <PowerOff size={18} /> },
];

export type OnMiss = ConfiguracionSchemas['OnMiss'];

export type MissAction = ConfiguracionSchemas['MissAction'];

export const MISS_OPTIONS: { id: MissAction; title: string; hint: string; icon: React.ReactNode }[] = [
  { id: 'none', title: 'No pasa nada', hint: 'La cita queda como "No asistió" y nada más.', icon: <Minus size={18} /> },
  { id: 'note', title: 'Dejar una nota', hint: 'Su ficha y la lista de clientes muestran cuántas veces faltó a una cita reservada en línea.', icon: <NotebookPen size={18} /> },
  { id: 'block', title: 'Nota y dejar de reservar en línea', hint: 'Además, al llegar a cierto número de faltas ya no puede reservar por el portal. El personal sí puede agendarle.', icon: <ShieldBan size={18} /> },
  { id: 'deposit', title: 'Nota y pedir adelanto para reservar en línea', hint: 'Al llegar a cierto número de faltas sigue pudiendo reservar por el portal, pero paga un adelanto antes de que se aparte la hora. Necesita el pago en línea conectado.', icon: <Wallet size={18} /> },
];

export type BookingRules = ConfiguracionSchemas['BookingRules'];

export const ON_MISS_OPTIONS: { id: OnMiss; title: string; hint: string; icon: React.ReactNode }[] = [
  { id: 'notify', title: 'Solo avisar', hint: 'La cita se mantiene. Se avisa al equipo para que llame a confirmar.', icon: <BellRing size={18} /> },
  { id: 'notify_release', title: 'Avisar y luego liberar', hint: 'Primero se avisa. Si más cerca de la hora sigue sin confirmar, la cita se cancela y el horario queda libre.', icon: <Hourglass size={18} /> },
  { id: 'release', title: 'Liberar de inmediato', hint: 'Al vencer el plazo la cita se cancela y el horario queda libre.', icon: <Unlock size={18} /> },
];

export type QuoteCancelPolicy = ConfiguracionSchemas['QuoteCancelPolicy'];

export const QUOTE_CANCEL_OPTIONS: { id: QuoteCancelPolicy; title: string; hint: string; icon: React.ReactNode }[] = [
  { id: 'unused_quote', title: 'Lo usado al precio del presupuesto', hint: 'Respeta el descuento del plan. Ej.: 10 sesiones por S/ 800 y usó 4: lo usado vale S/ 320 y se devuelve lo que pagó de más.', icon: <FileText size={18} /> },
  { id: 'unused_normal', title: 'Lo usado a precio normal', hint: 'El cliente pierde el descuento del plan. Ej.: usó 4 sesiones de S/ 100: lo usado vale S/ 400.', icon: <Calculator size={18} /> },
  { id: 'none', title: 'No se devuelve dinero', hint: 'Lo pagado se queda y se anulan las cuotas que faltaban.', icon: <Lock size={18} /> },
];

export const IDLE_OPTIONS = [
  { value: '15', label: '15 minutos' },
  { value: '30', label: '30 minutos' },
  { value: '60', label: '1 hora' },
  { value: '120', label: '2 horas' },
  { value: '240', label: '4 horas' },
  { value: '480', label: '8 horas' },
  { value: 'custom', label: 'Personalizado' },
];

export type IdleValue = { choice: string; custom: string };

export const toIdle = (minutes: number): IdleValue => {
  const value = String(minutes);
  return IDLE_OPTIONS.some((o) => o.value === value) ? { choice: value, custom: '' } : { choice: 'custom', custom: value };
};

export const fromIdle = (idle: IdleValue) => (idle.choice === 'custom' ? Number(idle.custom || 0) : Number(idle.choice));

export const hoursInput = 'w-24 text-sm text-center border border-slate-200 rounded-lg px-3 py-2.5 text-slate-800 focus:ring-2 focus:ring-brand/20 focus:border-brand outline-none';

export const LOCK_REASONS: Record<string, string> = {
  plan: 'No incluido en tu plan',
  platform: 'Desactivado por la plataforma',
  no_subscription: 'Requiere una suscripción activa',
};

export const cardClass = 'bg-white rounded-2xl border border-slate-200/80 shadow-xs p-6 space-y-4';

export type SectionId = 'empresa' | 'modulos' | 'moneda' | 'ayuda' | 'fases' | 'pagina' | 'marketplace' | 'reservas' | 'inasistencias' | 'penalidades' | 'salas' | 'walkin' | 'clases' | 'espera' | 'ventas' | 'presupuestos' | 'inventario' | 'comisiones' | 'fidelizacion' | 'membresias' | 'adelantos' | 'integraciones' | 'correo' | 'whatsapp' | 'grupos' | 'seguridad' | 'descargas';

export const SECTION_GROUPS: { title: string; sections: { id: SectionId; label: string }[] }[] = [
  { title: 'Tu empresa', sections: [{ id: 'empresa', label: 'Datos y código' }, { id: 'modulos', label: 'Módulos' }, { id: 'moneda', label: 'Moneda' }, { id: 'ayuda', label: 'Autoayuda' }] },
  { title: 'Agenda y reservas', sections: [{ id: 'fases', label: 'Fases de la cita' }, { id: 'pagina', label: 'Página de reservas' }, { id: 'marketplace', label: 'Marketplace' }, { id: 'reservas', label: 'Reglas de reserva' }, { id: 'inasistencias', label: 'Si reserva en línea y no asiste' }, { id: 'penalidades', label: 'Penalidades' }, { id: 'salas', label: 'Salas y equipos' }, { id: 'walkin', label: 'Cola sin cita' }, { id: 'clases', label: 'Clases' }, { id: 'espera', label: 'Lista de espera' }] },
  { title: 'Ventas y cobros', sections: [{ id: 'ventas', label: 'Ventas y caja' }, { id: 'presupuestos', label: 'Presupuestos y planes' }, { id: 'inventario', label: 'Inventario y almacenes' }, { id: 'comisiones', label: 'Comisiones' }, { id: 'fidelizacion', label: 'Puntos y gift cards' }, { id: 'membresias', label: 'Membresías' }, { id: 'adelantos', label: 'Adelantos y links de pago' }, { id: 'integraciones', label: 'Integraciones' }] },
  { title: 'Mensajes', sections: [{ id: 'correo', label: 'Correo de tu empresa' }, { id: 'whatsapp', label: 'WhatsApp y asistente' }] },
  { title: 'Clientes', sections: [{ id: 'grupos', label: 'Grupos de clientes' }] },
  { title: 'Seguridad y registros', sections: [{ id: 'seguridad', label: 'Cierre de sesión' }, { id: 'descargas', label: 'Descargas de datos' }] },
];

export type FieldKind = 'bool' | 'hours' | 'days' | 'minutes' | 'percent' | 'money' | 'number' | Record<string, string>;

export const FACTORY_FIELDS: Partial<Record<SectionId, { path: string; label: string; kind: FieldKind }[]>> = {
  reservas: [
    { path: 'booking_rules.confirm_deadline_hours', label: 'Plazo para confirmar', kind: 'hours' },
    { path: 'booking_rules.confirm_on_miss', label: 'Si nadie confirma', kind: Object.fromEntries(ON_MISS_OPTIONS.map((o) => [o.id, o.title])) },
    { path: 'booking_rules.confirm_release_hours', label: 'Cuándo se libera el horario', kind: 'hours' },
    { path: 'booking_rules.cancel_window_hours', label: 'Plazo para cancelar', kind: 'hours' },
  ],
  inasistencias: [
    { path: 'booking_misses.action', label: 'Qué pasa si no asiste', kind: Object.fromEntries(MISS_OPTIONS.map((o) => [o.id, o.title])) },
    { path: 'booking_misses.limit', label: 'Número de faltas', kind: 'number' },
    { path: 'booking_misses.block_days', label: 'Días sin reservar en línea', kind: 'days' },
    { path: 'booking_misses.count_late_cancel', label: 'Contar cancelaciones tardías', kind: 'bool' },
    { path: 'booking_misses.deposit_percent', label: 'Adelanto pedido', kind: 'percent' },
  ],
  penalidades: [
    { path: 'penalty_rules.enabled', label: 'Penalidades activas', kind: 'bool' },
    { path: 'penalty_rules.no_show_percent', label: 'Por no asistir', kind: 'percent' },
    { path: 'penalty_rules.late_cancel_percent', label: 'Por cancelar tarde', kind: 'percent' },
  ],
  salas: [
    { path: 'resources.equipment_down', label: 'Si un equipo queda fuera de uso', kind: Object.fromEntries(EQUIPMENT_DOWN_OPTIONS.map((o) => [o.id, o.title])) },
  ],
  walkin: [
    { path: 'walkin_rules.self_checkin', label: 'Anotarse solo en la pantalla', kind: 'bool' },
    { path: 'walkin_rules.max_wait', label: 'Espera máxima', kind: 'minutes' },
  ],
  clases: [
    { path: 'classes_rules.waitlist', label: 'Lista de espera en clases', kind: 'bool' },
    { path: 'classes_rules.auto_promote', label: 'Pasar al siguiente solo', kind: 'bool' },
    { path: 'classes_rules.portal_leave_hours', label: 'Plazo para salir de una clase', kind: 'hours' },
  ],
  espera: [
    { path: 'waitlist_rules.enabled', label: 'Lista de espera encendida', kind: 'bool' },
    { path: 'waitlist_rules.notify_mode', label: 'A quién avisar', kind: { all: 'A todos los que encajan', first: 'Solo al primero, en orden' } },
    { path: 'waitlist_rules.reply_hours', label: 'Plazo para responder', kind: 'hours' },
  ],
  ventas: [
    { path: 'sales_rules.prices_include_tax', label: 'Precios con impuesto incluido', kind: 'bool' },
    { path: 'sales_rules.tax_rate', label: 'Impuesto', kind: 'percent' },
    { path: 'sales_rules.require_open_cash', label: 'Pedir caja abierta para cobrar', kind: 'bool' },
    { path: 'sales_rules.partial_payments', label: 'Pagos parciales', kind: 'bool' },
    { path: 'sales_rules.cash_tolerance', label: 'Diferencia aceptada al cerrar caja', kind: 'money' },
    { path: 'sales_rules.auto_register', label: 'Registrar en caja solo', kind: 'bool' },
    { path: 'sales_rules.refund_days', label: 'Días para devolver', kind: 'days' },
    { path: 'sales_rules.pay_before_service', label: 'Cobrar antes de atender', kind: 'bool' },
    { path: 'sales_rules.arrive_minutes', label: 'Minutos antes para llegar', kind: 'minutes' },
    { path: 'sales_rules.cash_review_over', label: 'Revisar cierres con diferencia mayor a', kind: 'money' },
    { path: 'sales_rules.refund_approval_over', label: 'Aprobar devoluciones mayores a', kind: 'money' },
    { path: 'sales_rules.tips_enabled', label: 'Propina', kind: 'bool' },
    { path: 'sales_rules.max_discount', label: 'Descuento sin autorización', kind: 'percent' },
  ],
  presupuestos: [
    { path: 'quote_rules.validity_days', label: 'Vigencia del presupuesto', kind: 'days' },
    { path: 'quote_rules.allow_installments', label: 'Pago en cuotas', kind: 'bool' },
    { path: 'quote_rules.auto_create_sale', label: 'Crear la venta al aceptar', kind: 'bool' },
    { path: 'quote_rules.track_clinical_zones', label: 'Zonas o piezas', kind: 'bool' },
    { path: 'quote_rules.plan_validity_days', label: 'Vigencia del plan', kind: 'days' },
    { path: 'quote_rules.cancel_policy', label: 'Si se cancela un plan', kind: Object.fromEntries(QUOTE_CANCEL_OPTIONS.map((o) => [o.id, o.title])) },
    { path: 'quote_rules.portal_accept', label: 'Aceptar desde el portal', kind: 'bool' },
  ],
  inventario: [
    { path: 'inventory_rules.allow_negative', label: 'Vender sin stock', kind: 'bool' },
    { path: 'inventory_rules.consume_on_service', label: 'Descontar insumos al atender', kind: 'bool' },
    { path: 'inventory_rules.transfer_two_step', label: 'Traslados en dos pasos', kind: 'bool' },
    { path: 'inventory_rules.cost_method', label: 'Costo del producto', kind: Object.fromEntries(COST_METHOD_OPTIONS.map((o) => [o.id, o.title])) },
    { path: 'inventory_rules.alert_min_stock', label: 'Avisar stock mínimo', kind: 'bool' },
  ],
  comisiones: [
    { path: 'commission_rules.base', label: 'Base de la comisión', kind: { net: 'Neto', gross: 'Precio de lista' } },
    { path: 'commission_rules.on_products', label: 'Comisión por productos', kind: 'bool' },
    { path: 'commission_rules.on_package_use', label: 'Comisión al usar paquetes', kind: 'bool' },
    { path: 'commission_rules.auto_approve', label: 'Aprobar solas', kind: 'bool' },
  ],
  fidelizacion: [
    { path: 'loyalty_rules.points_enabled', label: 'Puntos', kind: 'bool' },
    { path: 'loyalty_rules.amount_per_point', label: 'Monto por punto', kind: 'money' },
    { path: 'loyalty_rules.point_value', label: 'Valor del punto', kind: 'money' },
    { path: 'loyalty_rules.min_redeem_points', label: 'Mínimo para canjear', kind: 'number' },
    { path: 'loyalty_rules.points_validity_days', label: 'Vigencia de los puntos', kind: 'days' },
    { path: 'loyalty_rules.gift_cards_enabled', label: 'Gift cards', kind: 'bool' },
    { path: 'loyalty_rules.gift_card_validity_days', label: 'Vigencia de las gift cards', kind: 'days' },
    { path: 'loyalty_rules.vip_multiplier', label: 'Puntos de los clientes VIP', kind: 'number' },
  ],
  membresias: [
    { path: 'membership_rules.grace_days', label: 'Días de gracia', kind: 'days' },
  ],
  adelantos: [
    { path: 'payment_rules.require_deposit', label: 'Pedir adelanto', kind: 'bool' },
    { path: 'payment_rules.deposit_minutes', label: 'Tiempo para pagar el adelanto', kind: 'minutes' },
    { path: 'payment_rules.deposit_refund_hours', label: 'Cancelar a tiempo es hasta', kind: 'hours' },
    { path: 'payment_rules.deposit_on_cancel', label: 'Adelanto al cancelar a tiempo', kind: { credit: 'Queda como saldo a favor', refund: 'Se le devuelve el dinero' } },
    { path: 'payment_rules.link_hours', label: 'Vigencia del link de pago', kind: 'hours' },
  ],
  grupos: [
    { path: 'customer_groups.inactive_days', label: 'Inactivo después de', kind: 'days' },
    { path: 'customer_groups.frequent_visits', label: 'Visitas para ser frecuente', kind: 'number' },
    { path: 'customer_groups.vip_spend', label: 'Gasto para ser VIP', kind: 'money' },
    { path: 'customer_groups.manager_scope', label: 'Campañas de los encargados', kind: { branch: 'Solo su sede', choose: 'Pueden elegir' } },
  ],
  seguridad: [
    { path: 'session_idle_minutes', label: 'Cierre de sesión del equipo', kind: 'minutes' },
    { path: 'session_portal_idle_minutes', label: 'Cierre de sesión del portal', kind: 'minutes' },
    { path: 'mfa_admin', label: 'Código al entrar del administrador', kind: 'bool' },
    { path: 'lock_attempts', label: 'Intentos antes de bloquear la cuenta', kind: 'number' },
  ],
  ayuda: [
    { path: 'help_enabled', label: 'Autoayuda', kind: 'bool' },
  ],
};

export const readPath = (source: unknown, path: string): unknown => path.split('.').reduce<unknown>((value, key) => (value && typeof value === 'object' ? (value as Record<string, unknown>)[key] : undefined), source);

export const writePath = <T,>(source: T, path: string, value: unknown): T => {
  const [head, ...rest] = path.split('.');
  const base = (source && typeof source === 'object' ? source : {}) as Record<string, unknown>;
  return { ...base, [head]: rest.length ? writePath(base[head], rest.join('.'), value) : value } as T;
};

export const sameValue = (a: unknown, b: unknown) => (typeof a === 'number' || typeof b === 'number' ? Number(a) === Number(b) : a === b);

export const SECTION_LABELS = Object.fromEntries(SECTION_GROUPS.flatMap((g) => g.sections.map((s) => [s.id, s.label]))) as Record<SectionId, string>;
