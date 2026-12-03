export interface Appointment {
  currency?: string;
  id: string;
  code: string;
  status: string;
  status_name: string;
  next_statuses: string[];
  can_reschedule: boolean;
  can_remind?: boolean;
  can_undo_no_show?: boolean;
  confirm_by?: string | null;
  confirmation_overdue?: boolean;
  starts_at: string;
  ends_at: string;
  duration_minutes: number;
  price: string;
  source: string;
  source_label?: string;
  paid?: boolean | null;
  deposit_paid?: boolean;
  buffers?: { before: number; after: number };
  customer_profile?: CustomerProfileSummary | null;
  dependent_detail?: DependentDetail | null;
  deposit?: { status: 'paid' | 'pending'; amount: number; currency: string | null } | null;
  messages?: AppointmentMessage[];
  can_waive_penalty?: boolean;
  cancel_reasons?: string[];
  late_cancel_strike?: { window_hours: number; misses: number; limit: number | null; block_days: number; would_block: boolean } | null;
  no_show_deposit?: { amount: number; outcome: 'kept' | 'credit' | 'refund'; currency: string } | null;
  penalty_preview?: { late_cancel: number | null; late_cancel_percent: number; no_show: number | null; no_show_percent: number; window_hours: number; currency: string } | null;
  penalty?: { sale_id: string; code: string; kind: string | null; label: string; total: number; balance: number; status: string; currency: string | null } | null;
  notes: string | null;
  video_url?: string | null;
  own_video_url?: string | null;
  is_virtual?: boolean;
  reschedule_count: number;
  series?: { id: string; number: number | null; label?: string; total?: number; following?: number } | null;
  override_reason: string | null;
  cancel_reason: string | null;
  customer: { id: string; code: string; name: string; phone: string | null } | null;
  dependent: { id: string; name: string; species: string | null } | null;
  dependent_alert?: string | null;
  service: { id: string; name: string } | null;
  professional: { id: string; display_name: string; color_code: string | null } | null;
  branch: { id: string; name: string } | null;
  room?: { id: string; name: string } | null;
  room_options?: { id: string; name: string; free: boolean }[] | null;
  timing: AppointmentTiming;
  record: { uses: boolean; status: 'draft' | 'signed' | 'locked' | null; required?: boolean };
  occupied_until: string;
  history?: AppointmentStep[];
  customer_timing?: TimingSummary;
}

export interface CustomerProfileSummary {
  visits: number;
  no_shows: number;
  spend_12m: number | null;
  balance: number | null;
  points: number | null;
  segments: { key: string; label: string }[];
  tags: { id: string; name: string; color: string | null }[];
  alert: string | null;
  block_after: number | null;
  document: string | null;
}

export interface AppointmentMessage {
  id: string;
  channel: string;
  kind: string;
  status: string;
  status_label: string;
  error: string | null;
  at: string;
}

export interface AppointmentTiming {
  planned_seconds: number | null;
  wait_seconds: number | null;
  service_seconds: number | null;
  running: 'wait' | 'service' | null;
  measured: boolean;
}

export interface TimingSummary {
  completed: number;
  measured: number;
  avg_minutes: number | null;
  planned_minutes: number | null;
  diff_minutes: number | null;
  total_minutes: number | null;
  avg_wait_minutes: number | null;
}

export interface AppointmentStep {
  from: string | null;
  to: string;
  to_name: string;
  reason: string | null;
  by: string | null;
  at: string;
}

export interface AppointmentContext {
  branches: { id: string; name: string }[];
  professionals: { id: string; display_name: string; color_code: string | null; branch_ids: string[] }[];
  services: {
    id: string; name: string; duration_minutes: number; price: string; professional_ids: string[]; branch_ids?: string[];
    category?: string | null; buffer_before?: number; buffer_after?: number; deposit?: { label: string; amount: number } | null;
  }[];
  can_override: boolean;
  slot_interval: number;
  respect_buffers?: boolean;
  origins?: { value: string; label: string }[];
  cancel_reasons?: string[];
  rooms?: { id: string; name: string; branch_id: string }[];
}

export const STATUS_STYLES: Record<string, { badge: string; block: string; dot: string }> = {
  pending:     { badge: 'bg-amber-50 text-amber-700',     block: 'bg-amber-50 border-amber-200 text-amber-800',       dot: 'bg-amber-500' },
  confirmed:   { badge: 'bg-sky-50 text-sky-700',         block: 'bg-sky-50 border-sky-200 text-sky-700',             dot: 'bg-sky-500' },
  checked_in:  { badge: 'bg-violet-50 text-violet-600',   block: 'bg-violet-50 border-violet-100 text-violet-600',    dot: 'bg-violet-500' },
  in_progress: { badge: 'bg-teal-50 text-teal-600',       block: 'bg-teal-50 border-teal-100 text-teal-600',          dot: 'bg-teal-500' },
  completed:   { badge: 'bg-emerald-50 text-emerald-700', block: 'bg-emerald-50 border-emerald-200 text-emerald-800', dot: 'bg-emerald-500' },
  cancelled:   { badge: 'bg-slate-100 text-slate-500',    block: 'bg-slate-100 border-slate-200 text-slate-500',      dot: 'bg-slate-400' },
  no_show:     { badge: 'bg-rose-50 text-rose-700',       block: 'bg-rose-50 border-rose-200 text-rose-700',          dot: 'bg-rose-500' },
};

export const statusStyle = (status: string) => STATUS_STYLES[status] ?? STATUS_STYLES.cancelled;

export const RELEASED = ['cancelled', 'no_show'];

export const actionLabel = (to: string, from: string): string => {
  switch (to) {
    case 'pending': return 'Volver a pendiente';
    case 'confirmed': return from === 'checked_in' ? 'Deshacer llegada' : 'Confirmar';
    case 'checked_in': return 'Registrar llegada';
    case 'in_progress': return 'Iniciar atención';
    case 'completed': return 'Dar por atendida';
    case 'cancelled': return 'Cancelar cita';
    case 'no_show': return 'No asistió';
    default: return to;
  }
};

export const toMinutes = (time: string): number => {
  const [h, m] = time.split(':').map(Number);
  return h * 60 + m;
};

export const fromMinutes = (minutes: number): string =>
  `${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`;

export const formatClock = (seconds: number): string => {
  const total = Math.max(0, Math.floor(seconds));
  const h = Math.floor(total / 3600);
  const m = Math.floor((total % 3600) / 60);
  const s = total % 60;
  return h > 0
    ? `${h}:${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`
    : `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
};

export type DependentDetail = {
  species: string | null;
  breed: string | null;
  sex: string | null;
  age: string | null;
  weight?: string | null;
  kind: string | null;
  color?: string | null;
  sterilized?: boolean | null;
  microchip?: string | null;
  relationship?: string | null;
  document?: string | null;
};

export const dependentLines = (detail: DependentDetail | null | undefined, species?: string | null): { main: string; extra: string } => {
  if (!detail) return { main: species ?? '', extra: '' };
  const main = [detail.relationship, detail.species, detail.breed, detail.sex, detail.age, detail.weight].filter(Boolean).join(' · ');
  const extra = [
    detail.color ? `Color: ${detail.color}` : null,
    detail.sterilized == null ? null : detail.sterilized ? 'Esterilizado' : 'Sin esterilizar',
    detail.microchip ? `Microchip ${detail.microchip}` : null,
    detail.document ? `Documento ${detail.document}` : null,
  ].filter(Boolean).join(' · ');
  return { main, extra };
};

export const formatMinutes = (minutes: number | null | undefined): string => {
  if (minutes === null || minutes === undefined) return '—';
  const total = Math.round(Math.abs(minutes));
  if (total < 60) return `${total} min`;
  return `${Math.floor(total / 60)} h ${String(total % 60).padStart(2, '0')} min`;
};

export const timeOf = (local: string): string => local.slice(11, 16);
export const dateOf = (local: string): string => local.slice(0, 10);

export const todayISO = (): string => {
  const now = new Date();
  return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
};

export const addDays = (date: string, days: number): string => {
  const [y, m, d] = date.split('-').map(Number);
  const next = new Date(y, m - 1, d + days);
  return `${next.getFullYear()}-${String(next.getMonth() + 1).padStart(2, '0')}-${String(next.getDate()).padStart(2, '0')}`;
};

export const formatDate = (date: string, options?: Intl.DateTimeFormatOptions): string => {
  const [y, m, d] = date.split('-').map(Number);
  return new Date(y, m - 1, d).toLocaleDateString('es-PE', options ?? { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
};

export const formatDateTime = (local: string): string =>
  `${formatDate(dateOf(local), { day: '2-digit', month: 'short', year: 'numeric' })}, ${timeOf(local)}`;

export const apiError = (error: any, fallback: string): string => {
  const errors = error?.response?.data?.errors;
  if (errors) {
    const first = Object.values(errors)[0];
    if (Array.isArray(first) && first[0]) return String(first[0]);
  }
  if (error?.response?.data?.message) return error.response.data.message;
  if (error?.response?.data?.code === 'OUT_OF_SCOPE') return 'Esto es de otra sede o de otra persona, y tu cuenta solo trabaja con lo suyo.';
  return fallback;
};
