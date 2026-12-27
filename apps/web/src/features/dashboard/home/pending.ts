import type { LucideIcon } from 'lucide-react';
import {
  Ban, Banknote, BadgePercent, CalendarCheck, CalendarX, ClipboardList, ClipboardX, Clock, CreditCard, FileText, FileWarning, Hourglass, Landmark, ListOrdered, MessageCircle, MessageSquareHeart, Package, Receipt, Repeat, RotateCcw, SendHorizontal, TicketPercent, Wallet,
} from 'lucide-react';
import type { Vocabulary } from '@/hooks/useVocabulary';

type Tone = 'warn' | 'bad' | 'info' | 'calm';

export const TONES: Record<Tone, string> = {
  warn: 'bg-visit-pending text-visit-pending-ink',
  bad: 'bg-rose-50 text-rose-700',
  info: 'bg-visit-confirmed text-visit-confirmed-ink',
  calm: 'bg-violet-50 text-violet-600',
};

export interface PendingText {
  icon: LucideIcon;
  tone: Tone;
  one: string;
  many: string;
  detail: string;
  state?: boolean;
}

export const pendingTexts = (vocab: Vocabulary): Record<string, PendingText> => {
  const client = vocab.client.toLowerCase();
  const clients = vocab.clients.toLowerCase();
  return {
    to_confirm: { icon: CalendarCheck, tone: 'warn', one: 'cita por confirmar', many: 'citas por confirmar', detail: 'De hoy y de mañana' },
    unclosed: { icon: CalendarX, tone: 'bad', one: 'cita pasada sin cerrar', many: 'citas pasadas sin cerrar', detail: 'Falta marcar si se atendieron o no asistieron' },
    blocked: { icon: Ban, tone: 'bad', one: 'cita dentro de un bloqueo o feriado', many: 'citas dentro de un bloqueo o feriado', detail: 'Hay que reprogramarlas o cancelarlas' },
    recalls: { icon: Repeat, tone: 'info', one: 'control vencido', many: 'controles vencidos', detail: `${vocab.clients} que ya debían volver` },
    waitlist: { icon: Hourglass, tone: 'info', one: 'persona en lista de espera', many: 'personas en lista de espera', detail: 'Esperan que se libere un horario' },
    walkin: { icon: ListOrdered, tone: 'warn', one: 'persona en la cola de hoy', many: 'personas en la cola de hoy', detail: 'Llegaron sin cita y esperan atención' },
    draft_records: { icon: ClipboardList, tone: 'warn', one: 'ficha sin firmar', many: 'fichas sin firmar', detail: 'Borradores por terminar' },
    low_stock: { icon: Package, tone: 'warn', one: 'producto con poco stock', many: 'productos con poco stock', detail: 'Llegaron a su mínimo o se acabaron' },
    missing_records: { icon: ClipboardX, tone: 'warn', one: 'atención sin ficha', many: 'atenciones sin ficha', detail: 'De los últimos 7 días' },
    quotes_sent: { icon: FileText, tone: 'info', one: 'presupuesto sin respuesta', many: 'presupuestos sin respuesta', detail: `Enviados y ${vocab.pick('client', 'el', 'la')} ${client} aún no responde` },
    uncharged: { icon: Banknote, tone: 'bad', one: 'atención sin cobrar', many: 'atenciones sin cobrar', detail: 'De los últimos 7 días, todavía sin venta' },
    sales_open: { icon: Receipt, tone: 'warn', one: 'venta por cobrar', many: 'ventas por cobrar', detail: 'Quedaron sin pagar' },
    sales_old: { icon: Receipt, tone: 'bad', one: 'venta por cobrar hace más de 7 días', many: 'ventas por cobrar hace más de 7 días', detail: 'Cóbralas o anúlalas si ya no corresponden' },
    cash_closed: { icon: Wallet, tone: 'warn', one: 'La caja está cerrada', many: 'La caja está cerrada', detail: 'Ábrela para cobrar en efectivo', state: true },
    cash_stale: { icon: Clock, tone: 'bad', one: 'caja abierta desde otro día', many: 'cajas abiertas desde otro día', detail: 'Cierra el turno anterior con su arqueo' },
    cash_review: { icon: Wallet, tone: 'warn', one: 'cierre de caja con diferencia', many: 'cierres de caja con diferencia', detail: 'Revisa la explicación' },
    invoices_error: { icon: FileWarning, tone: 'bad', one: 'comprobante con error', many: 'comprobantes con error', detail: 'Reintenta el envío o emite una nota de crédito' },
    payment_links: { icon: CreditCard, tone: 'info', one: 'pago por enlace pendiente', many: 'pagos por enlace pendientes', detail: 'Enlaces enviados que aún no se pagan' },
    transfers_review: { icon: Landmark, tone: 'warn', one: 'transferencia por revisar', many: 'transferencias por revisar', detail: `Comprobantes que mandaron ${vocab.pick('client', 'los', 'las')} ${clients}` },
    commissions_pending: { icon: BadgePercent, tone: 'info', one: 'comisión por aprobar', many: 'comisiones por aprobar', detail: 'Calculadas y esperando tu aprobación' },
    memberships_ending: { icon: TicketPercent, tone: 'info', one: 'membresía vence en 5 días', many: 'membresías vencen en 5 días', detail: 'Ofrece la renovación a tiempo' },
    refunds_pending: { icon: RotateCcw, tone: 'warn', one: 'devolución por aprobar', many: 'devoluciones por aprobar', detail: 'Pedidas por caja o recepción' },
    messages_failed: { icon: SendHorizontal, tone: 'bad', one: 'mensaje no entregado', many: 'mensajes no entregados', detail: 'Revisa el número o el correo' },
    messages: { icon: MessageCircle, tone: 'info', one: 'mensaje sin responder', many: 'mensajes sin responder', detail: 'Te escribieron y esperan respuesta' },
    comments: { icon: MessageSquareHeart, tone: 'calm', one: 'comentario sin responder', many: 'comentarios sin responder', detail: `De ${clients} que ya atendiste` },
  };
};
