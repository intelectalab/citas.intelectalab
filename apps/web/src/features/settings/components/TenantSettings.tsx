'use client';

import OptionCard from '@/app/components/common/OptionCard';
import Button from '@/app/components/common/Button';
import SectionTitle from '@/app/components/common/SectionTitle';
import { useEffect, useMemo, useState } from 'react';
import { useRouter } from 'next/navigation';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import Link from 'next/link';
import { BellRing, Coins, Boxes, Building2, Calculator, CalendarCheck, CalendarX2, Check, CircleHelp, ClipboardCheck, DoorOpen, Eye, FileText, Gift, Link2, ListOrdered, NotebookPen, ShieldBan, Hourglass, Loader2, Lock, Minus, Percent, PowerOff, Puzzle, Timer, TrendingUp, Unlock, Users, Wallet } from 'lucide-react';
import { api } from '@/lib/axios';
import { useAuth, type AppointmentStatus } from '@/hooks/useAuth';
import { useVocabulary } from '@/hooks/useVocabulary';
import Switch from '@/app/components/common/Switch';
import Select from '@/app/components/common/Select';
import CurrencySettings from './CurrencySettings';
import BookingPageSettings from './BookingPageSettings';
import ChannelSettings from './ChannelSettings';
import IntegrationsSettings from './IntegrationsSettings';
import ApiSettings from '@/features/integrations/components/ApiSettings';
import MessagingSettings from './MessagingSettings';
import WhatsAppSettings from './WhatsAppSettings';
import DataExportsLog from './DataExportsLog';
import { currencySymbol } from '@/lib/currency';
import { MODULE_HINTS } from '@/lib/modules';
import InfoTip from '@/app/components/common/InfoTip';

interface SettingsModule {
  key: string;
  name: string;
  is_core: boolean;
  enabled: boolean;
  can_toggle: boolean;
  locked: 'core' | 'plan' | 'platform' | 'no_subscription' | null;
}

interface SettingsPayload {
  tenant: { name: string; code: string; business_type_name: string | null; plan_name: string | null };
  modules: SettingsModule[];
  vocabulary: { defaults: Record<string, string>; overrides: Record<string, string> };
  dependents?: { enabled: boolean };
  appointment_statuses?: AppointmentStatus[];
  booking_rules?: BookingRules & { uses_confirmation: boolean };
  resources?: { equipment_down: EquipmentDown } | null;
  sales_rules?: { prices_include_tax: boolean; tax_rate: number; require_open_cash: boolean; partial_payments: boolean; cash_tolerance: number; auto_register?: boolean; refund_days?: number; pay_before_service?: boolean; arrive_minutes?: number; cash_review_over?: number; refund_approval_over?: number; tips_enabled?: boolean; max_discount?: number } | null;
  commission_rules?: { base: 'net' | 'gross'; on_products: boolean; on_package_use: boolean; auto_approve: boolean } | null;
  inventory_rules?: { allow_negative: boolean; consume_on_service: boolean; transfer_two_step: boolean; cost_method: CostMethod; alert_min_stock: boolean } | null;
  loyalty_rules?: { points_enabled: boolean; amount_per_point: number; point_value: number; min_redeem_points: number; points_validity_days: number; gift_cards_enabled: boolean; gift_card_validity_days: number; vip_multiplier?: number } | null;
  quote_rules?: { validity_days: number; allow_installments: boolean; auto_create_sale: boolean; track_clinical_zones: boolean; plan_validity_days?: number; cancel_policy?: QuoteCancelPolicy; portal_accept?: boolean } | null;
  walkin_rules?: { self_checkin: boolean; max_wait: number } | null;
  classes_rules?: { waitlist: boolean; auto_promote: boolean; portal_leave_hours: number } | null;
  waitlist_rules?: { enabled: boolean; notify_mode: 'all' | 'first'; reply_hours: number; offers_ready?: boolean } | null;
  membership_rules?: { grace_days: number } | null;
  penalty_rules?: { enabled: boolean; no_show_percent: number; late_cancel_percent: number; window_hours: number } | null;
  booking_misses?: { action: MissAction; limit: number; block_days: number; count_late_cancel?: boolean; window_hours?: number; deposit_percent?: number } | null;
  payment_rules?: { require_deposit: boolean; deposit_minutes: number; deposit_refund_hours: number; deposit_on_cancel?: 'credit' | 'refund'; link_hours: number; booking: boolean } | null;
  session_idle_minutes?: number;
  session_idle_roles?: { id: string; name: string; minutes: number | null }[];
  help_enabled?: boolean;
  mfa_admin?: boolean;
  lock_attempts?: number;
  mfa_ready?: boolean;
  session_portal_idle_minutes?: number;
  customer_groups?: { inactive_days: number; frequent_visits: number; vip_spend: number; manager_scope?: 'branch' | 'choose' } | null;
  factory?: Partial<SettingsPayload>;
}

type EquipmentDown = 'none' | 'observe' | 'disable';
type CostMethod = 'last' | 'average' | 'none';

const COST_METHOD_OPTIONS: { id: CostMethod; title: string; hint: string; icon: React.ReactNode }[] = [
  { id: 'last', title: 'Último costo de compra', hint: 'El costo del producto pasa a ser el de la última recepción de compra.', icon: <TrendingUp size={18} /> },
  { id: 'average', title: 'Costo promedio ponderado', hint: 'Promedia el stock actual con las nuevas unidades recibidas.', icon: <Calculator size={18} /> },
  { id: 'none', title: 'No cambiar automáticamente', hint: 'El costo del producto solo cambia cuando lo editas a mano.', icon: <Minus size={18} /> },
];

const EQUIPMENT_DOWN_OPTIONS: { id: EquipmentDown; title: string; hint: string; icon: React.ReactNode }[] = [
  { id: 'none', title: 'No pasa nada', hint: 'La sala sigue en uso y no se muestra ningún aviso.', icon: <Minus size={18} /> },
  { id: 'observe', title: 'Mostrarlo como observación', hint: 'La sala sigue en uso, con una nota que dice qué equipo suyo está fuera de uso.', icon: <Eye size={18} /> },
  { id: 'disable', title: 'Dejar la sala fuera de uso', hint: 'La sala pasa sola a "Fuera de uso" mientras el equipo no vuelva, y regresa sola cuando vuelve.', icon: <PowerOff size={18} /> },
];

type OnMiss = 'notify' | 'notify_release' | 'release';

type MissAction = 'none' | 'note' | 'block' | 'deposit';

const MISS_OPTIONS: { id: MissAction; title: string; hint: string; icon: React.ReactNode }[] = [
  { id: 'none', title: 'No pasa nada', hint: 'La cita queda como "No asistió" y nada más.', icon: <Minus size={18} /> },
  { id: 'note', title: 'Dejar una nota', hint: 'Su ficha y la lista de clientes muestran cuántas veces faltó a una cita reservada en línea.', icon: <NotebookPen size={18} /> },
  { id: 'block', title: 'Nota y dejar de reservar en línea', hint: 'Además, al llegar a cierto número de faltas ya no puede reservar por el portal. El personal sí puede agendarle.', icon: <ShieldBan size={18} /> },
  { id: 'deposit', title: 'Nota y pedir adelanto para reservar en línea', hint: 'Al llegar a cierto número de faltas sigue pudiendo reservar por el portal, pero paga un adelanto antes de que se aparte la hora. Necesita el pago en línea conectado.', icon: <Wallet size={18} /> },
];

interface BookingRules {
  confirm_deadline_hours: number;
  confirm_on_miss: OnMiss;
  confirm_release_hours: number;
  cancel_window_hours: number;
}

const ON_MISS_OPTIONS: { id: OnMiss; title: string; hint: string; icon: React.ReactNode }[] = [
  { id: 'notify', title: 'Solo avisar', hint: 'La cita se mantiene. Se avisa al equipo para que llame a confirmar.', icon: <BellRing size={18} /> },
  { id: 'notify_release', title: 'Avisar y luego liberar', hint: 'Primero se avisa. Si más cerca de la hora sigue sin confirmar, la cita se cancela y el horario queda libre.', icon: <Hourglass size={18} /> },
  { id: 'release', title: 'Liberar de inmediato', hint: 'Al vencer el plazo la cita se cancela y el horario queda libre.', icon: <Unlock size={18} /> },
];

type QuoteCancelPolicy = 'unused_quote' | 'unused_normal' | 'none';

const QUOTE_CANCEL_OPTIONS: { id: QuoteCancelPolicy; title: string; hint: string; icon: React.ReactNode }[] = [
  { id: 'unused_quote', title: 'Lo usado al precio del presupuesto', hint: 'Respeta el descuento del plan. Ej.: 10 sesiones por S/ 800 y usó 4: lo usado vale S/ 320 y se devuelve lo que pagó de más.', icon: <FileText size={18} /> },
  { id: 'unused_normal', title: 'Lo usado a precio normal', hint: 'El cliente pierde el descuento del plan. Ej.: usó 4 sesiones de S/ 100: lo usado vale S/ 400.', icon: <Calculator size={18} /> },
  { id: 'none', title: 'No se devuelve dinero', hint: 'Lo pagado se queda y se anulan las cuotas que faltaban.', icon: <Lock size={18} /> },
];

const IDLE_OPTIONS = [
  { value: '15', label: '15 minutos' },
  { value: '30', label: '30 minutos' },
  { value: '60', label: '1 hora' },
  { value: '120', label: '2 horas' },
  { value: '240', label: '4 horas' },
  { value: '480', label: '8 horas' },
  { value: 'custom', label: 'Personalizado' },
];

type IdleValue = { choice: string; custom: string };

const toIdle = (minutes: number): IdleValue => {
  const value = String(minutes);
  return IDLE_OPTIONS.some((o) => o.value === value) ? { choice: value, custom: '' } : { choice: 'custom', custom: value };
};

const fromIdle = (idle: IdleValue) => (idle.choice === 'custom' ? Number(idle.custom || 0) : Number(idle.choice));

const hoursInput = 'w-24 text-sm text-center border border-slate-200 rounded-lg px-3 py-2.5 text-slate-800 focus:ring-2 focus:ring-brand/20 focus:border-brand outline-none';

const LOCK_REASONS: Record<string, string> = {
  plan: 'No incluido en tu plan',
  platform: 'Desactivado por la plataforma',
  no_subscription: 'Requiere una suscripción activa',
};

const cardClass = 'bg-white rounded-2xl border border-slate-200/80 shadow-xs p-6 space-y-4';

type SectionId = 'empresa' | 'modulos' | 'moneda' | 'ayuda' | 'fases' | 'pagina' | 'reservas' | 'inasistencias' | 'penalidades' | 'salas' | 'walkin' | 'clases' | 'espera' | 'ventas' | 'presupuestos' | 'inventario' | 'comisiones' | 'fidelizacion' | 'membresias' | 'adelantos' | 'integraciones' | 'correo' | 'whatsapp' | 'grupos' | 'seguridad' | 'descargas';

const SECTION_GROUPS: { title: string; sections: { id: SectionId; label: string }[] }[] = [
  { title: 'Tu empresa', sections: [{ id: 'empresa', label: 'Datos y código' }, { id: 'modulos', label: 'Módulos' }, { id: 'moneda', label: 'Moneda' }, { id: 'ayuda', label: 'Autoayuda' }] },
  { title: 'Agenda y reservas', sections: [{ id: 'fases', label: 'Fases de la cita' }, { id: 'pagina', label: 'Página de reservas' }, { id: 'reservas', label: 'Reglas de reserva' }, { id: 'inasistencias', label: 'Si reserva en línea y no asiste' }, { id: 'penalidades', label: 'Penalidades' }, { id: 'salas', label: 'Salas y equipos' }, { id: 'walkin', label: 'Cola sin cita' }, { id: 'clases', label: 'Clases' }, { id: 'espera', label: 'Lista de espera' }] },
  { title: 'Ventas y cobros', sections: [{ id: 'ventas', label: 'Ventas y caja' }, { id: 'presupuestos', label: 'Presupuestos y planes' }, { id: 'inventario', label: 'Inventario y almacenes' }, { id: 'comisiones', label: 'Comisiones' }, { id: 'fidelizacion', label: 'Puntos y gift cards' }, { id: 'membresias', label: 'Membresías' }, { id: 'adelantos', label: 'Adelantos y links de pago' }, { id: 'integraciones', label: 'Integraciones' }] },
  { title: 'Mensajes', sections: [{ id: 'correo', label: 'Correo de tu empresa' }, { id: 'whatsapp', label: 'WhatsApp y asistente' }] },
  { title: 'Clientes', sections: [{ id: 'grupos', label: 'Grupos de clientes' }] },
  { title: 'Seguridad y registros', sections: [{ id: 'seguridad', label: 'Cierre de sesión' }, { id: 'descargas', label: 'Descargas de datos' }] },
];

type FieldKind = 'bool' | 'hours' | 'days' | 'minutes' | 'percent' | 'money' | 'number' | Record<string, string>;

const FACTORY_FIELDS: Partial<Record<SectionId, { path: string; label: string; kind: FieldKind }[]>> = {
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

const readPath = (source: unknown, path: string): unknown => path.split('.').reduce<unknown>((value, key) => (value && typeof value === 'object' ? (value as Record<string, unknown>)[key] : undefined), source);

const writePath = <T,>(source: T, path: string, value: unknown): T => {
  const [head, ...rest] = path.split('.');
  const base = (source && typeof source === 'object' ? source : {}) as Record<string, unknown>;
  return { ...base, [head]: rest.length ? writePath(base[head], rest.join('.'), value) : value } as T;
};

const sameValue = (a: unknown, b: unknown) => (typeof a === 'number' || typeof b === 'number' ? Number(a) === Number(b) : a === b);

const SECTION_LABELS = Object.fromEntries(SECTION_GROUPS.flatMap((g) => g.sections.map((s) => [s.id, s.label]))) as Record<SectionId, string>;

export default function TenantSettings() {
  const { user, loading: authLoading, refetchUser, can } = useAuth();
  const vocab = useVocabulary();
  const [data, setData] = useState<SettingsPayload | null>(null);
  const [modulesOff, setModulesOff] = useState<string[]>([]);
  const [statusNames, setStatusNames] = useState<Record<string, string>>({});
  const [bookingRules, setBookingRules] = useState<{ deadline: string; onMiss: OnMiss; release: string; cancel: string } | null>(null);
  const [equipmentDown, setEquipmentDown] = useState<EquipmentDown | null>(null);
  const [salesRules, setSalesRules] = useState<{ includeTax: boolean; taxRate: string; requireCash: boolean; partial: boolean; tolerance: string; autoRegister: boolean; refundDays: string; payFirst: boolean; arriveMinutes: string; reviewOver: string; approvalOver: string; tips: boolean; maxDiscount: string } | null>(null);
  const [commissionRules, setCommissionRules] = useState<{ base: 'net' | 'gross'; onProducts: boolean; onPackageUse: boolean; autoApprove: boolean } | null>(null);
  const [inventoryRules, setInventoryRules] = useState<{ allowNegative: boolean; consumeOnService: boolean; transferTwoStep: boolean; costMethod: CostMethod; alertMinStock: boolean } | null>(null);
  const [loyaltyRules, setLoyaltyRules] = useState<{ pointsEnabled: boolean; amountPerPoint: string; pointValue: string; minRedeemPoints: string; pointsValidityDays: string; giftCardsEnabled: boolean; giftCardValidityDays: string; vipMultiplier: string } | null>(null);
  const [quoteRules, setQuoteRules] = useState<{ validityDays: string; allowInstallments: boolean; autoCreateSale: boolean; trackClinicalZones: boolean; planValidityDays: string; cancelPolicy: QuoteCancelPolicy; portalAccept: boolean } | null>(null);
  const [walkinRules, setWalkinRules] = useState<{ selfCheckin: boolean; maxWait: string } | null>(null);
  const [classRules, setClassRules] = useState<{ waitlist: boolean; autoPromote: boolean; leaveHours: string } | null>(null);
  const [waitlistRules, setWaitlistRules] = useState<{ enabled: boolean; mode: 'all' | 'first'; hours: string; ready: boolean } | null>(null);
  const [graceDays, setGraceDays] = useState<string | null>(null);
  const [penaltyRules, setPenaltyRules] = useState<{ enabled: boolean; noShow: string; lateCancel: string; windowHours: number } | null>(null);
  const [misses, setMisses] = useState<{ action: MissAction; limit: string; days: string; lateCancel: boolean; windowHours: number; depositPercent: string } | null>(null);
  const [paymentRules, setPaymentRules] = useState<{ requireDeposit: boolean; depositMinutes: string; refundHours: string; onCancel: 'credit' | 'refund'; linkHours: string } | null>(null);
  const [idle, setIdle] = useState<IdleValue>({ choice: '30', custom: '' });
  const [idleRoles, setIdleRoles] = useState<{ id: string; name: string; value: IdleValue | null }[]>([]);
  const [helpOn, setHelpOn] = useState(true);
  const [mfaAdmin, setMfaAdmin] = useState(true);
  const [lockAttempts, setLockAttempts] = useState('5');
  const [mfaReady, setMfaReady] = useState(false);
  const [portalIdle, setPortalIdle] = useState<{ on: boolean } & IdleValue>({ on: false, choice: '30', custom: '' });
  const [groups, setGroups] = useState<{ inactive: string; frequent: string; vip: string; scope: string } | null>(null);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [message, setMessage] = useState<{ type: 'ok' | 'error'; text: string; section?: SectionId } | null>(null);
  const [active, setActive] = useState<SectionId>('empresa');
  const [baseline, setBaseline] = useState<Partial<Record<SectionId, string>>>({});
  const [externalDirty, setExternalDirty] = useState<Partial<Record<SectionId, boolean>>>({});
  const [pending, setPending] = useState<{ section?: SectionId; href?: string } | null>(null);
  const router = useRouter();

  const isAdmin = can('settings.view');
  const canSave = can('settings.edit');

  const apply = (payload: SettingsPayload) => {
    setData(payload);
    applyState(payload);
  };

  const applyState = (payload: SettingsPayload) => {
    setModulesOff(payload.modules.filter((m) => m.can_toggle && !m.enabled).map((m) => m.key));
    setStatusNames(Object.fromEntries(
      (payload.appointment_statuses ?? []).filter((s) => s.name !== s.default_name).map((s) => [s.key, s.name]),
    ));
    setBookingRules(payload.booking_rules ? {
      deadline: String(payload.booking_rules.confirm_deadline_hours),
      onMiss: payload.booking_rules.confirm_on_miss,
      release: String(payload.booking_rules.confirm_release_hours),
      cancel: String(payload.booking_rules.cancel_window_hours),
    } : null);
    setEquipmentDown(payload.resources ? payload.resources.equipment_down : null);
    setSalesRules(payload.sales_rules ? {
      includeTax: payload.sales_rules.prices_include_tax,
      taxRate: String(payload.sales_rules.tax_rate),
      requireCash: payload.sales_rules.require_open_cash,
      partial: payload.sales_rules.partial_payments,
      tolerance: String(payload.sales_rules.cash_tolerance),
      autoRegister: payload.sales_rules.auto_register ?? true,
      refundDays: String(payload.sales_rules.refund_days ?? 30),
      payFirst: payload.sales_rules.pay_before_service ?? true,
      arriveMinutes: String(payload.sales_rules.arrive_minutes ?? 15),
      reviewOver: String(payload.sales_rules.cash_review_over ?? 0),
      approvalOver: String(payload.sales_rules.refund_approval_over ?? 0),
      tips: payload.sales_rules.tips_enabled ?? false,
      maxDiscount: String(payload.sales_rules.max_discount ?? 0),
    } : null);
    setCommissionRules(payload.commission_rules ? {
      base: payload.commission_rules.base,
      onProducts: payload.commission_rules.on_products,
      onPackageUse: payload.commission_rules.on_package_use,
      autoApprove: payload.commission_rules.auto_approve,
    } : null);
    setInventoryRules(payload.inventory_rules ? {
      allowNegative: payload.inventory_rules.allow_negative,
      consumeOnService: payload.inventory_rules.consume_on_service,
      transferTwoStep: payload.inventory_rules.transfer_two_step,
      costMethod: payload.inventory_rules.cost_method,
      alertMinStock: payload.inventory_rules.alert_min_stock,
    } : null);
    setLoyaltyRules(payload.loyalty_rules ? {
      pointsEnabled: payload.loyalty_rules.points_enabled,
      amountPerPoint: String(payload.loyalty_rules.amount_per_point),
      pointValue: String(payload.loyalty_rules.point_value),
      minRedeemPoints: String(payload.loyalty_rules.min_redeem_points),
      pointsValidityDays: String(payload.loyalty_rules.points_validity_days),
      giftCardsEnabled: payload.loyalty_rules.gift_cards_enabled,
      giftCardValidityDays: String(payload.loyalty_rules.gift_card_validity_days),
      vipMultiplier: String(payload.loyalty_rules.vip_multiplier ?? 2),
    } : null);
    setQuoteRules(payload.quote_rules ? {
      validityDays: String(payload.quote_rules.validity_days),
      allowInstallments: payload.quote_rules.allow_installments,
      autoCreateSale: payload.quote_rules.auto_create_sale,
      trackClinicalZones: payload.quote_rules.track_clinical_zones,
      planValidityDays: String(payload.quote_rules.plan_validity_days ?? 365),
      cancelPolicy: payload.quote_rules.cancel_policy ?? 'unused_quote',
      portalAccept: payload.quote_rules.portal_accept ?? true,
    } : null);
    setPenaltyRules(payload.penalty_rules ? {
      enabled: payload.penalty_rules.enabled,
      noShow: String(payload.penalty_rules.no_show_percent),
      lateCancel: String(payload.penalty_rules.late_cancel_percent),
      windowHours: payload.penalty_rules.window_hours,
    } : null);
    setGraceDays(payload.membership_rules ? String(payload.membership_rules.grace_days) : null);
    setWalkinRules(payload.walkin_rules ? {
      selfCheckin: payload.walkin_rules.self_checkin,
      maxWait: String(payload.walkin_rules.max_wait),
    } : null);
    setClassRules(payload.classes_rules ? {
      waitlist: payload.classes_rules.waitlist,
      autoPromote: payload.classes_rules.auto_promote,
      leaveHours: String(payload.classes_rules.portal_leave_hours),
    } : null);
    setWaitlistRules(payload.waitlist_rules ? {
      enabled: payload.waitlist_rules.enabled,
      mode: payload.waitlist_rules.notify_mode,
      hours: String(payload.waitlist_rules.reply_hours),
      ready: payload.waitlist_rules.offers_ready !== false,
    } : null);
    setMisses(payload.booking_misses ? { action: payload.booking_misses.action, limit: String(payload.booking_misses.limit), days: String(payload.booking_misses.block_days), lateCancel: Boolean(payload.booking_misses.count_late_cancel), windowHours: payload.booking_misses.window_hours ?? 24, depositPercent: String(payload.booking_misses.deposit_percent ?? 50) } : null);
    setPaymentRules(payload.payment_rules ? {
      requireDeposit: payload.payment_rules.require_deposit,
      depositMinutes: String(payload.payment_rules.deposit_minutes),
      refundHours: String(payload.payment_rules.deposit_refund_hours),
      onCancel: payload.payment_rules.deposit_on_cancel === 'refund' ? 'refund' : 'credit',
      linkHours: String(payload.payment_rules.link_hours),
    } : null);
    setGroups(payload.customer_groups ? { inactive: String(payload.customer_groups.inactive_days), frequent: String(payload.customer_groups.frequent_visits), vip: String(payload.customer_groups.vip_spend), scope: payload.customer_groups.manager_scope ?? 'branch' } : null);
    setIdle(toIdle(payload.session_idle_minutes ?? 30));
    setIdleRoles((payload.session_idle_roles ?? []).map((role) => ({ id: role.id, name: role.name, value: role.minutes ? toIdle(role.minutes) : null })));
    setHelpOn(payload.help_enabled ?? true);
    setMfaAdmin(payload.mfa_admin ?? true);
    setLockAttempts(String(payload.lock_attempts ?? 5));
    setMfaReady(Boolean(payload.mfa_ready));
    const portalMinutes = payload.session_portal_idle_minutes ?? 0;
    setPortalIdle(portalMinutes > 0 ? { on: true, ...toIdle(portalMinutes) } : { on: false, choice: '30', custom: '' });
  };

  useEffect(() => {
    if (authLoading) return;

    if (!isAdmin) {
      setLoading(false);
      return;
    }

    api.get('/tenant-settings')
      .then((res) => apply(res.data))
      .catch(() => setMessage({ type: 'error', text: 'No se pudo cargar la configuración.' }))
      .finally(() => setLoading(false));
  }, [authLoading, isAdmin]);

  const setHours = (field: 'deadline' | 'release' | 'cancel', value: string) => {
    setMessage(null);
    setBookingRules((current) => (current ? { ...current, [field]: value.replace(/\D/g, '').slice(0, 3) } : current));
  };

  const toggleModule = (key: string) => {
    setMessage(null);
    setModulesOff((prev) => (prev.includes(key) ? prev.filter((k) => k !== key) : [...prev, key]));
  };

  const payloadOf = (id: SectionId): Record<string, unknown> | null => {
    switch (id) {
      case 'modulos': return { modules_off: [...modulesOff].sort() };
      case 'fases': return { appointment_statuses: statusNames };
      case 'ayuda': return { help_enabled: helpOn };
      case 'seguridad': return { session_idle_minutes: fromIdle(idle), session_idle_roles: Object.fromEntries(idleRoles.map((role) => [role.id, role.value ? fromIdle(role.value) : null])), session_portal_idle_minutes: portalIdle.on ? fromIdle(portalIdle) : 0, ...(user?.is_tenant_admin ? { mfa_admin: mfaAdmin, lock_attempts: Number(lockAttempts) } : {}) };
      case 'grupos': return groups ? { customer_groups: { inactive_days: Number(groups.inactive || 0), frequent_visits: Number(groups.frequent || 0), vip_spend: Number(groups.vip || 0), manager_scope: groups.scope } } : null;
      case 'salas': return equipmentDown ? { equipment_down: equipmentDown } : null;
      case 'ventas': return salesRules ? {
          sales_rules: {
            prices_include_tax: salesRules.includeTax,
            tax_rate: Number(salesRules.taxRate || 0),
            require_open_cash: salesRules.requireCash,
            partial_payments: salesRules.partial,
            cash_tolerance: Number(salesRules.tolerance || 0),
            auto_register: salesRules.autoRegister,
            refund_days: Number(salesRules.refundDays || 0),
            pay_before_service: salesRules.payFirst,
            arrive_minutes: Number(salesRules.arriveMinutes || 0),
            cash_review_over: Number(salesRules.reviewOver || 0),
            refund_approval_over: Number(salesRules.approvalOver || 0),
            tips_enabled: salesRules.tips,
            max_discount: Number(salesRules.maxDiscount || 0),
          },
        } : null;
      case 'inventario': return inventoryRules ? {
          inventory_rules: {
            allow_negative: inventoryRules.allowNegative,
            consume_on_service: inventoryRules.consumeOnService,
            transfer_two_step: inventoryRules.transferTwoStep,
            cost_method: inventoryRules.costMethod,
            alert_min_stock: inventoryRules.alertMinStock,
          },
        } : null;
      case 'comisiones': return commissionRules ? {
          commission_rules: {
            base: commissionRules.base,
            on_products: commissionRules.onProducts,
            on_package_use: commissionRules.onPackageUse,
            auto_approve: commissionRules.autoApprove,
          },
        } : null;
      case 'fidelizacion': return loyaltyRules ? {
          loyalty_rules: {
            points_enabled: loyaltyRules.pointsEnabled,
            amount_per_point: Number(loyaltyRules.amountPerPoint || 10),
            point_value: Number(loyaltyRules.pointValue || 0.5),
            min_redeem_points: Number(loyaltyRules.minRedeemPoints || 1),
            points_validity_days: Number(loyaltyRules.pointsValidityDays || 0),
            gift_cards_enabled: loyaltyRules.giftCardsEnabled,
            gift_card_validity_days: Number(loyaltyRules.giftCardValidityDays || 0),
            vip_multiplier: Math.min(5, Math.max(1, Number(loyaltyRules.vipMultiplier || 1))),
          },
        } : null;
      case 'presupuestos': return quoteRules ? {
          quote_rules: {
            validity_days: Number(quoteRules.validityDays || 0),
            allow_installments: quoteRules.allowInstallments,
            auto_create_sale: quoteRules.autoCreateSale,
            track_clinical_zones: quoteRules.trackClinicalZones,
            plan_validity_days: Number(quoteRules.planValidityDays || 0),
            cancel_policy: quoteRules.cancelPolicy,
            portal_accept: quoteRules.portalAccept,
          },
        } : null;
      case 'penalidades': return penaltyRules ? {
          penalty_rules: {
            enabled: penaltyRules.enabled,
            no_show_percent: Number(penaltyRules.noShow || 0),
            late_cancel_percent: Number(penaltyRules.lateCancel || 0),
          },
        } : null;
      case 'membresias': return graceDays !== null ? { membership_rules: { grace_days: Number(graceDays || 0) } } : null;
      case 'walkin': return walkinRules ? {
          walkin_rules: {
            self_checkin: walkinRules.selfCheckin,
            max_wait: Number(walkinRules.maxWait || 90),
          },
        } : null;
      case 'clases': return classRules ? {
          classes_rules: {
            waitlist: classRules.waitlist,
            auto_promote: classRules.autoPromote,
            portal_leave_hours: Number(classRules.leaveHours || 0),
          },
        } : null;
      case 'espera': return waitlistRules ? {
          waitlist_rules: {
            enabled: waitlistRules.enabled,
            notify_mode: waitlistRules.mode,
            reply_hours: Number(waitlistRules.hours || 2),
          },
        } : null;
      case 'inasistencias': return misses ? { booking_misses: { action: misses.action, limit: Number(misses.limit || 1), block_days: Number(misses.days || 0), count_late_cancel: misses.lateCancel, ...(misses.action === 'deposit' ? { deposit_percent: Math.min(100, Math.max(1, Number(misses.depositPercent || 50))) } : {}) } } : null;
      case 'adelantos': return paymentRules ? {
          payment_rules: {
            require_deposit: paymentRules.requireDeposit,
            deposit_minutes: Number(paymentRules.depositMinutes || 0),
            deposit_refund_hours: Number(paymentRules.refundHours || 0),
            deposit_on_cancel: paymentRules.onCancel,
            link_hours: Number(paymentRules.linkHours || 0),
          },
        } : null;
      case 'reservas': return bookingRules ? {
          booking_rules: {
            confirm_deadline_hours: Number(bookingRules.deadline || 0),
            confirm_on_miss: bookingRules.onMiss,
            confirm_release_hours: Number(bookingRules.release || 0),
            cancel_window_hours: Number(bookingRules.cancel || 0),
          },
        } : null;
      default: return null;
    }
  };

  const snapshot = (id: SectionId) => {
    const payload = payloadOf(id);
    return payload ? JSON.stringify(payload) : undefined;
  };

  const ALL_IDS = SECTION_GROUPS.flatMap((g) => g.sections.map((s) => s.id));

  useEffect(() => {
    if (!data) return;
    setBaseline(Object.fromEntries(ALL_IDS.map((id) => [id, snapshot(id)])));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [data]);

  const isDirty = (id: SectionId) => Boolean(externalDirty[id]) || (baseline[id] !== undefined && snapshot(id) !== baseline[id]);

  const dirtyHandlers = useMemo(() => Object.fromEntries(SECTION_GROUPS.flatMap((g) => g.sections.map((s) => [s.id, (dirty: boolean) => {
    setExternalDirty((current) => (Boolean(current[s.id]) === dirty ? current : { ...current, [s.id]: dirty }));
  }]))) as Record<SectionId, (dirty: boolean) => void>, []);
  const markExternal = (id: SectionId) => dirtyHandlers[id];

  const saveSection = async (id: SectionId) => {
    const payload = payloadOf(id);
    if (!payload) return;
    try {
      setSaving(true);
      setMessage(null);
      const res = await api.put('/tenant-settings', payload);
      apply(res.data);
      await refetchUser();
      setMessage({ type: 'ok', text: 'Guardado.', section: id });
    } catch (err: any) {
      const errors = err.response?.data?.errors;
      const first = errors ? (Object.values(errors)[0] as string[])[0] : null;
      setMessage({ type: 'error', text: first || err.response?.data?.message || 'No se pudo guardar.', section: id });
    } finally {
      setSaving(false);
    }
  };

  const activeDirty = data ? isDirty(active) : false;

  useEffect(() => {
    const fromHash = () => {
      const hash = window.location.hash.replace('#', '') as SectionId;
      if ((hash as string) === 'vocabulario') { router.replace('/personalization#vocabulario'); return; }
      if (ALL_IDS.includes(hash)) setActive(hash);
    };
    fromHash();
    window.addEventListener('hashchange', fromHash);
    return () => window.removeEventListener('hashchange', fromHash);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  useEffect(() => {
    if (!activeDirty) return;
    const onUnload = (event: BeforeUnloadEvent) => { event.preventDefault(); event.returnValue = ''; };
    const onClick = (event: MouseEvent) => {
      const link = (event.target as HTMLElement | null)?.closest?.('a[href]') as HTMLAnchorElement | null;
      if (!link || link.target === '_blank' || event.metaKey || event.ctrlKey) return;
      const url = new URL(link.href, window.location.href);
      if (url.origin !== window.location.origin || url.pathname === window.location.pathname) return;
      event.preventDefault();
      event.stopPropagation();
      setPending({ href: url.pathname + url.search + url.hash });
    };
    window.addEventListener('beforeunload', onUnload);
    document.addEventListener('click', onClick, true);
    return () => {
      window.removeEventListener('beforeunload', onUnload);
      document.removeEventListener('click', onClick, true);
    };
  }, [activeDirty]);

  const openSection = (id: SectionId, force = false) => {
    if (id === active) return;
    if (!force && activeDirty) {
      setPending({ section: id });
      return;
    }
    setMessage(null);
    setActive(id);
    window.history.replaceState(null, '', `#${id}`);
  };

  const leave = () => {
    const target = pending;
    setPending(null);
    if (data) apply(data);
    setExternalDirty({});
    if (target?.section) openSection(target.section, true);
    else if (target?.href) router.push(target.href);
  };

  if (authLoading || loading) {
    return (
      <div className="min-h-[60vh] flex items-center justify-center">
        <Loader2 className="w-8 h-8 text-brand-accent animate-spin" />
      </div>
    );
  }

  if (!isAdmin || !data) {
    return (
      <div className="max-w-2xl mx-auto pt-10 font-sans text-[#1F2937]">
        <div className="bg-white rounded-3xl border border-slate-200/80 shadow-xs p-8 flex items-start gap-4">
          <span className="p-3 bg-brand-soft/20 text-brand-ink rounded-2xl shrink-0">
            <Lock className="w-6 h-6" />
          </span>
          <div className="space-y-2">
            <h1 className="text-xl font-black text-brand-ink tracking-tight">Configuración de la empresa</h1>
            <p className="text-sm text-slate-500 font-medium leading-relaxed">
              {message?.text ?? 'Solo el administrador de la empresa puede ver y cambiar esta configuración.'}
            </p>
          </div>
        </div>
      </div>
    );
  }

  const renderIdle = (row: string, label: string, value: IdleValue, change: (next: IdleValue) => void, inputId: string) => (
    <div className="flex flex-wrap items-center gap-3" data-row={row}>
      <span className="text-sm font-semibold text-slate-800">{label}</span>
      <div className="w-48">
        <Select
          ariaLabel={label}
          options={IDLE_OPTIONS}
          value={value.choice}
          onChange={(e) => { if (e.target.value === '') return; setMessage(null); change({ choice: String(e.target.value), custom: value.custom || '30' }); }}
        />
      </div>
      {value.choice === 'custom' ? (
        <>
          <input id={inputId} inputMode="numeric" aria-label="Minutos sin actividad" value={value.custom} onChange={(e) => { setMessage(null); change({ ...value, custom: e.target.value.replace(/\D/g, '').slice(0, 4) }); }} className={hoursInput} />
          <span className="text-sm text-slate-600">minutos sin actividad.</span>
          <span className="w-full text-xs text-slate-500">Entre 5 minutos y 1440 (24 horas).</span>
        </>
      ) : (
        <span className="text-sm text-slate-600">sin actividad.</span>
      )}
    </div>
  );

  const toggleable = data.modules.filter((m) => m.can_toggle);
  const core = data.modules.filter((m) => m.locked === 'core');
  const unavailable = data.modules.filter((m) => !m.can_toggle && m.locked !== 'core');

  const available: Record<SectionId, boolean> = {
    empresa: true,
    modulos: true,
    moneda: true,
    ayuda: Boolean(user?.is_tenant_admin),
    fases: (data.appointment_statuses?.length ?? 0) > 0,
    pagina: true,
    reservas: Boolean(bookingRules),
    inasistencias: Boolean(misses),
    salas: Boolean(equipmentDown),
    walkin: Boolean(walkinRules),
    clases: Boolean(classRules),
    espera: Boolean(waitlistRules),
    penalidades: Boolean(penaltyRules),
    ventas: Boolean(salesRules),
    presupuestos: Boolean(quoteRules),
    inventario: Boolean(inventoryRules),
    comisiones: Boolean(commissionRules),
    fidelizacion: Boolean(loyaltyRules),
    membresias: graceDays !== null,
    adelantos: Boolean(paymentRules),
    integraciones: Boolean(paymentRules),
    correo: true,
    whatsapp: true,
    grupos: Boolean(groups),
    seguridad: true,
    descargas: can('users.view'),
  };

  const index = SECTION_GROUPS
    .map((group) => ({ ...group, sections: group.sections.filter((s) => available[s.id]) }))
    .filter((group) => group.sections.length > 0);

  const current: SectionId = available[active] ? active : 'empresa';
  const show = (id: SectionId) => current === id;

  const currentShape = (id: SectionId): Record<string, unknown> | null => {
    const payload = payloadOf(id);
    if (!payload) return null;
    return id === 'salas' ? { resources: { equipment_down: payload.equipment_down } } : payload;
  };

  const showValue = (kind: FieldKind, value: unknown) => {
    if (typeof kind === 'object') return kind[String(value)] ?? String(value);
    if (kind === 'bool') return value ? 'Sí' : 'No';
    const amount = Number(value);
    if (kind === 'hours') return amount === 1 ? '1 hora' : `${amount} horas`;
    if (kind === 'days') return amount === 1 ? '1 día' : `${amount} días`;
    if (kind === 'minutes') return amount === 0 ? 'Nunca' : `${amount} min`;
    if (kind === 'percent') return `${amount} %`;
    if (kind === 'money') return `${currencySymbol()} ${amount}`;
    return String(amount);
  };

  const changedFields = (id: SectionId) => {
    const shape = currentShape(id);
    if (!shape || !data?.factory) return [];
    return (FACTORY_FIELDS[id] ?? []).flatMap((field) => {
      const now = readPath(shape, field.path);
      const factory = readPath(data.factory, field.path);
      if (now === undefined || factory === undefined || factory === null || sameValue(now, factory)) return [];
      return [{ ...field, now, factory }];
    });
  };

  const resetField = (id: SectionId, path: string) => {
    const shape = currentShape(id);
    if (!data || !shape || !data.factory) return;
    let merged: SettingsPayload = data;
    for (const field of FACTORY_FIELDS[id] ?? []) {
      const now = readPath(shape, field.path);
      if (now !== undefined) merged = writePath(merged, field.path, now);
    }
    merged = writePath(merged, path, readPath(data.factory, path));
    setMessage(null);
    applyState(merged);
  };

  const factoryBox = (id: SectionId) => {
    const changed = changedFields(id);
    if (changed.length === 0) return null;
    return (
      <div className="rounded-xl border border-amber-200 bg-amber-50/60 px-4 py-3 space-y-2" data-factory-box={id}>
        <p className="text-xs font-semibold text-amber-800">Valores distintos a los de fábrica de tu rubro</p>
        <ul className="space-y-1.5">
          {changed.map((field) => (
            <li key={field.path} className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 text-sm" data-factory-field={field.path}>
              <span className="text-slate-700">
                <span className="font-semibold">{field.label}:</span> {showValue(field.kind, field.now)}
                <span className="text-slate-500"> · de fábrica: {showValue(field.kind, field.factory)}</span>
              </span>
              <button
                type="button"
                onClick={() => resetField(id, field.path)}
                disabled={!canSave}
                className="text-xs font-semibold text-brand-ink hover:underline disabled:opacity-50 disabled:no-underline"
                data-factory-reset={field.path}
              >
                Restablecer
              </button>
            </li>
          ))}
        </ul>
        <p className="text-[11px] text-slate-500">Al restablecer se pone el valor de fábrica; recuerda guardar.</p>
      </div>
    );
  };

  const saveBar = (id: SectionId) => (
    <>
    {factoryBox(id)}
    <div className="flex flex-wrap items-center justify-end gap-4 pt-4 border-t border-slate-100" data-save-bar={id}>
      {message?.section === id && (
        <span className={`text-sm font-medium ${message.type === 'ok' ? 'text-emerald-600' : 'text-red-600'}`} data-save-message>{message.text}</span>
      )}
      {isDirty(id) && message?.section !== id && <span className="text-xs text-amber-700" data-unsaved>Tienes cambios sin guardar.</span>}
      <Button
        type="button"
        data-save-section={id}
        onClick={() => saveSection(id)}
        disabled={saving || !canSave || !isDirty(id)}
        title={canSave ? undefined : 'Tu cuenta puede ver la configuración, pero no cambiarla.'} variant="primary"
      >
        {saving ? 'Guardando...' : 'Guardar'}
      </Button>
    </div>
    </>
  );

  return (
    <div className="space-y-6 pb-10 font-sans text-[#1F2937]">
      <div>
        <h1 className="text-2xl font-black text-brand-ink tracking-tight">Configuración de la empresa</h1>
        <p className="text-sm text-slate-500 font-medium">Elige una sección a la izquierda. Cada sección se guarda con su propio botón.</p>
      </div>

      <div className="lg:hidden" data-settings-select>
        <Select
          ariaLabel="Sección"
          clearable={false}
          value={current}
          onChange={(e) => { if (e.target.value) openSection(e.target.value as SectionId); }}
          options={index.flatMap((group) => group.sections.map((s) => ({ value: s.id, label: `${group.title} · ${s.label}` })))}
        />
        <Link href="/settings/reglas" data-rules-link-mobile className="mt-2 inline-flex items-center gap-2 text-sm font-semibold text-brand-accent">
          <ListOrdered size={15} /> Todas las reglas del negocio
        </Link>
      </div>

      <div className="grid grid-cols-1 lg:grid-cols-[15rem_minmax(0,1fr)] gap-6 items-start">
        <nav className="hidden lg:block sticky top-4 bg-white rounded-2xl border border-slate-200/80 shadow-xs p-3 space-y-3" aria-label="Secciones de la configuración" data-settings-index>
          {index.map((group) => (
            <div key={group.title}>
              <span className="block px-3 pb-1 text-xs font-bold text-brand-ink">{group.title}</span>
              {group.sections.map((s) => {
                const selected = current === s.id;
                return (
                  <button
                    key={s.id}
                    type="button"
                    data-section-link={s.id}
                    aria-current={selected ? 'page' : undefined}
                    onClick={() => openSection(s.id)}
                    className={`w-full flex items-center justify-between gap-2 text-left px-3 py-1.5 rounded-lg text-sm transition-colors ${
                      selected ? 'bg-brand-soft/20 text-brand-ink font-semibold' : 'text-slate-600 hover:bg-slate-50 hover:text-brand-ink'
                    }`}
                  >
                    <span className="truncate">{s.label}</span>
                    {selected && activeDirty && <span className="w-2 h-2 rounded-full bg-amber-500 shrink-0" title="Cambios sin guardar" />}
                  </button>
                );
              })}
            </div>
          ))}
          <div className="border-t border-slate-100 pt-3">
            <Link href="/settings/reglas" data-rules-link className="flex items-center gap-2 px-3 py-1.5 rounded-lg text-sm font-semibold text-brand-accent hover:bg-slate-50">
              <ListOrdered size={15} /> Todas las reglas del negocio
            </Link>
          </div>
        </nav>

        <div className="min-w-0 space-y-6" data-settings-section={current}>
      {show('empresa') && (
      <section className={cardClass}>
        <SectionTitle>
          <Building2 className="w-4 h-4 text-brand-accent" /> Datos y código
        </SectionTitle>
        <dl className="grid grid-cols-2 md:grid-cols-4 gap-4 text-sm">
          {[
            ['Nombre', data.tenant.name],
            ['Rubro', data.tenant.business_type_name ?? '—'],
            ['Plan', data.tenant.plan_name ?? 'Sin plan activo'],
            ['Código de empresa', data.tenant.code],
          ].map(([label, value]) => (
            <div key={label}>
              <dt className="text-[11px] font-bold text-slate-500 uppercase tracking-wider">{label}</dt>
              <dd className="font-semibold text-slate-800">{value}</dd>
            </div>
          ))}
        </dl>
        <p className="text-xs text-slate-400">
          Tus clientes usan el código de empresa para crear su cuenta. El rubro y el plan los cambia el equipo de la plataforma.
        </p>
      </section>
      )}

      {show('modulos') && (
      <section className={cardClass}>
        <div>
          <SectionTitle>
            <Puzzle className="w-4 h-4 text-brand-accent" /> Módulos
          </SectionTitle>
          <p className="text-xs text-slate-500 font-medium mt-1">
            Puedes apagar los módulos que no uses y volver a encenderlos cuando quieras. Al apagar uno deja de verse en el menú de todo tu equipo.
          </p>
        </div>

        {toggleable.length === 0 ? (
          <p className="text-sm text-slate-500">Tu empresa no tiene módulos opcionales disponibles.</p>
        ) : (
          <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-2">
            {toggleable.map((module) => {
              const isOn = !modulesOff.includes(module.key);
              return (
                <label
                  key={module.key}
                  className="flex items-center justify-between gap-3 border border-slate-200 rounded-xl px-4 py-3 cursor-pointer hover:bg-slate-50 transition-colors"
                >
                  <span className="flex items-center gap-1.5 min-w-0">
                    <span className={`text-sm font-semibold ${isOn ? 'text-slate-800' : 'text-slate-400'}`}>{module.name}</span>
                    {MODULE_HINTS[module.key] && <InfoTip text={MODULE_HINTS[module.key]} title={module.name} label={`Qué permite ${module.name}`} />}
                  </span>
                  <Switch checked={isOn} onChange={() => toggleModule(module.key)} label={module.name} />
                </label>
              );
            })}
          </div>
        )}

        {(core.length > 0 || unavailable.length > 0) && (
          <div className="grid grid-cols-1 md:grid-cols-2 gap-6 pt-2 border-t border-slate-100">
            {core.length > 0 && (
              <div className="space-y-2" data-core-modules>
                <span className="text-[11px] font-bold text-slate-500 uppercase tracking-wider">Siempre activos</span>
                <p className="text-xs text-slate-500">Son la base del sistema y vienen en todos los planes: no se apagan.</p>
                <ul className="flex flex-wrap gap-1.5">
                  {core.map((module) => (
                    <li key={module.key} className="inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-emerald-50 text-emerald-700 text-xs font-semibold">
                      <Check className="w-3 h-3 shrink-0" /> {module.name}
                    </li>
                  ))}
                </ul>
              </div>
            )}
            {unavailable.length > 0 && (
            <div className="space-y-2">
              <span className="text-[11px] font-bold text-slate-500 uppercase tracking-wider">No disponibles para tu empresa</span>
              <ul className="space-y-1.5">
                {unavailable.map((module) => (
                  <li key={module.key} className="flex items-center justify-between gap-2 text-sm text-slate-400">
                    <span className="flex items-center gap-2">
                      <Lock className="w-3.5 h-3.5 shrink-0" /> {module.name}
                    </span>
                    <span className="text-[11px] font-medium shrink-0">{module.locked ? LOCK_REASONS[module.locked] : ''}</span>
                  </li>
                ))}
              </ul>
              {unavailable.some((module) => module.locked === 'plan') && can('admin.plan') && (
                <Link href="/companies?tab=plan" data-upgrade-plan className="inline-flex items-center gap-1.5 mt-1 px-3.5 py-2 text-xs font-bold bg-brand text-white rounded-xl hover:bg-brand-hover">
                  Mejorar plan
                </Link>
              )}
            </div>
            )}
          </div>
        )}
        {saveBar('modulos')}
      </section>
      )}


      {show('fases') && (data.appointment_statuses?.length ?? 0) > 0 && (
        <section className={cardClass}>
          <div>
            <SectionTitle>
              <CalendarCheck className="w-4 h-4 text-brand-accent" /> Fases de la cita
            </SectionTitle>
            <p className="text-xs text-slate-500 font-medium mt-1">
              Las fases por las que pasa una cita son fijas. Puedes cambiar el nombre con que las ve tu equipo; deja un campo vacío para usar el nombre de siempre.
            </p>
          </div>
          <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-4">
            {data.appointment_statuses!.map((status, index) => (
              <div key={status.key}>
                <label className="block text-[11px] font-bold text-slate-600 uppercase tracking-wider mb-1.5">
                  {index + 1}. {status.default_name}
                </label>
                <input
                  type="text"
                  maxLength={30}
                  aria-label={`Nombre de la fase ${status.default_name}`}
                  value={statusNames[status.key] ?? ''}
                  onChange={(e) => { setMessage(null); setStatusNames({ ...statusNames, [status.key]: e.target.value }); }}
                  placeholder={status.default_name}
                  className="w-full text-sm border border-slate-200 rounded-lg px-3.5 py-2.5 text-slate-800 focus:ring-2 focus:ring-brand/20 focus:border-brand outline-none"
                />
              </div>
            ))}
          </div>
          {saveBar('fases')}
        </section>
      )}

      {show('reservas') && bookingRules && (
        <section className={cardClass} data-card="booking-rules">
          <div>
            <SectionTitle>
              <ClipboardCheck className="w-4 h-4 text-brand-accent" /> Reglas de reserva
            </SectionTitle>
            <p className="text-xs text-slate-500 font-medium mt-1">
              Cuánto tiempo tienen tus clientes para confirmar y para cancelar, y qué hace el sistema con una cita que nadie confirmó.
            </p>
          </div>

          {!data.booking_rules?.uses_confirmation ? (
            <p className="text-sm text-slate-500">Tu rubro no usa el paso de confirmación: las citas se agendan ya confirmadas.</p>
          ) : (
            <>
              <div className="flex flex-wrap items-center gap-3">
                <label htmlFor="confirm-deadline" className="text-sm font-semibold text-slate-800">La cita debe estar confirmada</label>
                <input
                  id="confirm-deadline"
                  inputMode="numeric"
                  data-rule="confirm_deadline_hours"
                  value={bookingRules.deadline}
                  onChange={(e) => setHours('deadline', e.target.value)}
                  className={hoursInput}
                />
                <span className="text-sm text-slate-600">horas antes de su inicio.</span>
                <span className="w-full text-xs text-slate-500">
                  {Number(bookingRules.deadline || 0) === 0
                    ? 'Con 0 no hay plazo: una cita puede quedar pendiente hasta su hora.'
                    : 'Las citas agendadas con menos anticipación que este plazo no cuentan: nadie tuvo tiempo de confirmarlas.'}
                </span>
              </div>

              {Number(bookingRules.deadline || 0) > 0 && (
                <div className="space-y-2">
                  <span className="block text-[11px] font-bold text-slate-600 uppercase tracking-wider">Si llega el plazo y sigue sin confirmar</span>
                  <div className="grid grid-cols-1 md:grid-cols-3 gap-3" role="radiogroup" aria-label="Si la cita no se confirma a tiempo">
                    {ON_MISS_OPTIONS.map((option) => {
                      const chosen = bookingRules.onMiss === option.id;
                      return (
                        <OptionCard
                          key={option.id}
                          type="button"
                          role="radio"
                          aria-checked={chosen}
                          data-on-miss={option.id}
                          onClick={() => { setMessage(null); setBookingRules({ ...bookingRules, onMiss: option.id }); }} selected={chosen} className="flex items-start gap-3 text-left rounded-xl border px-4 py-3 transition-colors"
                        >
                          <span className={`p-2 rounded-lg shrink-0 ${chosen ? 'bg-brand text-brand-soft' : 'bg-slate-100 text-slate-500'}`}>{option.icon}</span>
                          <span>
                            <span className="block text-sm font-bold text-brand-ink">{option.title}</span>
                            <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">{option.hint}</span>
                          </span>
                        </OptionCard>
                      );
                    })}
                  </div>
                </div>
              )}

              {Number(bookingRules.deadline || 0) > 0 && bookingRules.onMiss === 'notify_release' && (
                <div className="flex flex-wrap items-center gap-3" data-row="release-hours">
                  <label htmlFor="confirm-release" className="text-sm font-semibold text-slate-800">Liberar la cita si sigue sin confirmar</label>
                  <input
                    id="confirm-release"
                    inputMode="numeric"
                    data-rule="confirm_release_hours"
                    value={bookingRules.release}
                    onChange={(e) => setHours('release', e.target.value)}
                    className={hoursInput}
                  />
                  <span className="text-sm text-slate-600">horas antes de su inicio.</span>
                  <span className="w-full text-xs text-slate-500">Debe ser un número menor que el plazo para confirmar.</span>
                </div>
              )}
            </>
          )}

          <div className="flex flex-wrap items-center gap-3 pt-4 border-t border-slate-100">
            <label htmlFor="cancel-window" className="text-sm font-semibold text-slate-800">El cliente puede cancelar o cambiar su cita hasta</label>
            <input
              id="cancel-window"
              inputMode="numeric"
              data-rule="cancel_window_hours"
              value={bookingRules.cancel}
              onChange={(e) => setHours('cancel', e.target.value)}
              className={hoursInput}
            />
            <span className="text-sm text-slate-600">horas antes de su inicio.</span>
            <span className="w-full text-xs text-slate-500">Pasado ese momento, en el portal ya no puede hacerlo y debe comunicarse con la sede.</span>
          </div>
          {saveBar('reservas')}
        </section>
      )}

      {show('salas') && equipmentDown && (
        <section className={cardClass} data-card="resources-rules">
          <div>
            <SectionTitle>
              <DoorOpen className="w-4 h-4 text-brand-accent" /> Salas y equipos
            </SectionTitle>
            <p className="text-xs text-slate-500 font-medium mt-1">
              Qué pasa con una sala cuando un equipo instalado en ella queda fuera de uso. La sala de cada equipo se indica al registrarlo.
            </p>
          </div>
          <div className="grid grid-cols-1 md:grid-cols-3 gap-3" role="radiogroup" aria-label="Si un equipo de una sala queda fuera de uso">
            {EQUIPMENT_DOWN_OPTIONS.map((option) => {
              const chosen = equipmentDown === option.id;
              return (
                <OptionCard
                  key={option.id}
                  type="button"
                  role="radio"
                  aria-checked={chosen}
                  data-equipment-down={option.id}
                  onClick={() => { setMessage(null); setEquipmentDown(option.id); }} selected={chosen} className="flex items-start gap-3 text-left rounded-xl border px-4 py-3 transition-colors"
                >
                  <span className={`p-2 rounded-lg shrink-0 ${chosen ? 'bg-brand text-brand-soft' : 'bg-slate-100 text-slate-500'}`}>{option.icon}</span>
                  <span>
                    <span className="block text-sm font-bold text-brand-ink">{option.title}</span>
                    <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">{option.hint}</span>
                  </span>
                </OptionCard>
              );
            })}
          </div>
          {saveBar('salas')}
        </section>
      )}

      {show('walkin') && walkinRules && (
        <section className={cardClass} data-card="walkin-rules">
          <div>
            <SectionTitle>
              <ListOrdered className="w-4 h-4 text-brand-accent" /> Cola sin cita
            </SectionTitle>
            <p className="text-xs text-slate-500 font-medium mt-1">
              Para quien llega sin cita y espera su turno, como en una barbería.
            </p>
          </div>

          <div className="flex items-center justify-between gap-4">
            <div>
              <span className="block text-sm font-semibold text-slate-800">Kiosko para que se anoten solos</span>
              <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
                Una tableta en la entrada donde la persona escribe su celular, elige el servicio y recibe su turno.
              </span>
              {walkinRules.selfCheckin && user?.tenant?.code && (
                <a href={`/kiosko/${user.tenant.code}`} target="_blank" rel="noreferrer" data-kiosk-link className="inline-block mt-1.5 text-xs font-semibold text-brand-ink hover:text-brand-accent underline underline-offset-2">
                  Abrir el kiosko en esta pantalla
                </a>
              )}
            </div>
            <Switch
              checked={walkinRules.selfCheckin}
              onChange={(checked) => { setMessage(null); setWalkinRules({ ...walkinRules, selfCheckin: checked }); }}
              label="Kiosko para que se anoten solos"
            />
          </div>

          {walkinRules.selfCheckin && (
            <div className="flex flex-wrap items-center gap-3 pt-4 border-t border-slate-100">
              <label htmlFor="walkin-max-wait" className="text-sm font-semibold text-slate-800">En el kiosko, no anotar si la espera pasa de</label>
              <input
                id="walkin-max-wait"
                inputMode="numeric"
                data-rule="max_wait"
                value={walkinRules.maxWait}
                onChange={(e) => { setMessage(null); setWalkinRules({ ...walkinRules, maxWait: e.target.value.replace(/\D/g, '').slice(0, 3) }); }}
                className={hoursInput}
              />
              <span className="text-sm text-slate-600">minutos.</span>
              <span className="w-full text-xs text-slate-500">Si la espera es mayor, el kiosko le sugiere reservar una cita. Recepción sí puede anotarlo igual. Va de 10 a 300 minutos.</span>
            </div>
          )}

          {saveBar('walkin')}
        </section>
      )}

      {show('clases') && classRules && (
        <section className={cardClass} data-card="classes-rules">
          <div>
            <SectionTitle>
              <Users className="w-4 h-4 text-brand-accent" /> Clases
            </SectionTitle>
            <p className="text-xs text-slate-500 font-medium mt-1">
              Para clases grupales con cupos, como yoga o pilates.
            </p>
          </div>

          <div className="flex items-center justify-between gap-4">
            <div>
              <span className="block text-sm font-semibold text-slate-800">Lista de espera cuando la clase se llena</span>
              <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">Quien quiere entrar a una clase llena queda anotado en orden de llegada. Si está apagado, la clase llena ya no recibe a nadie más.</span>
            </div>
            <Switch checked={classRules.waitlist} onChange={(checked) => { setMessage(null); setClassRules({ ...classRules, waitlist: checked }); }} label="Lista de espera cuando la clase se llena" />
          </div>

          {classRules.waitlist && (
            <div className="flex items-center justify-between gap-4 pt-4 border-t border-slate-100">
              <div>
                <span className="block text-sm font-semibold text-slate-800">Dar el cupo libre al primero en espera</span>
                <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">Cuando alguien sale, el primero de la lista entra solo y le llega un aviso. Si está apagado, recepción lo pasa a mano.</span>
              </div>
              <Switch checked={classRules.autoPromote} onChange={(checked) => { setMessage(null); setClassRules({ ...classRules, autoPromote: checked }); }} label="Dar el cupo libre al primero en espera" />
            </div>
          )}

          <div className="flex flex-wrap items-center gap-3 pt-4 border-t border-slate-100">
            <label htmlFor="classes-leave-hours" className="text-sm font-semibold text-slate-800">Desde el portal, se puede salir de una clase hasta</label>
            <input
              id="classes-leave-hours"
              inputMode="numeric"
              data-rule="portal_leave_hours"
              value={classRules.leaveHours}
              onChange={(e) => { setMessage(null); setClassRules({ ...classRules, leaveHours: e.target.value.replace(/\D/g, '').slice(0, 3) }); }}
              className={hoursInput}
            />
            <span className="text-sm text-slate-600">horas antes.</span>
            <span className="w-full text-xs text-slate-500">Después, el cliente tiene que avisar a la empresa. Con 0 puede salir hasta que empieza la clase.</span>
          </div>

          {saveBar('clases')}
        </section>
      )}

      {show('espera') && waitlistRules && (
        <section className={cardClass} data-card="waitlist-rules">
          <div>
            <SectionTitle>
              <Hourglass className="w-4 h-4 text-brand-accent" /> Lista de espera
            </SectionTitle>
            <p className="text-xs text-slate-500 font-medium mt-1">
              Para quien no encontró horario: cuando se libera uno que le sirve, se le avisa por correo para que lo tome.
            </p>
          </div>

          <div className="flex items-center justify-between gap-4">
            <div>
              <span className="block text-sm font-semibold text-slate-800">Usar la lista de espera</span>
              <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
                Si la apagas, nadie recibe avisos de horarios libres y en el portal ya no aparece la opción de anotarse. Lo que ya está anotado se conserva.
              </span>
            </div>
            <Switch
              checked={waitlistRules.enabled}
              onChange={(checked) => { setMessage(null); setWaitlistRules({ ...waitlistRules, enabled: checked }); }}
              label="Usar la lista de espera"
            />
          </div>

          {waitlistRules.enabled && (
            <div className="pt-4 border-t border-slate-100 space-y-3">
              <span className="block text-sm font-semibold text-slate-800">Cuando se libera un horario, avisar</span>
              <div className="grid grid-cols-1 md:grid-cols-2 gap-3" role="radiogroup" aria-label="A quién avisar cuando se libera un horario">
                {[
                  { id: 'all' as const, title: 'A todos los que encajan', hint: 'Se avisa a la vez a todas las personas a las que les sirve ese horario. Lo toma quien reserve primero.' },
                  { id: 'first' as const, title: 'Solo al primero, en orden', hint: 'Se avisa a una persona a la vez, según su orden en la lista (primero las marcadas con prioridad). Si no responde a tiempo, se avisa a la siguiente.' },
                ].map((option) => {
                  const chosen = waitlistRules.mode === option.id;
                  return (
                    <OptionCard
                      key={option.id}
                      type="button"
                      role="radio"
                      aria-checked={chosen}
                      data-waitlist-mode={option.id}
                      onClick={() => { setMessage(null); setWaitlistRules({ ...waitlistRules, mode: option.id }); }} selected={chosen} className="flex items-start gap-3 text-left rounded-xl border px-4 py-3 transition-colors"
                    >
                      <span className="min-w-0">
                        <span className="block text-sm font-bold text-slate-800">{option.title}</span>
                        <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">{option.hint}</span>
                      </span>
                    </OptionCard>
                  );
                })}
              </div>

              {waitlistRules.mode === 'first' && (
                <div className="flex flex-wrap items-center gap-3">
                  <label htmlFor="waitlist-reply-hours" className="text-sm font-semibold text-slate-800">Cada persona tiene</label>
                  <input
                    id="waitlist-reply-hours"
                    inputMode="numeric"
                    data-rule="reply_hours"
                    value={waitlistRules.hours}
                    onChange={(e) => { setMessage(null); setWaitlistRules({ ...waitlistRules, hours: e.target.value.replace(/\D/g, '').slice(0, 2) }); }}
                    className={hoursInput}
                  />
                  <span className="text-sm text-slate-600">horas para tomar el horario antes de pasar a la siguiente.</span>
                  <span className="w-full text-xs text-slate-500">Va de 1 a 72 horas. Si la cita empieza antes, el plazo termina a la hora de la cita.</span>
                  {!waitlistRules.ready && (
                    <span className="w-full text-xs font-semibold text-amber-700">Falta actualizar la base de datos para avisar de uno en uno: mientras tanto se avisa a todos.</span>
                  )}
                </div>
              )}
            </div>
          )}

          {saveBar('espera')}
        </section>
      )}

      {show('penalidades') && penaltyRules && (
        <section className={cardClass} data-card="penalty-rules">
          <div>
            <SectionTitle>
              <Coins className="w-4 h-4 text-brand-accent" /> Penalidades
            </SectionTitle>
            <p className="text-xs text-slate-500 font-medium mt-1">
              Un cobro pendiente que se genera solo cuando alguien no viene o cancela tarde. Queda en Ventas por cobrar y se puede perdonar anulándolo.
            </p>
          </div>

          <div className="flex items-center justify-between gap-4">
            <div>
              <span className="block text-sm font-semibold text-slate-800">Cobrar penalidades</span>
              <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
                Apagado, no pasa nada: nadie recibe un cobro por faltar o cancelar tarde.
              </span>
            </div>
            <Switch
              checked={penaltyRules.enabled}
              onChange={(checked) => { setMessage(null); setPenaltyRules({ ...penaltyRules, enabled: checked }); }}
              label="Cobrar penalidades"
            />
          </div>

          {penaltyRules.enabled && (
            <div className="space-y-3 pt-4 border-t border-slate-100">
              <div className="flex flex-wrap items-center gap-3">
                <label htmlFor="penalty-noshow" className="text-sm font-semibold text-slate-800">Si no asiste, cobrar el</label>
                <input
                  id="penalty-noshow"
                  inputMode="decimal"
                  data-rule="no_show_percent"
                  value={penaltyRules.noShow}
                  onChange={(e) => { setMessage(null); setPenaltyRules({ ...penaltyRules, noShow: e.target.value.replace(',', '.').replace(/[^\d.]/g, '').slice(0, 5) }); }}
                  className={hoursInput}
                />
                <span className="text-sm text-slate-600">% del precio del servicio.</span>
              </div>
              <div className="flex flex-wrap items-center gap-3">
                <label htmlFor="penalty-late" className="text-sm font-semibold text-slate-800">Si cancela a pedido suyo con menos de {penaltyRules.windowHours} horas, cobrar el</label>
                <input
                  id="penalty-late"
                  inputMode="decimal"
                  data-rule="late_cancel_percent"
                  value={penaltyRules.lateCancel}
                  onChange={(e) => { setMessage(null); setPenaltyRules({ ...penaltyRules, lateCancel: e.target.value.replace(',', '.').replace(/[^\d.]/g, '').slice(0, 5) }); }}
                  className={hoursInput}
                />
                <span className="text-sm text-slate-600">% del precio del servicio.</span>
              </div>
              <ul className="text-xs text-slate-500 list-disc pl-4 space-y-1">
                <li>Ej.: un servicio de S/ 80 con 50 % genera un cobro pendiente de S/ 40.</li>
                <li>Si pagó un adelanto que se queda la empresa, se descuenta de la penalidad.</li>
                <li>No se cobra si la cita usaba un paquete (la sesión ya se descuenta).</li>
                <li>Las horas para cancelar se cambian en &quot;Reglas de reserva&quot;. En 0 %, esa penalidad no se cobra.</li>
              </ul>
            </div>
          )}

          {saveBar('penalidades')}
        </section>
      )}

      {show('moneda') && <CurrencySettings />}

      {show('pagina') && <BookingPageSettings />}
      {show('pagina') && <ChannelSettings />}

      {show('ayuda') && (
      <section className={cardClass} data-card="help">
        <div>
          <SectionTitle>
            <CircleHelp className="w-4 h-4 text-brand-accent" /> Autoayuda
          </SectionTitle>
          <p className="text-xs text-slate-500 font-medium mt-1">
            Un botón <span className="font-semibold text-slate-700">?</span> arriba, junto a la campana, explica la pantalla donde está cada persona: para qué sirve, qué hace cada botón y cómo se hacen las tareas de todos los días. En el menú aparece además <span className="font-semibold text-slate-700">Autoayuda</span>, con la guía de todas sus pantallas. Cada persona ve solo lo que su cuenta le permite hacer.
          </p>
        </div>

        <div className="flex items-center justify-between gap-4" data-row="help-switch">
          <span>
            <span className="block text-sm font-semibold text-slate-800">Mostrar la ayuda a mi equipo</span>
            <span className="block text-xs text-slate-500 mt-0.5">Apagada, el botón ? y Autoayuda dejan de verse para todos. Solo el administrador puede cambiarlo.</span>
          </span>
          <Switch checked={helpOn} onChange={(on) => { setMessage(null); setHelpOn(on); }} label="Mostrar la ayuda a mi equipo" />
        </div>
        {saveBar('ayuda')}
      </section>
      )}

      {show('ventas') && salesRules && (
        <section className={cardClass} data-card="sales-rules">
          <div>
            <SectionTitle>
              <Wallet className="w-4 h-4 text-brand-accent" /> Ventas y caja
            </SectionTitle>
            <p className="text-xs text-slate-500 font-medium mt-1">
              Cómo se calcula el impuesto al cobrar y cómo se maneja el efectivo. Lo que cambies rige para las ventas nuevas; las ya creadas conservan su cálculo.
            </p>
          </div>

          <div className="divide-y divide-slate-100">
            {([
              ['payFirst', 'Cobrar antes de atender', 'La cita no pasa a "En atención" ni se da por atendida si no está pagada. Si lo apagas, se puede atender primero y cobrar después; Ventas mostrará las citas atendidas sin cobrar.'],
              ['includeTax', 'Los precios ya incluyen el IGV', 'El precio del servicio es lo que paga el cliente; el impuesto se desglosa en el comprobante. Si lo apagas, el IGV se suma encima del precio.'],
              ['requireCash', 'Exigir caja abierta para cobrar en efectivo', 'Sin un turno de caja abierto en la sede no se puede cobrar en efectivo. Si lo apagas, el cobro se registra igual, sin caja.'],
              ['partial', 'Aceptar pagos por partes', 'Una cita se puede cobrar en varios pagos o con dos medios. Si lo apagas, se cobra el total de una vez.'],
              ['tips', 'Recibir propinas al cobrar', 'En el punto de venta aparece la casilla Propina. Se suma a lo que paga el cliente, pero no lleva IGV ni va en la boleta. Si lo apagas, no se pide propina (así viene).'],
              ['autoRegister', 'Crear una caja en cada sucursal nueva', 'Cada sucursal nace con su "Caja principal". Si lo apagas, las cajas de las sucursales nuevas las creas tú desde Caja; las que ya existen no se tocan.'],
            ] as const).map(([key, title, hint]) => (
              <div key={key} className="flex items-center justify-between gap-4 py-3 first:pt-0">
                <div>
                  <span className="block text-sm font-semibold text-slate-800">{title}</span>
                  <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">{hint}</span>
                </div>
                <Switch checked={salesRules[key]} onChange={(on) => { setMessage(null); setSalesRules({ ...salesRules, [key]: on }); }} label={title} />
              </div>
            ))}
          </div>

          {salesRules.payFirst && (
            <div className="flex flex-wrap items-center gap-3 pt-4 border-t border-slate-100" data-row="arrive-minutes">
              <label htmlFor="arrive-minutes" className="text-sm font-semibold text-slate-800">Pedir al cliente que llegue</label>
              <input
                id="arrive-minutes"
                inputMode="numeric"
                data-rule="arrive_minutes"
                value={salesRules.arriveMinutes}
                onChange={(e) => { setMessage(null); setSalesRules({ ...salesRules, arriveMinutes: e.target.value.replace(/\D/g, '').slice(0, 3) }); }}
                className={hoursInput}
              />
              <span className="text-sm text-slate-600">minutos antes de su hora, para pagar.</span>
              <span className="w-full text-xs text-slate-500">Se le dice en el portal al reservar y en cada cita que aún no ha pagado. Con 0 solo se le avisa que se paga antes de la atención.</span>
            </div>
          )}

          <div className="flex flex-wrap items-center gap-3 pt-4 border-t border-slate-100">
            <label htmlFor="tax-rate" className="text-sm font-semibold text-slate-800">El IGV es de</label>
            <input
              id="tax-rate"
              inputMode="decimal"
              data-rule="tax_rate"
              value={salesRules.taxRate}
              onChange={(e) => { setMessage(null); setSalesRules({ ...salesRules, taxRate: e.target.value.replace(/[^\d.]/g, '').slice(0, 5) }); }}
              className={hoursInput}
            />
            <span className="text-sm text-slate-600">%.</span>
          </div>

          <div className="flex flex-wrap items-center gap-3">
            <label htmlFor="refund-days" className="text-sm font-semibold text-slate-800">Una venta se puede devolver hasta</label>
            <input
              id="refund-days"
              inputMode="numeric"
              data-rule="refund_days"
              value={salesRules.refundDays}
              onChange={(e) => { setMessage(null); setSalesRules({ ...salesRules, refundDays: e.target.value.replace(/\D/g, '').slice(0, 3) }); }}
              className={hoursInput}
            />
            <span className="text-sm text-slate-600">días después.</span>
            <span className="w-full text-xs text-slate-500">Pasado ese plazo ya no se registra la devolución. Con 0 no hay plazo.</span>
          </div>

          <div className="flex flex-wrap items-center gap-3">
            <label htmlFor="cash-tolerance" className="text-sm font-semibold text-slate-800">Al cerrar caja se tolera una diferencia de hasta {currencySymbol()}</label>
            <input
              id="cash-tolerance"
              inputMode="decimal"
              data-rule="cash_tolerance"
              value={salesRules.tolerance}
              onChange={(e) => { setMessage(null); setSalesRules({ ...salesRules, tolerance: e.target.value.replace(/[^\d.]/g, '').slice(0, 7) }); }}
              className={hoursInput}
            />
            <span className="w-full text-xs text-slate-500">
              Si lo contado difiere en más que eso, quien cierra debe explicarlo y la administración recibe un aviso. Con 0, cualquier diferencia se explica.
            </span>
          </div>

          <div className="flex flex-wrap items-center gap-3" data-row="cash-review-over">
            <label htmlFor="cash-review-over" className="text-sm font-semibold text-slate-800">Un cierre queda en revisión si la diferencia pasa de {currencySymbol()}</label>
            <input
              id="cash-review-over"
              inputMode="decimal"
              data-rule="cash_review_over"
              value={salesRules.reviewOver}
              onChange={(e) => { setMessage(null); setSalesRules({ ...salesRules, reviewOver: e.target.value.replace(/[^\d.]/g, '').slice(0, 9) }); }}
              className={hoursInput}
            />
            <span className="w-full text-xs text-slate-500">
              Quien tenga el permiso &quot;Aprobar cierres&quot; recibe un aviso y lo aprueba u observa con una nota. Con 0 no se pide revisión (así viene).
            </span>
          </div>

          <div className="flex flex-wrap items-center gap-3" data-row="max-discount">
            <label htmlFor="max-discount" className="text-sm font-semibold text-slate-800">Descuento a mano de hasta</label>
            <input
              id="max-discount"
              inputMode="decimal"
              data-rule="max_discount"
              value={salesRules.maxDiscount}
              onChange={(e) => { setMessage(null); setSalesRules({ ...salesRules, maxDiscount: e.target.value.replace(/[^\d.]/g, '').slice(0, 5) }); }}
              className={hoursInput}
            />
            <span className="text-sm text-slate-600">% de la venta, sin permiso especial.</span>
            <span className="w-full text-xs text-slate-500">
              Para descontar más hace falta el permiso &quot;Descuento alto&quot;, que viene con el gerente y la administración. Con 0 solo ellos dan descuentos a mano (así viene). Los cupones no cuentan aquí.
            </span>
          </div>

          <div className="flex flex-wrap items-center gap-3" data-row="refund-approval-over">
            <label htmlFor="refund-approval-over" className="text-sm font-semibold text-slate-800">Una devolución de más de {currencySymbol()}</label>
            <input
              id="refund-approval-over"
              inputMode="decimal"
              data-rule="refund_approval_over"
              value={salesRules.approvalOver}
              onChange={(e) => { setMessage(null); setSalesRules({ ...salesRules, approvalOver: e.target.value.replace(/[^\d.]/g, '').slice(0, 9) }); }}
              className={hoursInput}
            />
            <span className="text-sm text-slate-600">la pide una persona y la aprueba otra.</span>
            <span className="w-full text-xs text-slate-500">
              La aprueba alguien con el permiso &quot;Aprobar devoluciones&quot;, que no sea quien la pidió. Con 0 cada quien devuelve directo (así viene).
            </span>
          </div>
          {saveBar('ventas')}
        </section>
      )}

      {show('inventario') && inventoryRules && (
        <section className={cardClass} data-card="inventory-rules">
          <div>
            <SectionTitle>
              <Boxes className="w-4 h-4 text-brand-accent" /> Inventario y almacenes
            </SectionTitle>
            <p className="text-xs text-slate-500 font-medium mt-1">
              Cómo se descuentan las existencias al vender o atender, cómo viaja la mercadería entre sedes y cómo se actualiza el costo al comprar.
            </p>
          </div>

          <div className="flex items-center justify-between gap-4">
            <div>
              <span className="block text-sm font-semibold text-slate-800">Descontar insumos al completar una cita</span>
              <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
                Cuando una cita pasa a &quot;Completada&quot;, el sistema descuenta automáticamente los insumos asignados a ese servicio en el almacén de la sede.
              </span>
            </div>
            <Switch
              checked={inventoryRules.consumeOnService}
              onChange={(on) => { setMessage(null); setInventoryRules({ ...inventoryRules, consumeOnService: on }); }}
              label="Descontar insumos al completar una cita"
            />
          </div>

          <div className="flex items-center justify-between gap-4 pt-4 border-t border-slate-100">
            <div>
              <span className="block text-sm font-semibold text-slate-800">Permitir vender sin stock registrado</span>
              <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
                Si lo activas, el punto de venta permite cobrar productos aunque su existencia llegue a cero o quede en negativo. Si lo apagas, solo permite vender lo disponible en la sede.
              </span>
            </div>
            <Switch
              checked={inventoryRules.allowNegative}
              onChange={(on) => { setMessage(null); setInventoryRules({ ...inventoryRules, allowNegative: on }); }}
              label="Permitir vender sin stock registrado"
            />
          </div>

          <div className="flex items-center justify-between gap-4 pt-4 border-t border-slate-100">
            <div>
              <span className="block text-sm font-semibold text-slate-800">Traslados entre sedes en dos pasos</span>
              <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
                Al enviar mercadería a otra sede queda &quot;En tránsito&quot; hasta que la sede de destino confirme la recepción. Si lo apagas, el stock se mueve en un solo paso.
              </span>
            </div>
            <Switch
              checked={inventoryRules.transferTwoStep}
              onChange={(on) => { setMessage(null); setInventoryRules({ ...inventoryRules, transferTwoStep: on }); }}
              label="Traslados entre sedes en dos pasos"
            />
          </div>

          <div className="flex items-center justify-between gap-4 pt-4 border-t border-slate-100">
            <div>
              <span className="block text-sm font-semibold text-slate-800">Avisar cuando un producto baje del stock mínimo</span>
              <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
                Envía una notificación interna a la administración y al gerente de sede cuando un producto llega a su alerta mínima o se agota.
              </span>
            </div>
            <Switch
              checked={inventoryRules.alertMinStock}
              onChange={(on) => { setMessage(null); setInventoryRules({ ...inventoryRules, alertMinStock: on }); }}
              label="Avisar cuando un producto baje del stock mínimo"
            />
          </div>

          <div className="pt-4 border-t border-slate-100 space-y-2.5">
            <div>
              <span className="block text-sm font-semibold text-slate-800">Al recibir una compra, cómo actualizar el costo del producto</span>
              <span className="block text-xs text-slate-500 mt-0.5">Define cómo se calcula el costo unitario cuando ingresas mercadería con un nuevo precio de compra.</span>
            </div>
            <div className="grid grid-cols-1 md:grid-cols-3 gap-3" role="radiogroup" aria-label="Método de costo">
              {COST_METHOD_OPTIONS.map((option) => {
                const chosen = inventoryRules.costMethod === option.id;
                return (
                  <OptionCard
                    key={option.id}
                    type="button"
                    role="radio"
                    aria-checked={chosen}
                    data-cost-method={option.id}
                    onClick={() => { setMessage(null); setInventoryRules({ ...inventoryRules, costMethod: option.id }); }}
                    selected={chosen}
                    className="flex items-start gap-3 text-left rounded-xl border px-4 py-3 transition-colors"
                  >
                    <span className={`p-2 rounded-lg shrink-0 ${chosen ? 'bg-brand text-brand-soft' : 'bg-slate-100 text-slate-500'}`}>{option.icon}</span>
                    <span>
                      <span className="block text-sm font-bold text-brand-ink">{option.title}</span>
                      <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">{option.hint}</span>
                    </span>
                  </OptionCard>
                );
              })}
            </div>
          </div>

          {saveBar('inventario')}
        </section>
      )}

      {show('comisiones') && commissionRules && (
        <section className={cardClass} data-card="commission-rules">
          <div>
            <SectionTitle>
              <Percent className="w-4 h-4 text-brand-accent" /> Comisiones
            </SectionTitle>
            <p className="text-xs text-slate-500 font-medium mt-1">
              Sobre qué monto se calcula la comisión y qué se comisiona. Las reglas de cada {vocab.pro.toLowerCase()} y servicio están en Comisiones → Reglas.
            </p>
          </div>

          <div className="space-y-2.5">
            <div>
              <span className="block text-sm font-semibold text-slate-800">La comisión se calcula sobre</span>
            </div>
            <div className="grid grid-cols-1 md:grid-cols-2 gap-3" role="radiogroup" aria-label="Base de la comisión">
              {([
                ['net', 'Lo cobrado sin IGV', 'Después de descuentos y sin el impuesto. Es lo más común.'],
                ['gross', 'El precio de lista', 'El precio del servicio o producto, antes de descuentos y con IGV.'],
              ] as const).map(([id, title, hint]) => {
                const chosen = commissionRules.base === id;
                return (
                  <OptionCard
                    key={id}
                    type="button"
                    role="radio"
                    aria-checked={chosen}
                    data-commission-base={id}
                    onClick={() => { setMessage(null); setCommissionRules({ ...commissionRules, base: id }); }}
                    selected={chosen}
                    className="text-left rounded-xl border px-4 py-3 transition-colors"
                  >
                    <span className="block text-sm font-bold text-brand-ink">{title}</span>
                    <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">{hint}</span>
                  </OptionCard>
                );
              })}
            </div>
          </div>

          {([
            ['onProducts', 'Comisionar la venta de productos', 'Solo si hay una regla de productos y la línea tiene quién la vendió.'],
            ['onPackageUse', 'Comisionar las sesiones de paquetes', 'Al usarse cada sesión, quien la atendió gana sobre el valor de esa sesión. La venta del paquete no genera comisión.'],
            ['autoApprove', 'Aprobar las comisiones solas', 'Apagado, el administrador las revisa y aprueba antes de pagarlas.'],
          ] as const).map(([key, title, hint]) => (
            <div key={key} className="flex items-center justify-between gap-4 pt-4 border-t border-slate-100">
              <div>
                <span className="block text-sm font-semibold text-slate-800">{title}</span>
                <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">{hint}</span>
              </div>
              <Switch
                checked={commissionRules[key]}
                onChange={(on) => { setMessage(null); setCommissionRules({ ...commissionRules, [key]: on }); }}
                label={title}
              />
            </div>
          ))}

          {saveBar('comisiones')}
        </section>
      )}

      {show('fidelizacion') && loyaltyRules && (
        <section className={cardClass} data-card="loyalty-rules">
          <div>
            <SectionTitle>
              <Gift className="w-4 h-4 text-brand-accent" /> Puntos y gift cards
            </SectionTitle>
            <p className="text-xs text-slate-500 font-medium mt-1">
              Cómo acumulan y canjean puntos tus clientes al pagar, y cuál es la vigencia por defecto de las tarjetas de regalo.
            </p>
          </div>

          <div className="flex items-center justify-between gap-4">
            <div>
              <span className="block text-sm font-semibold text-slate-800">Acumular y canjear puntos por compras</span>
              <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
                Cada vez que una venta con cliente asignado queda pagada, el cliente suma puntos automáticamente y puede usarlos como medio de pago en sus próximas compras.
              </span>
            </div>
            <Switch
              checked={loyaltyRules.pointsEnabled}
              onChange={(on) => { setMessage(null); setLoyaltyRules({ ...loyaltyRules, pointsEnabled: on }); }}
              label="Acumular y canjear puntos por compras"
            />
          </div>

          {loyaltyRules.pointsEnabled && (
            <div className="space-y-4 pt-4 border-t border-slate-100">
              <div className="flex flex-wrap items-center gap-3">
                <label htmlFor="loyalty-amount-per-point" className="text-sm font-semibold text-slate-800">El cliente gana 1 punto por cada</label>
                <span className="text-sm font-semibold text-slate-600">{currencySymbol()}</span>
                <input
                  id="loyalty-amount-per-point"
                  inputMode="decimal"
                  data-rule="amount_per_point"
                  value={loyaltyRules.amountPerPoint}
                  onChange={(e) => { setMessage(null); setLoyaltyRules({ ...loyaltyRules, amountPerPoint: e.target.value.replace(/[^\d.]/g, '').slice(0, 7) }); }}
                  className={hoursInput}
                />
                <span className="text-sm text-slate-600">pagados.</span>
                <span className="w-full text-xs text-slate-500">
                  No suma puntos la parte pagada con puntos o con gift card, para no duplicar beneficios.
                </span>
              </div>

              <div className="flex flex-wrap items-center gap-3">
                <label htmlFor="loyalty-point-value" className="text-sm font-semibold text-slate-800">Al canjear, cada punto equivale a</label>
                <span className="text-sm font-semibold text-slate-600">{currencySymbol()}</span>
                <input
                  id="loyalty-point-value"
                  inputMode="decimal"
                  data-rule="point_value"
                  value={loyaltyRules.pointValue}
                  onChange={(e) => { setMessage(null); setLoyaltyRules({ ...loyaltyRules, pointValue: e.target.value.replace(/[^\d.]/g, '').slice(0, 7) }); }}
                  className={hoursInput}
                />
                <span className="text-sm text-slate-600">de descuento en el cobro.</span>
                <span className="w-full text-xs text-slate-500">
                  Ejemplo: con 1 punto cada {currencySymbol()} {loyaltyRules.amountPerPoint || '10'} y valor de {currencySymbol()} {loyaltyRules.pointValue || '0.50'}, una compra de {currencySymbol()} 100 genera {Math.floor(100 / Math.max(0.1, Number(loyaltyRules.amountPerPoint || 10)))} puntos ({currencySymbol()} {(Math.floor(100 / Math.max(0.1, Number(loyaltyRules.amountPerPoint || 10))) * Number(loyaltyRules.pointValue || 0.5)).toFixed(2)} para su próxima visita).
                </span>
              </div>

              <div className="flex flex-wrap items-center gap-3">
                <label htmlFor="loyalty-min-redeem" className="text-sm font-semibold text-slate-800">Mínimo acumulado para poder canjear:</label>
                <input
                  id="loyalty-min-redeem"
                  inputMode="numeric"
                  data-rule="min_redeem_points"
                  value={loyaltyRules.minRedeemPoints}
                  onChange={(e) => { setMessage(null); setLoyaltyRules({ ...loyaltyRules, minRedeemPoints: e.target.value.replace(/\D/g, '').slice(0, 6) }); }}
                  className={hoursInput}
                />
                <span className="text-sm text-slate-600">puntos.</span>
              </div>

              <div className="flex flex-wrap items-center gap-3">
                <label htmlFor="loyalty-points-validity" className="text-sm font-semibold text-slate-800">Los puntos vencen a los</label>
                <input
                  id="loyalty-points-validity"
                  inputMode="numeric"
                  data-rule="points_validity_days"
                  value={loyaltyRules.pointsValidityDays}
                  onChange={(e) => { setMessage(null); setLoyaltyRules({ ...loyaltyRules, pointsValidityDays: e.target.value.replace(/\D/g, '').slice(0, 4) }); }}
                  className={hoursInput}
                />
                <span className="text-sm text-slate-600">días de ganarse.</span>
                <span className="w-full text-xs text-slate-500">Con 0 días, los puntos no vencen.</span>
              </div>

              <div className="flex flex-wrap items-center gap-3">
                <label htmlFor="loyalty-vip-multiplier" className="text-sm font-semibold text-slate-800">Los clientes VIP ganan</label>
                <input
                  id="loyalty-vip-multiplier"
                  inputMode="decimal"
                  data-rule="vip_multiplier"
                  value={loyaltyRules.vipMultiplier}
                  onChange={(e) => { setMessage(null); setLoyaltyRules({ ...loyaltyRules, vipMultiplier: e.target.value.replace(/[^\d.]/g, '').slice(0, 4) }); }}
                  className={hoursInput}
                />
                <span className="text-sm text-slate-600">veces los puntos de una compra.</span>
                <span className="w-full text-xs text-slate-500">Con 1, ganan lo mismo que todos. Es VIP quien pagó el monto VIP o más en los últimos 12 meses (se cambia en Grupos de clientes). Va de 1 a 5.</span>
              </div>
            </div>
          )}

          <div className="flex items-center justify-between gap-4 pt-4 border-t border-slate-100">
            <div>
              <span className="block text-sm font-semibold text-slate-800">Emitir y cobrar con gift cards</span>
              <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
                Permite crear tarjetas de regalo con código único y saldo recargable o descontable parcial y totalmente al cobrar citas o ventas.
              </span>
            </div>
            <Switch
              checked={loyaltyRules.giftCardsEnabled}
              onChange={(on) => { setMessage(null); setLoyaltyRules({ ...loyaltyRules, giftCardsEnabled: on }); }}
              label="Emitir y cobrar con gift cards"
            />
          </div>

          {loyaltyRules.giftCardsEnabled && (
            <div className="flex flex-wrap items-center gap-3 pt-2">
              <label htmlFor="loyalty-gc-validity" className="text-sm font-semibold text-slate-800">Vigencia por defecto al emitir una gift card:</label>
              <input
                id="loyalty-gc-validity"
                inputMode="numeric"
                data-rule="gift_card_validity_days"
                value={loyaltyRules.giftCardValidityDays}
                onChange={(e) => { setMessage(null); setLoyaltyRules({ ...loyaltyRules, giftCardValidityDays: e.target.value.replace(/\D/g, '').slice(0, 4) }); }}
                className={hoursInput}
              />
              <span className="text-sm text-slate-600">días.</span>
              <span className="w-full text-xs text-slate-500">Con 0 días, las gift cards se emiten sin fecha de vencimiento por defecto.</span>
            </div>
          )}

          {saveBar('fidelizacion')}
        </section>
      )}

      {show('presupuestos') && quoteRules && (
        <section className={cardClass} data-card="quote-rules">
          <div>
            <SectionTitle>
              <FileText className="w-4 h-4 text-brand-accent" /> Presupuestos y planes de tratamiento
            </SectionTitle>
            <p className="text-xs text-slate-500 font-medium mt-1">
              Cómo se arman, cuánto duran y qué ocurre cuando un cliente aprueba un presupuesto o plan de tratamiento.
            </p>
          </div>

          <div className="flex flex-wrap items-center gap-3">
            <label htmlFor="quote-validity-days" className="text-sm font-semibold text-slate-800">Un presupuesto vence a los</label>
            <input
              id="quote-validity-days"
              inputMode="numeric"
              data-rule="validity_days"
              value={quoteRules.validityDays}
              onChange={(e) => { setMessage(null); setQuoteRules({ ...quoteRules, validityDays: e.target.value.replace(/\D/g, '').slice(0, 4) }); }}
              className={hoursInput}
            />
            <span className="text-sm text-slate-600">días de haberse creado.</span>
            <span className="w-full text-xs text-slate-500">Con 0 días, los presupuestos nacen sin fecha de vencimiento por defecto.</span>
          </div>

          <div className="flex items-center justify-between gap-4 pt-4 border-t border-slate-100">
            <div>
              <span className="block text-sm font-semibold text-slate-800">Permitir planes de pago en cuotas</span>
              <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
                Habilita armar un cronograma de cuotas con fechas de vencimiento dentro del presupuesto y llevar el control de qué cuotas están al día o vencidas.
              </span>
            </div>
            <Switch
              checked={quoteRules.allowInstallments}
              onChange={(on) => { setMessage(null); setQuoteRules({ ...quoteRules, allowInstallments: on }); }}
              label="Permitir planes de pago en cuotas"
            />
          </div>

          <div className="flex items-center justify-between gap-4 pt-4 border-t border-slate-100">
            <div>
              <span className="block text-sm font-semibold text-slate-800">Generar la venta por cobrar automáticamente al aprobar</span>
              <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
                Cuando el presupuesto pasa a &quot;Aprobado&quot;, se crea sola su cuenta por cobrar en Ventas para poder recibir pagos totales o por cuotas de inmediato. Si lo apagas, el plan de sesiones se crea recién al pasarlo a cobro.
              </span>
            </div>
            <Switch
              checked={quoteRules.autoCreateSale}
              onChange={(on) => { setMessage(null); setQuoteRules({ ...quoteRules, autoCreateSale: on }); }}
              label="Generar la venta por cobrar automáticamente al aprobar"
            />
          </div>

          <div className="flex items-center justify-between gap-4 pt-4 border-t border-slate-100" data-rule="portal-accept">
            <div>
              <span className="block text-sm font-semibold text-slate-800">El {vocab.client.toLowerCase()} puede aceptar o rechazar el presupuesto desde su portal</span>
              <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
                Ve los presupuestos que marques como &quot;Enviado&quot;, con su PDF. Si acepta, se aprueba igual que desde aquí; si no le interesa, te deja el motivo.
              </span>
            </div>
            <Switch
              checked={quoteRules.portalAccept}
              onChange={(on) => { setMessage(null); setQuoteRules({ ...quoteRules, portalAccept: on }); }}
              label="Aceptar presupuestos desde el portal"
            />
          </div>

          <div className="flex items-center justify-between gap-4 pt-4 border-t border-slate-100">
            <div>
              <span className="block text-sm font-semibold text-slate-800">Registrar pieza dental, zona o etapa en cada línea</span>
              <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">
                Muestra un campo adicional en cada servicio del plan para anotar la pieza dental, zona corporal o etapa del tratamiento.
              </span>
            </div>
            <Switch
              checked={quoteRules.trackClinicalZones}
              onChange={(on) => { setMessage(null); setQuoteRules({ ...quoteRules, trackClinicalZones: on }); }}
              label="Registrar pieza dental, zona o etapa en cada línea"
            />
          </div>

          <div className="flex flex-wrap items-center gap-3 pt-4 border-t border-slate-100">
            <label htmlFor="quote-plan-validity" className="text-sm font-semibold text-slate-800">Al aprobarse, el plan de tratamiento dura</label>
            <input
              id="quote-plan-validity"
              inputMode="numeric"
              data-rule="plan_validity_days"
              value={quoteRules.planValidityDays}
              onChange={(e) => { setMessage(null); setQuoteRules({ ...quoteRules, planValidityDays: e.target.value.replace(/\D/g, '').slice(0, 4) }); }}
              className={hoursInput}
            />
            <span className="text-sm text-slate-600">días.</span>
            <span className="w-full text-xs text-slate-500">
              El presupuesto aprobado se convierte en un paquete con sus sesiones, que se descuentan solas al atender cada cita. Si el cliente no asiste o cancela tarde, la sesión no se pierde.
            </span>
          </div>

          <div className="space-y-2 pt-4 border-t border-slate-100">
            <span className="block text-sm font-semibold text-slate-800">Si se anula un presupuesto ya aprobado</span>
            <span className="block text-xs text-slate-500">Cómo se cobra lo que el cliente ya usó. Los productos y otros cargos del presupuesto se cobran completos.</span>
            <div className="grid grid-cols-1 md:grid-cols-3 gap-3" role="radiogroup" aria-label="Si se anula un presupuesto ya aprobado">
              {QUOTE_CANCEL_OPTIONS.map((option) => {
                const chosen = quoteRules.cancelPolicy === option.id;
                return (
                  <OptionCard
                    key={option.id}
                    type="button"
                    role="radio"
                    aria-checked={chosen}
                    data-cancel-policy={option.id}
                    onClick={() => { setMessage(null); setQuoteRules({ ...quoteRules, cancelPolicy: option.id }); }} selected={chosen} className="flex items-start gap-3 text-left rounded-xl border px-4 py-3 transition-colors"
                  >
                    <span className={`p-2 rounded-lg shrink-0 ${chosen ? 'bg-brand text-brand-soft' : 'bg-slate-100 text-slate-500'}`}>{option.icon}</span>
                    <span>
                      <span className="block text-sm font-bold text-brand-ink">{option.title}</span>
                      <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">{option.hint}</span>
                    </span>
                  </OptionCard>
                );
              })}
            </div>
          </div>

          {saveBar('presupuestos')}
        </section>
      )}

      {show('membresias') && graceDays !== null && (
        <section className={cardClass} data-card="membership-rules">
          <div>
            <SectionTitle>
              <Hourglass className="w-4 h-4 text-brand-accent" /> Membresías
            </SectionTitle>
            <p className="text-xs text-slate-500 font-medium mt-1">
              Qué pasa cuando una membresía vence y el socio todavía no la renueva.
            </p>
          </div>

          <div className="flex flex-wrap items-center gap-3">
            <label htmlFor="membership-grace-days" className="text-sm font-semibold text-slate-800">Después de vencer, sigue dando beneficios por</label>
            <input
              id="membership-grace-days"
              inputMode="numeric"
              data-rule="grace_days"
              value={graceDays}
              onChange={(e) => { setMessage(null); setGraceDays(e.target.value.replace(/\D/g, '').slice(0, 2)); }}
              className={hoursInput}
            />
            <span className="text-sm text-slate-600">días.</span>
            <span className="w-full text-xs text-slate-500">
              Son los días de gracia: la membresía aparece como «En gracia» y, si la renueva en ese tiempo, el nuevo periodo sigue justo después de su vencimiento. Pasados esos días queda «Vencida» y deja de dar beneficios. Pon 0 para que deje de darlos apenas vence. Va de 0 a 60 días.
            </span>
          </div>

          {saveBar('membresias')}
        </section>
      )}

      {show('adelantos') && paymentRules && (
        <section className={cardClass} data-card="payment-rules">
          <div>
            <SectionTitle>
              <Link2 className="w-4 h-4 text-brand-accent" /> Adelantos y links de pago
            </SectionTitle>
            <p className="text-xs text-slate-500 font-medium mt-1">
              Cuánto dura un link de pago y qué pasa con el adelanto de quien reserva en línea. Cuánto es el adelanto se elige en cada servicio.
            </p>
          </div>

          <div className="flex flex-wrap items-center gap-3">
            <label htmlFor="link-hours" className="text-sm font-semibold text-slate-800">Un link de pago vence</label>
            <input id="link-hours" inputMode="numeric" data-rule="link_hours" value={paymentRules.linkHours} onChange={(e) => { setMessage(null); setPaymentRules({ ...paymentRules, linkHours: e.target.value.replace(/\D/g, '').slice(0, 3) }); }} className={hoursInput} />
            <span className="text-sm text-slate-600">horas después de crearlo.</span>
            <span className="w-full text-xs text-slate-500">Pasado ese tiempo el cliente ya no puede pagar con ese link y hay que crearle uno nuevo.</span>
          </div>

          {data.payment_rules?.booking && (
            <>
              <div className="flex items-center justify-between gap-4 pt-4 border-t border-slate-100">
                <div>
                  <span className="block text-sm font-semibold text-slate-800">Pedir el adelanto al reservar en línea</span>
                  <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">Solo en los servicios marcados con &quot;Exige adelanto&quot;. Si lo apagas, esos servicios se reservan sin pagar nada.</span>
                </div>
                <Switch checked={paymentRules.requireDeposit} onChange={(on) => { setMessage(null); setPaymentRules({ ...paymentRules, requireDeposit: on }); }} label="Pedir el adelanto al reservar en línea" />
              </div>

              {paymentRules.requireDeposit && (
                <>
                  <div className="flex flex-wrap items-center gap-3" data-row="deposit-minutes">
                    <label htmlFor="deposit-minutes" className="text-sm font-semibold text-slate-800">El cliente tiene</label>
                    <input id="deposit-minutes" inputMode="numeric" data-rule="deposit_minutes" value={paymentRules.depositMinutes} onChange={(e) => { setMessage(null); setPaymentRules({ ...paymentRules, depositMinutes: e.target.value.replace(/\D/g, '').slice(0, 4) }); }} className={hoursInput} />
                    <span className="text-sm text-slate-600">minutos para pagar el adelanto.</span>
                    <span className="w-full text-xs text-slate-500">
                      El horario queda apartado los primeros 10 minutos (en la agenda se ve como «Reserva por confirmar»). La cita existe recién cuando paga: si pasado ese tiempo otra persona toma el horario, su link se anula y no se le cobra nada.
                    </span>
                  </div>

                  <div className="flex flex-wrap items-center gap-3" data-row="refund-hours">
                    <label htmlFor="refund-hours" className="text-sm font-semibold text-slate-800">Cancela a tiempo quien avisa con al menos</label>
                    <input id="refund-hours" inputMode="numeric" data-rule="deposit_refund_hours" value={paymentRules.refundHours} onChange={(e) => { setMessage(null); setPaymentRules({ ...paymentRules, refundHours: e.target.value.replace(/\D/g, '').slice(0, 3) }); }} className={hoursInput} />
                    <span className="text-sm text-slate-600">horas de anticipación.</span>
                    <span className="w-full text-xs text-slate-500">
                      Ejemplo con 24 horas: si su cita es el sábado a las 10:00, cancela a tiempo hasta el viernes a las 10:00. Si cancela después, el adelanto queda para la empresa; si no asiste, depende de la regla «Quedarse con el adelanto si no asiste» en Reglas del negocio. Con 0, cualquier cancelación antes de la cita es a tiempo.
                    </span>
                  </div>

                  <div className="space-y-2" data-row="deposit-on-cancel">
                    <span className="block text-sm font-semibold text-slate-800">Si cancela a tiempo, el adelanto</span>
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-3" role="radiogroup" aria-label="Si cancela a tiempo, el adelanto">
                      {([
                        { id: 'credit', title: 'Queda como saldo a favor', hint: 'El cliente lo usa en su próxima compra o cita. Lo ve en su portal y el equipo lo ve en su ficha y al cobrar.', icon: <Wallet size={18} /> },
                        { id: 'refund', title: 'Se le devuelve el dinero', hint: 'Te llega un aviso de «Adelanto por devolver» y lo devuelves desde la venta.', icon: <Coins size={18} /> },
                      ] as const).map((option) => {
                        const chosen = paymentRules.onCancel === option.id;
                        return (
                          <OptionCard
                            key={option.id}
                            type="button"
                            role="radio"
                            aria-checked={chosen}
                            data-on-cancel={option.id}
                            onClick={() => { setMessage(null); setPaymentRules({ ...paymentRules, onCancel: option.id }); }} selected={chosen} className="flex items-start gap-3 text-left rounded-xl border px-4 py-3 transition-colors"
                          >
                            <span className={`p-2 rounded-lg shrink-0 ${chosen ? 'bg-brand text-brand-soft' : 'bg-slate-100 text-slate-500'}`}>{option.icon}</span>
                            <span>
                              <span className="block text-sm font-bold text-brand-ink">{option.title}</span>
                              <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">{option.hint}</span>
                            </span>
                          </OptionCard>
                        );
                      })}
                    </div>
                  </div>
                </>
              )}
            </>
          )}
          {saveBar('adelantos')}
        </section>
      )}

      {show('integraciones') && paymentRules && <IntegrationsSettings canSave={canSave} onDirtyChange={markExternal('integraciones')} />}
      {show('integraciones') && <ApiSettings />}

      {show('correo') && <MessagingSettings part="email" canSave={canSave} company={user?.tenant?.name ?? ''} onDirtyChange={markExternal('correo')} />}

      {show('whatsapp') && <WhatsAppSettings canSave={canSave} onDirtyChange={markExternal('whatsapp')} />}

      {show('inasistencias') && misses && (
        <section className={cardClass} data-card="booking-misses">
          <div>
            <SectionTitle>
              <CalendarX2 className="w-4 h-4 text-brand-accent" /> Si reserva en línea y no asiste
            </SectionTitle>
            <p className="text-xs text-slate-500 font-medium mt-1">
              Qué pasa con {vocab.pick('client', 'un', 'una')} {vocab.client.toLowerCase()} que reservó desde el portal y su cita terminó en "No asistió". Las citas que agenda tu equipo no cuentan aquí.
            </p>
          </div>

          <div className="grid grid-cols-1 md:grid-cols-3 gap-3" role="radiogroup" aria-label="Si reserva en línea y no asiste">
            {MISS_OPTIONS.map((option) => {
              const chosen = misses.action === option.id;
              return (
                <OptionCard
                  key={option.id}
                  type="button"
                  role="radio"
                  aria-checked={chosen}
                  data-miss-action={option.id}
                  onClick={() => { setMessage(null); setMisses({ ...misses, action: option.id }); }} selected={chosen} className="flex items-start gap-3 text-left rounded-xl border px-4 py-3 transition-colors"
                >
                  <span className={`p-2 rounded-lg shrink-0 ${chosen ? 'bg-brand text-brand-soft' : 'bg-slate-100 text-slate-500'}`}>{option.icon}</span>
                  <span>
                    <span className="block text-sm font-bold text-brand-ink">{option.title}</span>
                    <span className="block text-xs text-slate-500 mt-0.5 leading-relaxed">{option.hint.replace('la lista de clientes', `la lista de ${vocab.clients.toLowerCase()}`)}</span>
                  </span>
                </OptionCard>
              );
            })}
          </div>

          {(misses.action === 'block' || misses.action === 'deposit') && (
            <div className="flex flex-wrap items-center gap-3" data-row="miss-block">
              <label htmlFor="miss-limit" className="text-sm font-semibold text-slate-800">{misses.action === 'deposit' ? 'Paga adelanto para reservar en línea al faltar' : 'Deja de reservar en línea al faltar'}</label>
              <input id="miss-limit" inputMode="numeric" data-rule="miss_limit" value={misses.limit} onChange={(e) => { setMessage(null); setMisses({ ...misses, limit: e.target.value.replace(/\D/g, '').slice(0, 2) }); }} className={hoursInput} />
              <span className="text-sm text-slate-600">{Number(misses.limit || 1) === 1 ? 'vez' : 'veces'}, durante</span>
              <input id="miss-days" inputMode="numeric" aria-label="Días sin reservar en línea" data-rule="miss_days" value={misses.days} onChange={(e) => { setMessage(null); setMisses({ ...misses, days: e.target.value.replace(/\D/g, '').slice(0, 4) }); }} className={hoursInput} />
              <span className="text-sm text-slate-600">días.</span>
              {misses.action === 'deposit' && (
                <>
                  <span className="text-sm text-slate-600">El adelanto es el del servicio o, si el servicio no lleva, el</span>
                  <input id="miss-deposit" inputMode="numeric" aria-label="Porcentaje del adelanto" data-rule="miss_deposit_percent" value={misses.depositPercent} onChange={(e) => { setMessage(null); setMisses({ ...misses, depositPercent: e.target.value.replace(/\D/g, '').slice(0, 3) }); }} className={hoursInput} />
                  <span className="text-sm text-slate-600">% del precio.</span>
                </>
              )}
              <span className="w-full text-xs text-slate-500">
                {Number(misses.days || 0) === 0
                  ? (misses.action === 'deposit' ? 'Con 0 días el adelanto se pide siempre, hasta que se lo perdones desde su ficha.' : 'Con 0 días no vuelve a reservar en línea hasta que tú se lo permitas desde su ficha.')
                  : 'Los días se cuentan desde su última falta. Puedes perdonarle antes desde su ficha.'}
              </span>
            </div>
          )}
          <div className="flex items-center justify-between gap-4 pt-4 border-t border-slate-100" data-rule="count-late-cancel">
            <span>
              <span className="block text-sm font-semibold text-slate-800">Contar también la cancelación a última hora</span>
              <span className="block text-xs text-slate-500 mt-0.5">Si cancela desde su portal con menos de {misses.windowHours} horas de anticipación, cuenta como una falta.</span>
            </span>
            <Switch checked={misses.lateCancel} onChange={(on) => { setMessage(null); setMisses({ ...misses, lateCancel: on }); }} label="Contar también la cancelación a última hora" />
          </div>
          {saveBar('inasistencias')}
        </section>
      )}

      {show('grupos') && groups && (
        <section className={cardClass} data-card="customer-groups">
          <div>
            <SectionTitle>
              <Users className="w-4 h-4 text-brand-accent" /> Grupos de clientes
            </SectionTitle>
            <p className="text-xs text-slate-500 font-medium mt-1">
              Definen a quiénes les llega una campaña cuando eliges un grupo. Se recalculan solos con cada visita y cada pago.
            </p>
          </div>

          <div className="space-y-3">
            <div className="flex flex-wrap items-center gap-3" data-row="group-inactive">
              <span className="text-sm font-semibold text-slate-800 w-28">Inactivo</span>
              <span className="text-sm text-slate-600">si no viene hace</span>
              <input aria-label="Días para inactivo" inputMode="numeric" data-rule="inactive_days" value={groups.inactive} onChange={(e) => { setMessage(null); setGroups({ ...groups, inactive: e.target.value.replace(/\D/g, '').slice(0, 3) }); }} className={hoursInput} />
              <span className="text-sm text-slate-600">días o más y no tiene una cita próxima.</span>
              <span className="w-full text-xs text-slate-500 sm:pl-[7.75rem]">&quot;En riesgo de no volver&quot; son los que llevan dos tercios de ese tiempo ({Math.ceil(Number(groups.inactive || 0) * 0.66)} días).</span>
            </div>
            <div className="flex flex-wrap items-center gap-3" data-row="group-frequent">
              <span className="text-sm font-semibold text-slate-800 w-28">Frecuente</span>
              <span className="text-sm text-slate-600">si vino</span>
              <input aria-label="Visitas para frecuente" inputMode="numeric" data-rule="frequent_visits" value={groups.frequent} onChange={(e) => { setMessage(null); setGroups({ ...groups, frequent: e.target.value.replace(/\D/g, '').slice(0, 2) }); }} className={hoursInput} />
              <span className="text-sm text-slate-600">veces o más en los últimos 90 días.</span>
            </div>
            <div className="flex flex-wrap items-center gap-3" data-row="group-vip">
              <span className="text-sm font-semibold text-slate-800 w-28">VIP</span>
              <span className="text-sm text-slate-600">si pagó {currencySymbol()}</span>
              <input aria-label="Monto para VIP" inputMode="decimal" data-rule="vip_spend" value={groups.vip} onChange={(e) => { setMessage(null); setGroups({ ...groups, vip: e.target.value.replace(/[^\d.]/g, '').slice(0, 9) }); }} className={hoursInput} />
              <span className="text-sm text-slate-600">o más en los últimos 12 meses.</span>
            </div>
          </div>
          <div className="pt-4 border-t border-slate-100 flex flex-wrap items-center justify-between gap-3" data-rule="manager-scope">
            <span>
              <span className="block text-sm font-semibold text-slate-800">Campañas del gerente de sede</span>
              <span className="block text-xs text-slate-500 mt-0.5">"De su sede" son quienes tuvieron una cita en esa sede en los últimos 12 meses. Tú, como administrador, siempre envías a toda la empresa.</span>
            </span>
            <div className="w-72">
              <Select
                ariaLabel="Campañas del gerente de sede"
                clearable={false}
                options={[{ value: 'branch', label: `Solo a ${vocab.clients.toLowerCase()} de su sede` }, { value: 'choose', label: 'Elige: su sede o toda la empresa' }]}
                value={groups.scope}
                onChange={(e) => { setMessage(null); setGroups({ ...groups, scope: String(e.target.value) }); }}
              />
            </div>
          </div>
          {saveBar('grupos')}
        </section>
      )}

      {show('seguridad') && (
      <section className={cardClass} data-card="session-idle">
        <div>
          <SectionTitle>
            <Timer className="w-4 h-4 text-brand-accent" /> Cierre de sesión
          </SectionTitle>
          <p className="text-xs text-slate-500 font-medium mt-1">
            Si nadie mueve el mouse, escribe ni toca la pantalla durante ese tiempo, la sesión se cierra sola. Un minuto antes aparece un aviso para seguir conectado.
          </p>
        </div>

        {renderIdle('session-idle', 'Cerrar la sesión de tu equipo tras', idle, (next) => setIdle(next), 'idle-minutes')}
        {idleRoles.length > 0 && (
        <div className="pt-4 border-t border-slate-100 space-y-3" data-row="idle-by-role">
          <div>
            <span className="block text-sm font-semibold text-slate-800">Tiempo distinto por rol</span>
            <span className="block text-xs text-slate-500 mt-0.5">Cada rol usa el tiempo de tu equipo, salvo que le pongas otro. Por ejemplo, más tiempo para quien atiende sin tocar la computadora.</span>
          </div>
          {idleRoles.map((role) => (
            <div key={role.id} className="flex flex-wrap items-center gap-3" data-idle-role={role.name}>
              <span className="w-40 text-sm text-slate-700 truncate">{role.name}</span>
              <div className="w-56">
                <Select
                  ariaLabel={`Tiempo sin actividad de ${role.name}`}
                  clearable={false}
                  options={[{ value: 'default', label: `Como el equipo (${fromIdle(idle) || 30} min)` }, ...IDLE_OPTIONS]}
                  value={role.value ? role.value.choice : 'default'}
                  onChange={(e) => {
                    setMessage(null);
                    const choice = String(e.target.value);
                    setIdleRoles(idleRoles.map((r) => (r.id === role.id ? { ...r, value: choice === 'default' ? null : { choice, custom: r.value?.custom || '30' } } : r)));
                  }}
                />
              </div>
              {role.value?.choice === 'custom' && (
                <>
                  <input inputMode="numeric" aria-label={`Minutos sin actividad de ${role.name}`} value={role.value.custom} onChange={(e) => { setMessage(null); setIdleRoles(idleRoles.map((r) => (r.id === role.id && r.value ? { ...r, value: { ...r.value, custom: e.target.value.replace(/\D/g, '').slice(0, 4) } } : r))); }} className={hoursInput} />
                  <span className="text-sm text-slate-600">minutos</span>
                </>
              )}
            </div>
          ))}
        </div>
        )}

        <div className="pt-4 border-t border-slate-100 space-y-3" data-row="portal-idle-switch">
          <div className="flex items-center justify-between gap-4">
            <span>
              <span className="block text-sm font-semibold text-slate-800">Desconectar también a los clientes del portal</span>
              <span className="block text-xs text-slate-500 mt-0.5">Apagado, el cliente sigue conectado en su celular hasta que cierre sesión.</span>
            </span>
            <Switch checked={portalIdle.on} onChange={(on) => { setMessage(null); setPortalIdle({ ...portalIdle, on }); }} label="Desconectar también a los clientes del portal" />
          </div>
          {portalIdle.on && renderIdle('portal-idle', 'Cerrar la sesión del cliente tras', portalIdle, (next) => setPortalIdle({ ...portalIdle, ...next }), 'portal-idle-minutes')}
        </div>

        <div className="pt-4 border-t border-slate-100 space-y-2" data-row="mfa-admin">
          <div className="flex items-center justify-between gap-4">
            <span>
              <span className="block text-sm font-semibold text-slate-800">Pedir un código por correo a los administradores al entrar</span>
              <span className="block text-xs text-slate-500 mt-0.5">Después de la contraseña, el administrador escribe un código de 6 dígitos que le llega al correo. Puede marcar su computadora como de confianza por 30 días. A otras personas se les puede pedir desde su página en Usuarios.</span>
            </span>
            <Switch checked={mfaAdmin} disabled={!user?.is_tenant_admin} onChange={(on) => { setMessage(null); setMfaAdmin(on); }} label="Pedir un código por correo a los administradores al entrar" />
          </div>
          {!mfaReady && <p className="text-xs text-amber-800 bg-amber-50 border border-amber-100 rounded-lg px-3 py-2">Todavía no se pide: el equipo de la plataforma aún no conecta el correo desde el que salen los códigos.</p>}
          {!user?.is_tenant_admin && <p className="text-xs text-slate-500">Solo el administrador de la empresa cambia esto.</p>}
        </div>

        <div className="pt-4 border-t border-slate-100 space-y-2" data-row="lock-attempts">
          <div className="flex flex-wrap items-center justify-between gap-4">
            <span className="min-w-0 flex-1">
              <span className="block text-sm font-semibold text-slate-800">Bloquear la cuenta tras varios intentos fallidos</span>
              <span className="block text-xs text-slate-500 mt-0.5">Si alguien escribe mal la contraseña esas veces seguidas, la cuenta se bloquea 15 minutos y le llega un correo. Si vuelve a pasar el mismo día, el bloqueo dura el doble cada vez, hasta 4 horas. En Usuarios se puede quitar el bloqueo antes.</span>
            </span>
            <div className="w-full sm:w-44">
              <Select
                ariaLabel="Intentos antes de bloquear la cuenta"
                clearable={false}
                disabled={!user?.is_tenant_admin}
                options={[3, 4, 5, 6, 7, 8, 9, 10].map((n) => ({ value: String(n), label: `${n} intentos` }))}
                value={lockAttempts}
                onChange={(e) => { setMessage(null); setLockAttempts(String(e.target.value)); }}
              />
            </div>
          </div>
        </div>
        {saveBar('seguridad')}
      </section>
      )}

      {show('descargas') && can('users.view') && <DataExportsLog className={cardClass} />}
        </div>
      </div>

      <AppModal
        isOpen={pending !== null}
        type="confirm"
        variant="danger"
        title="¿Salir sin guardar?"
        message={`Tienes cambios sin guardar en "${SECTION_LABELS[current]}". Si sales ahora, se pierden.`}
        confirmText="Salir sin guardar"
        cancelText="Seguir editando"
        onConfirm={leave}
        onClose={() => setPending(null)}
      />
    </div>
  );
}
