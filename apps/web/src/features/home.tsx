'use client';

import { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { api } from '@/lib/axios';
import { useAuth } from '@/hooks/useAuth';
import Select from '@/app/components/common/Select';
import { useVocabulary } from '@/hooks/useVocabulary';
import PlanSelection from '@/features/subscriptions/PlanSelection';
import PlatformHomeCards from '@/features/platform/components/PlatformHomeCards';
import AnnouncementsBar from '@/features/announcements/components/AnnouncementsBar';
import OnboardingCard from '@/features/onboarding/OnboardingCard';
import { formatDateTime, statusStyle, timeOf } from '@/features/appointments/appointments';
import { CustomerLink } from '@/app/components/common/PersonLink';
import { formatMoney } from '@/lib/currency';
import { useAppointmentPanels } from '@/features/appointments/components/useAppointmentPanels';
import RevenueCard, { type RevenueDay } from '@/features/dashboard/RevenueCard';
import { AssistantCard, LowStockCard, MarketingCard, type AssistantData, type LowStockItem, type MarketingData } from '@/features/dashboard/SideCards';
import MarketplaceHomeCard from '@/features/marketplace/panel/MarketplaceHomeCard';
import MyDay, { BlockMyTimeButton, type MyDayData } from '@/features/dashboard/MyDay';
import {
  ShoppingCart,
  FileText,
  Plus,
  Users,
  Building2,
  Ticket,
  ArrowRight,
  ChevronRight,
  Zap,
  Layers,
  ArrowUp,
  ArrowDown,
  AlertCircle,
  Calendar as CalendarIcon,
  CheckCircle2,
  ListTodo,
  Rss,
  CalendarDays,
  ExternalLink,
  Loader2,
  AlertTriangle,
  CalendarOff,
  CalendarClock,
  ClipboardList,
  Hourglass,
  ListOrdered,
  Repeat,
  UserCheck,
  UserPlus,
  Wallet,
  Settings,
} from 'lucide-react';

import type { ConfiguracionSchemas } from '@/types/panel';
type DashboardData = ConfiguracionSchemas['DashboardData'];

const money = (value: number) => formatMoney(value, null, 0);

const greeting = () => {
  const hour = new Date().getHours();
  return hour < 12 ? 'Buenos días' : hour < 19 ? 'Buenas tardes' : 'Buenas noches';
};

export default function HomePage() {
  const { user, loading, hasModule, can } = useAuth();
  const vocab = useVocabulary();
  const [taskFilter, setTaskFilter] = useState<'pending' | 'completed'>('pending');
  const [data, setData] = useState<DashboardData | null>(null);
  const [error, setError] = useState('');
  const [periodDays, setPeriodDays] = useState(30);
  const [branchId, setBranchId] = useState('');

  const currentUser = user as any;
  const hasTenant = Boolean(currentUser?.tenant);
  const isPlatform = Boolean(currentUser?.is_saas_admin) || Boolean(currentUser?.is_saas_support);
  const hasActiveSubscription =
    currentUser?.tenant?.subscription?.status === 'active' ||
    Boolean(currentUser?.has_active_subscription) ||
    Boolean(currentUser?.plan_slug) ||
    isPlatform;
  const showsDashboard = hasTenant && hasActiveSubscription && hasModule('agenda');

  const load = useCallback(() => {
    api.get<ConfiguracionSchemas['DashboardData']>('/dashboard', { params: { days: periodDays, ...(branchId ? { branch_id: branchId } : {}) } })
      .then((res) => { setData(res.data); setError(''); })
      .catch((err) => setError(err?.response?.data?.message || 'No se pudo cargar el resumen de tu empresa.'));
  }, [periodDays, branchId]);

  const { openNew, openDetail, openRecord, panels } = useAppointmentPanels(load);

  useEffect(() => {
    if (loading || !showsDashboard) return;

    load();
    const timer = setInterval(load, 60000);
    return () => clearInterval(timer);
  }, [loading, showsDashboard, load]);

  if (loading) {
    return (
      <div className="min-h-[60vh] flex flex-col items-center justify-center gap-3">
        <Loader2 className="w-8 h-8 text-brand-accent animate-spin" />
        <p className="text-sm font-medium text-slate-500">Cargando información del sistema...</p>
      </div>
    );
  }

  if (!hasActiveSubscription) {
    return (
      <div className="max-w-7xl mx-auto space-y-6 pb-10 font-sans text-[#1F2937]">
        <div className="p-4 bg-amber-50 border border-amber-200 text-amber-800 rounded-2xl flex items-center gap-3 text-xs font-semibold">
          <AlertTriangle className="w-5 h-5 shrink-0 text-amber-600" />
          <span>Tu empresa no cuenta con un plan o suscripción activa. Elige uno para seguir usando el sistema.</span>
        </div>
        <PlanSelection isEmbedded />
      </div>
    );
  }

  const today = new Date();
  const formattedDate = today.toLocaleDateString('es-ES', {
    weekday: 'long',
    year: 'numeric',
    month: 'long',
    day: 'numeric',
  });
  const weekday = today.toLocaleDateString('es-ES', { weekday: 'long' });
  const own = data?.scope === 'own';
  const client = vocab.client.toLowerCase();
  const clients = vocab.clients.toLowerCase();

  const seesAgenda = can('agenda.view');
  const quickActions = hasTenant
    ? [
        { label: 'Nueva cita', icon: CalendarDays, href: '/agenda?nueva=1', need: 'agenda.create' },
        { label: `${vocab.pick('client', 'Nuevo', 'Nueva')} ${vocab.client.toLowerCase()}`, icon: UserPlus, href: '/customers?nuevo=1', need: 'customers.create' },
        hasModule('walkin') ? { label: 'Cola sin cita', icon: ListOrdered, href: '/walkin', need: 'walkin.view' }
          : hasModule('classes') ? { label: 'Clases', icon: CalendarClock, href: '/classes', need: 'classes.view' }
          : hasModule('records') ? { label: 'Fichas de atención', icon: ClipboardList, href: '/records', need: 'records.view' }
          : { label: 'Lista de espera', icon: Hourglass, href: '/waitlist', need: 'waitlist.view' },
        own ? { label: 'Controles y seguimiento', icon: Repeat, href: '/recalls', need: 'recalls.view' } : { label: 'Bloqueos y ausencias', icon: CalendarOff, href: '/blocks', need: 'blocks.view' },
      ].filter((item) => can(item.need))
    : [
        { label: 'Empresas', icon: Building2, href: '/admin/tenants' },
        { label: 'Planes', icon: Ticket, href: '/admin/plans' },
        { label: 'Plantillas de rubros', icon: Layers, href: '/admin/business-types' },
        { label: 'Configuración', icon: Settings, href: '/admin/configuration' },
      ].filter((item) => currentUser?.is_saas_admin || item.href === '/admin/tenants');

  const pendingLabels: Record<string, { label: string; detail: string }> = {
    to_confirm: { label: 'Citas por confirmar', detail: 'De hoy y de mañana' },
    unclosed: { label: 'Citas pasadas sin cerrar', detail: 'Falta marcar si se atendieron o no asistieron' },
    blocked: { label: 'Citas dentro de un bloqueo o feriado', detail: 'Hay que reprogramarlas o cancelarlas' },
    recalls: { label: 'Controles vencidos', detail: `${vocab.clients} que ya debían volver` },
    waitlist: { label: 'En lista de espera', detail: 'Esperan que se libere un horario' },
    walkin: { label: 'En cola sin cita hoy', detail: `${vocab.clients} esperando atención` },
    draft_records: { label: 'Fichas sin firmar', detail: 'Borradores por terminar' },
    low_stock: { label: 'Productos con poco stock', detail: 'Llegaron a su stock mínimo o se acabaron' },
    missing_records: { label: 'Atenciones sin ficha', detail: 'Atendidas en los últimos 7 días y su ficha no se empezó' },
    quotes_sent: { label: 'Presupuestos sin respuesta', detail: `Se enviaron y ${vocab.pick('client', 'el', 'la')} ${client} aún no responde` },
    uncharged: { label: 'Atenciones sin cobrar', detail: 'Atendidas en los últimos 7 días y todavía sin venta' },
    sales_open: { label: 'Ventas por cobrar', detail: 'Quedaron sin pagar, como una cita agendada desde el carrito que no se cobró' },
    sales_old: { label: 'Ventas por cobrar hace más de 7 días', detail: 'Cóbralas o anúlalas si ya no corresponden' },
    cash_closed: { label: 'Caja cerrada', detail: 'Ábrela para cobrar en efectivo' },
    cash_stale: { label: 'Caja abierta desde otro día', detail: 'Cierra el turno anterior con su arqueo' },
    cash_review: { label: 'Cierres de caja con diferencia', detail: 'Revisa la explicación y apruébalos u obsérvalos' },
    invoices_error: { label: 'Comprobantes con error o rechazados', detail: 'Reintenta el envío o emite una nota de crédito' },
    payment_links: { label: 'Pagos por enlace pendientes', detail: 'Enlaces enviados que aún no se pagan' },
    transfers_review: { label: 'Transferencias por revisar', detail: `Comprobantes que mandaron ${vocab.pick('client', 'los', 'las')} ${clients} al pagar` },
    commissions_pending: { label: 'Comisiones por aprobar', detail: 'Calculadas y esperando tu aprobación' },
    memberships_ending: { label: 'Membresías que vencen en 5 días', detail: 'Ofrece la renovación a tiempo' },
    refunds_pending: { label: 'Devoluciones por aprobar', detail: 'Pedidas por caja o recepción' },
    messages_failed: { label: 'Mensajes no entregados', detail: 'De los últimos 2 días: revisa el número o el correo' },
  };
  const pendingDetail = (item: DashboardData['pending'][number]) => {
    const base = pendingLabels[item.key]?.detail;
    return item.names && item.names.length > 0 && item.count > 0 ? `${item.names.join(', ')}${item.count > item.names.length ? '…' : ''} · ${base}` : base;
  };
  const pendingItems = (data?.pending ?? []).filter((item) => item.count > 0);
  const clearItems = (data?.pending ?? []).filter((item) => item.count === 0);

  const change = data && data.today.last_week > 0
    ? Math.round(((data.today.total - data.today.last_week) * 100) / data.today.last_week)
    : null;

  const activityText = (event: DashboardData['activity'][number]) => {
    if (event.from === null) return event.by_customer ? 'reservó desde el portal' : 'tiene una cita nueva';
    if (event.from === event.to) return 'cambió de fecha';
    return `pasó a ${event.to_name.toLowerCase()}`;
  };

  return (
    <div className="max-w-7xl mx-auto space-y-8 pb-10 font-sans text-[#1F2937]" data-dashboard={data ? 'ready' : 'loading'}>
      <AnnouncementsBar />
      <div className="flex flex-col md:flex-row md:items-end justify-between gap-4 pt-2 pb-2 border-b border-slate-200/60">
        <div className="space-y-1">
          <div className="flex items-center gap-2 text-xs font-semibold text-brand-accent uppercase tracking-wider">
            <CalendarIcon className="w-3.5 h-3.5" />
            <span>{formattedDate}</span>
          </div>
          <h1 className="text-3xl md:text-4xl font-black text-brand-ink tracking-tight">
            {greeting()}, {currentUser?.first_name?.trim() ? `${currentUser.first_name} ${currentUser.last_name}` : 'Usuario'}
          </h1>
          <p className="text-slate-500 text-sm font-medium">
            {!hasTenant
              ? 'Consola de la plataforma.'
              : own
                ? 'Tu agenda de hoy y lo que tienes por resolver.'
                : `Lo que pasa hoy en ${currentUser.tenant.name} y lo que hay por resolver.`}
          </p>
          {currentUser?.tenant?.code && !own && (
            <p className="text-xs text-slate-500 font-medium">
              Código de empresa para el registro de tus {clients}:{' '}
              <span className="font-mono font-bold text-brand-ink tracking-widest">{currentUser.tenant.code}</span>
            </p>
          )}
        </div>

        {showsDashboard && (
          <div className="flex flex-wrap items-center gap-3">
            {can('agenda.create') ? (
              <button
                type="button"
                onClick={() => openNew()}
                data-action="new-appointment"
                className="bg-brand hover:bg-brand-hover text-white font-bold px-5 py-2.5 rounded-tl-xl rounded-br-xl rounded-tr-sm rounded-bl-sm flex items-center gap-2 text-sm shadow-sm transition-all hover:shadow-md active:scale-95 cursor-pointer"
              >
                <Plus className="w-4 h-4 text-brand-soft stroke-[2.5]" />
                Nueva cita
              </button>
            ) : seesAgenda ? (
              <Link
                href="/agenda"
                className="bg-brand hover:bg-brand-hover text-white font-bold px-5 py-2.5 rounded-tl-xl rounded-br-xl rounded-tr-sm rounded-bl-sm flex items-center gap-2 text-sm shadow-sm transition-all hover:shadow-md active:scale-95"
              >
                <CalendarIcon className="w-4 h-4 text-brand-soft" />
                Ver agenda
              </Link>
            ) : null}

            {!own && hasModule('pos') && can('pos.view') && (
              <Link
                href="/pos"
                data-action="new-sale"
                className="bg-white hover:bg-slate-50 text-brand-ink font-semibold px-4 py-2.5 rounded-tl-xl rounded-br-xl rounded-tr-sm rounded-bl-sm text-sm transition-all border border-slate-200 flex items-center gap-2 shadow-2xs"
              >
                <ShoppingCart className="w-4 h-4 text-brand-accent" />
                Nueva venta
              </Link>
            )}

            {hasModule('quotes') && can('quotes.view') && (
              <Link
                href="/quotes"
                data-action="quotes"
                className="bg-white hover:bg-slate-50 text-brand-ink font-semibold px-4 py-2.5 rounded-tl-xl rounded-br-xl rounded-tr-sm rounded-bl-sm text-sm transition-all border border-slate-200 flex items-center gap-2 shadow-2xs"
              >
                <FileText className="w-4 h-4 text-brand-accent" />
                Presupuestos
              </Link>
            )}

            {own && data?.my_day?.can_block && <BlockMyTimeButton onSaved={load} />}

            {seesAgenda && (
              <Link
                href="/appointments"
                className="bg-white hover:bg-slate-50 text-brand-ink font-semibold px-4 py-2.5 rounded-tl-xl rounded-br-xl rounded-tr-sm rounded-bl-sm text-sm transition-all border border-slate-200 flex items-center gap-2 shadow-2xs"
              >
                Ver citas
                <ArrowRight className="w-4 h-4 text-brand-accent" />
              </Link>
            )}
          </div>
        )}
      </div>

      {hasTenant && !own && <OnboardingCard />}

      {error && (
        <p role="alert" className="p-4 bg-red-50 border border-red-100 text-red-700 rounded-2xl text-xs font-semibold">{error}</p>
      )}

      {showsDashboard && !data && !error && (
        <div className="min-h-[30vh] flex items-center justify-center gap-3 text-sm font-medium text-slate-500">
          <Loader2 className="w-5 h-5 text-brand-accent animate-spin" /> Cargando el resumen de tu empresa...
        </div>
      )}

      {data?.my_day && <MyDay data={data.my_day} onOpen={openDetail} onOpenRecord={openRecord} onChanged={load} />}

      {data && (
        <>
          {!data.my_day && seesAgenda && (
          <div className="bg-white rounded-tr-[2rem] rounded-bl-[2rem] rounded-tl-md rounded-br-md border border-slate-200/80 shadow-xs p-6" data-card="upcoming">
            <div className="flex items-center justify-between pb-4 border-b border-slate-100 mb-5">
              <div className="flex items-center gap-2">
                <div className="p-1.5 bg-brand-soft/20 text-brand-ink rounded-lg">
                  <CalendarDays className="w-4 h-4" />
                </div>
                <h2 className="text-xs font-bold text-brand-ink uppercase tracking-wider">
                  {own ? 'Tus próximas citas de hoy' : 'Próximas citas de hoy'}
                </h2>
              </div>
              <span className="text-[11px] text-slate-500 font-medium">Se actualiza sola cada minuto</span>
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
              <div className="lg:col-span-7 space-y-3">
                {data.today.upcoming.length === 0 && (
                  <div className="p-6 text-center text-xs text-slate-500 bg-slate-50/80 rounded-xl border border-slate-100">
                    <CheckCircle2 className="w-8 h-8 text-emerald-500/40 mx-auto mb-2" />
                    {data.today.total > 0 ? 'No quedan citas por atender hoy.' : 'No hay citas para hoy.'}
                  </div>
                )}

                {data.today.upcoming.map((item) => (
                  <button type="button" key={item.id} onClick={() => openDetail(item.id)} data-upcoming={item.id} className="w-full text-left flex items-center gap-3 p-3 bg-slate-50/80 rounded-xl border border-slate-100 hover:border-brand-soft/60 transition-colors cursor-pointer">
                    <div className="text-xs font-bold text-slate-500 w-12 text-right">{timeOf(item.starts_at)}</div>
                    <div className={`w-1 h-8 rounded-full ${statusStyle(item.status).dot}`} />
                    <div className="flex-1 min-w-0">
                      <p className="text-xs font-bold text-brand-ink truncate">{item.who ?? vocab.client}</p>
                      <p className="text-[11px] text-slate-500 truncate">
                        {[item.service, own ? null : item.professional, data.today.branches.length > 1 ? item.branch : null, item.source].filter(Boolean).join(' • ')}
                      </p>
                    </div>
                    <span className={`px-2 py-0.5 text-[10px] rounded-md font-semibold shrink-0 ${statusStyle(item.status).badge}`}>{item.status_name}</span>
                  </button>
                ))}
              </div>

              <div className="lg:col-span-5 bg-slate-50 p-5 rounded-2xl border border-slate-200/60 flex flex-col justify-between space-y-4" data-card="now">
                <div>
                  <h3 className="text-sm font-bold text-brand-ink">Ahora mismo</h3>
                  <div className="grid grid-cols-3 gap-3 mt-3">
                    {[
                      { id: 'waiting', label: 'En espera', value: data.today.waiting },
                      { id: 'in_progress', label: 'En atención', value: data.today.in_progress },
                      { id: 'to_confirm', label: 'Por confirmar', value: data.today.to_confirm },
                    ].map((item) => (
                      <div key={item.id} data-now={item.id} className="bg-white rounded-xl border border-slate-200/60 px-3 py-2.5">
                        <span className="block text-2xl font-extrabold text-brand-ink tracking-tight">{item.value}</span>
                        <span className="block text-[11px] text-slate-500 font-medium">{item.label}</span>
                      </div>
                    ))}
                  </div>

                  {data.today.branches.length > 1 && (
                    <ul className="mt-4 space-y-1.5" data-branches>
                      {data.today.branches.map((branch) => (
                        <li key={branch.name} className="flex items-center justify-between text-xs text-slate-600">
                          <span className="truncate">{branch.name}</span>
                          <span className="font-bold text-brand-ink">{branch.count} {branch.count === 1 ? 'cita' : 'citas'}</span>
                        </li>
                      ))}
                    </ul>
                  )}
                </div>
                <Link
                  href="/agenda"
                  className="self-start inline-flex items-center gap-2 px-4 py-2 bg-brand hover:bg-brand-hover text-white text-xs font-bold rounded-xl transition-all shadow-xs cursor-pointer"
                >
                  <CalendarIcon className="w-3.5 h-3.5 text-brand-soft" />
                  Ir a la agenda
                </Link>
              </div>
            </div>
          </div>
          )}

          <div className="grid grid-cols-1 lg:grid-cols-12 gap-5">
            <div className="lg:col-span-4 bg-gradient-to-br from-brand to-brand-hover text-white rounded-tl-[2rem] rounded-br-[2rem] rounded-tr-md rounded-bl-md p-7 flex flex-col justify-between shadow-lg relative overflow-hidden" data-card="today">
              <div className="absolute right-0 top-0 w-32 h-32 bg-brand-soft/10 rounded-full blur-2xl pointer-events-none" />

              <div className="relative z-10">
                <div className="flex items-center justify-between border-b border-white/10 pb-4">
                  <span className="text-xs font-bold text-brand-soft uppercase tracking-wider flex items-center gap-2">
                    <CalendarDays className="w-4 h-4" /> Citas de hoy
                  </span>
                  {change !== null && (
                    <span title={`Frente al ${weekday} pasado (${data.today.last_week})`} className="px-2.5 py-0.5 rounded-full bg-brand-soft/20 text-brand-soft border border-brand-soft/30 text-[11px] font-bold flex items-center gap-1">
                      {change >= 0 ? <ArrowUp className="w-3 h-3" /> : <ArrowDown className="w-3 h-3" />} {change >= 0 ? '+' : ''}{change}%
                    </span>
                  )}
                </div>

                <div className="mt-6 space-y-1">
                  <div className="text-5xl font-black tracking-tight text-white" data-today-total>{data.today.total}</div>
                  <p className="text-xs text-slate-300 font-medium">
                    {data.today.completed} {data.today.completed === 1 ? 'atendida' : 'atendidas'}{data.today.released > 0 ? ` · ${data.today.released} ${data.today.released === 1 ? 'cancelada' : 'canceladas'} o ausentes` : ''}
                    {change !== null ? ` · el ${weekday} pasado fueron ${data.today.last_week}` : ''}
                  </p>
                </div>
              </div>

              <div className="relative z-10 mt-8 pt-4 border-t border-white/10 flex items-center justify-between text-xs text-slate-300">
                <span>{data.today.occupancy === null ? 'Sin horario hoy' : `Agenda ocupada: ${data.today.occupancy}%`}</span>
                {data.today.value !== null && <span className="font-bold text-brand-soft">{money(data.today.value)} {own ? 'atendido' : 'cobrado hoy'}</span>}
              </div>
              {!own && (data.today.occupancy_by_professional?.length ?? 0) > 1 && (
                <ul className="relative z-10 mt-3 space-y-1.5" data-occupancy-by-pro>
                  {data.today.occupancy_by_professional!.slice(0, 6).map((row) => (
                    <li key={row.id} className="flex items-center gap-2 text-[11px] text-slate-300">
                      <span className="w-28 truncate">{row.name}</span>
                      <span className="flex-1 h-1.5 rounded-full bg-white/10 overflow-hidden">
                        <span className="block h-full bg-brand-soft" style={{ width: `${row.occupancy ?? 0}%` }} />
                      </span>
                      <span className="w-14 text-right font-semibold tabular-nums">{row.occupancy === null ? 'Sin horario' : `${row.occupancy}%`}</span>
                    </li>
                  ))}
                </ul>
              )}
            </div>

            <div className="lg:col-span-8 bg-white rounded-tr-[2rem] rounded-bl-[2rem] rounded-tl-md rounded-bl-md border border-slate-200/80 shadow-xs p-6 flex flex-col justify-between" data-card="month">
              <div className="flex flex-wrap items-center justify-between gap-2 pb-4 border-b border-slate-100">
                <h2 className="text-xs font-bold text-brand-ink uppercase tracking-wider flex items-center gap-2">
                  <Layers className="w-4 h-4 text-brand-accent" /> {own ? `Tus últimos ${periodDays} días` : `Últimos ${periodDays} días`}
                </h2>
                <span className="flex flex-wrap items-center gap-2 text-xs text-slate-500" data-home-period>
                  <Select
                    variant="chip"
                    ariaLabel="Periodo del resumen"
                    clearable={false}
                    value={periodDays}
                    onChange={(e) => setPeriodDays(Number(e.target.value))}
                    options={[7, 30, 90].map((days) => ({ value: days, label: `${days} días` }))}
                  />
                  {!own && !data.branch_locked && (currentUser?.branch_choices?.length ?? 0) > 1 && (
                    <Select
                      variant="chip"
                      ariaLabel="Sede del resumen"
                      placeholder="Todas las sedes"
                      value={branchId}
                      onChange={(e) => setBranchId(String(e.target.value))}
                      options={(currentUser.branch_choices as { id: string; name: string }[]).map((branch) => ({ value: branch.id, label: branch.name }))}
                    />
                  )}
                </span>
                {can('attention.view') && (
                  <Link href="/attention-times" className="text-xs font-bold text-brand-accent hover:text-brand-ink flex items-center gap-1">
                    Tiempos de atención <ExternalLink className="w-3 h-3" />
                  </Link>
                )}
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-3 gap-6 my-4 divide-y sm:divide-y-0 sm:divide-x divide-slate-100">
                <div className="pt-4 sm:pt-0 sm:pr-4 space-y-3" data-metric="attendance">
                  <div className="flex items-center justify-between">
                    <span className="text-xs font-bold text-slate-600">Asistencia</span>
                    <div className="p-2 bg-brand-soft/15 text-brand-ink rounded-xl border border-brand-soft/30">
                      <UserCheck className="w-4 h-4" />
                    </div>
                  </div>
                  <div>
                    <span className="text-3xl font-extrabold text-brand-ink tracking-tight">{data.month.attendance === null ? '—' : `${data.month.attendance}%`}</span>
                    <div className="mt-2 inline-flex items-center gap-1.5 text-brand-ink bg-slate-100 px-2.5 py-1 rounded-lg text-[11px] font-semibold">
                      <AlertCircle className="w-3 h-3 text-amber-500" /> {data.month.no_show} no asistieron · {data.month.cancelled} cancelaron
                    </div>
                  </div>
                </div>

                <div className="pt-4 sm:pt-0 sm:px-4 space-y-3" data-metric="new-customers">
                  <div className="flex items-center justify-between">
                    <span className="text-xs font-bold text-slate-600">{vocab.clients} {vocab.pick('client', 'nuevos', 'nuevas')} este mes</span>
                    <div className="p-2 bg-brand-soft/15 text-brand-ink rounded-xl border border-brand-soft/30">
                      <Users className="w-4 h-4" />
                    </div>
                  </div>
                  <div>
                    <span className="text-3xl font-extrabold text-brand-ink tracking-tight">{data.month.new_customers}</span>
                    <div className="mt-2 inline-flex items-center gap-1.5 text-slate-700 bg-slate-100 px-2.5 py-1 rounded-lg text-[11px] font-semibold">
                      <Users className="w-3 h-3 text-slate-500" /> {data.month.new_customers_before} el mes pasado
                    </div>
                  </div>
                </div>

                <div className="pt-4 sm:pt-0 sm:pl-4 space-y-3" data-metric="value">
                  <div className="flex items-center justify-between">
                    <span className="text-xs font-bold text-slate-600">{own ? 'Tu producción' : 'Cobrado'}</span>
                    <div className="p-2 bg-slate-100 text-slate-600 rounded-xl">
                      <Wallet className="w-4 h-4" />
                    </div>
                  </div>
                  <div>
                    <span className="text-3xl font-extrabold text-brand-ink tracking-tight">{data.month.value === null ? '—' : money(data.month.value)}</span>
                    <div className="mt-2 inline-flex items-center gap-1.5 text-slate-700 bg-slate-100 px-2.5 py-1 rounded-lg text-[11px] font-semibold">
                      <CheckCircle2 className="w-3 h-3 text-emerald-500" /> {data.month.attended} {data.month.attended === 1 ? 'cita' : 'citas'} atendidas
                    </div>
                    {(data.month.other_currencies ?? []).length > 0 && (
                      <span className="block mt-2 text-[11px] text-slate-600" data-other-currencies>
                        Además: {(data.month.other_currencies ?? []).map((c) => `${formatMoney(c.amount, c.code)}${c.equivalent !== null ? ` (≈ ${money(c.equivalent)})` : ''}`).join(' · ')}
                      </span>
                    )}
                  </div>
                </div>
              </div>

              <div className="pt-3 border-t border-slate-100 text-[11px] text-slate-500 flex flex-wrap items-center justify-between gap-2" data-top-services>
                <span>
                  <span className="font-bold text-brand-ink">Lo más pedido:</span>{' '}
                  {data.month.top_services.length ? data.month.top_services.map((service) => `${service.name} (${service.count})`).join(' · ') : 'aún no hay citas'}
                </span>
                <span className="text-slate-500">{own ? 'Tu producción suma el precio de las citas atendidas; no es lo cobrado.' : `Cobrado suma los pagos recibidos en los últimos ${periodDays} días.`}</span>
                {own && can('reports.own') && (
                  <Link href="/reports" data-link="my-numbers" className="font-bold text-brand-accent hover:text-brand-ink">Ver mis números →</Link>
                )}
              </div>
            </div>
          </div>

          {data.revenue && <RevenueCard days={data.revenue} ticket={data.month.ticket ?? null} sales={data.month.sales ?? null} canReports={can('reports.view')} />}
        </>
      )}

      {!hasTenant && currentUser?.is_saas_admin && <PlatformHomeCards />}

      {quickActions.length > 0 && (
      <div className="bg-white p-6 rounded-2xl border border-slate-200/80 shadow-xs space-y-4" data-card="quick">
        <div className="flex items-center justify-between border-b border-slate-100 pb-3">
          <div className="flex items-center gap-2">
            <div className="p-1.5 bg-brand-soft/20 text-brand-ink rounded-lg">
              <Zap className="w-4 h-4" />
            </div>
            <span className="text-xs font-bold uppercase tracking-wider text-brand-ink">Acciones Rápidas</span>
          </div>
          <span className="text-[11px] text-slate-500">Atajos frecuentes</span>
        </div>

        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
          {quickActions.map((item) => {
            const Icon = item.icon;
            return (
              <Link
                key={item.href + item.label}
                href={item.href}
                className="flex items-center justify-between p-3.5 bg-slate-50 hover:bg-brand-soft/10 text-slate-700 hover:text-brand-ink text-xs font-semibold rounded-tl-xl rounded-br-xl rounded-tr-sm rounded-bl-sm border border-slate-200/60 hover:border-brand-soft/50 transition-all duration-200 group"
              >
                <div className="flex items-center gap-3">
                  <div className="p-2 bg-white rounded-lg text-brand-accent shadow-2xs group-hover:scale-105 transition-transform border border-slate-100">
                    <Icon className="w-4 h-4" />
                  </div>
                  <span>{item.label}</span>
                </div>
                <ChevronRight className="w-4 h-4 text-slate-500 group-hover:text-brand-ink group-hover:translate-x-1 transition-all" />
              </Link>
            );
          })}
        </div>
      </div>
      )}

      {data && (
        <div className={`grid grid-cols-1 gap-6 ${seesAgenda ? 'lg:grid-cols-2' : ''}`}>
          <div className="bg-white rounded-tr-[2rem] rounded-bl-[2rem] rounded-tl-md rounded-br-md border border-slate-200/80 shadow-xs p-6 flex flex-col justify-between" data-card="pending">
            <div>
              <div className="flex items-center justify-between pb-4 border-b border-slate-100">
                <div className="flex items-center gap-2">
                  <ListTodo className="w-4 h-4 text-brand-accent" />
                  <h3 className="font-bold text-brand-ink text-sm">Por resolver</h3>
                </div>

                <div className="flex items-center bg-slate-100 p-0.5 rounded-lg border border-slate-200/60 text-xs font-semibold">
                  <button
                    type="button"
                    data-filter="pending"
                    onClick={() => setTaskFilter('pending')}
                    className={`px-3 py-1 rounded-md transition-all cursor-pointer ${
                      taskFilter === 'pending'
                        ? 'bg-white text-brand-ink shadow-2xs'
                        : 'text-slate-500 hover:text-slate-700'
                    }`}
                  >
                    Pendientes
                  </button>
                  <button
                    type="button"
                    data-filter="completed"
                    onClick={() => setTaskFilter('completed')}
                    className={`px-3 py-1 rounded-md transition-all cursor-pointer ${
                      taskFilter === 'completed'
                        ? 'bg-white text-brand-ink shadow-2xs'
                        : 'text-slate-500 hover:text-slate-700'
                    }`}
                  >
                    Al día
                  </button>
                </div>
              </div>

              <div className="mt-4 space-y-2.5" data-pending-list={taskFilter}>
                {taskFilter === 'pending' && pendingItems.length === 0 && (
                  <div className="p-6 text-center text-xs text-slate-500">
                    <CheckCircle2 className="w-8 h-8 text-emerald-500/40 mx-auto mb-2" />
                    Todo al día: no hay nada por resolver.
                  </div>
                )}
                {taskFilter === 'completed' && clearItems.length === 0 && (
                  <div className="p-6 text-center text-xs text-slate-500">Todavía hay pendientes en todos los frentes.</div>
                )}

                {(taskFilter === 'pending' ? pendingItems : clearItems).map((item) => (
                  <Link key={item.key} href={item.href} data-pending={item.key} className="p-3 bg-slate-50 rounded-xl border border-slate-200/60 flex items-center justify-between gap-3 hover:border-brand-soft/60 transition-colors">
                    <div className="flex items-center gap-3 min-w-0">
                      {item.count > 0
                        ? <div className="w-5 h-5 rounded-full border-2 border-slate-300 shrink-0" />
                        : <CheckCircle2 className="w-5 h-5 text-emerald-500 shrink-0" />}
                      <div className="min-w-0">
                        <p className="text-xs font-bold text-slate-800">{pendingLabels[item.key]?.label ?? item.key}</p>
                        <p className="text-[11px] text-slate-500 truncate">{pendingDetail(item)}</p>
                      </div>
                    </div>
                    {item.count > 0 ? (
                      <span className="text-[10px] font-semibold text-amber-700 bg-amber-50 px-2 py-0.5 rounded-md border border-amber-200 shrink-0">{item.count}</span>
                    ) : (
                      <span className="text-[10px] font-semibold text-slate-600 bg-slate-200/60 px-2 py-0.5 rounded-md shrink-0">Al día</span>
                    )}
                  </Link>
                ))}
              </div>
            </div>

            <div className="pt-4 mt-4 border-t border-slate-100 flex items-center justify-between">
              {can('agenda.create') ? (
                <button type="button" onClick={() => openNew()} className="inline-flex items-center gap-1.5 text-xs font-bold text-brand-ink hover:text-brand-accent transition-colors cursor-pointer">
                  <Plus className="w-3.5 h-3.5 text-brand-accent" /> Nueva cita
                </button>
              ) : <span />}
              <span className="text-[11px] text-slate-500">{pendingItems.length} {pendingItems.length === 1 ? 'pendiente' : 'pendientes'}</span>
            </div>
          </div>

          {seesAgenda && (
          <div className="bg-white rounded-tr-[2rem] rounded-bl-[2rem] rounded-tl-md rounded-br-md border border-slate-200/80 shadow-xs p-6 flex flex-col justify-between" data-card="activity">
            <div>
              <div className="flex items-center justify-between pb-4 border-b border-slate-100">
                <div className="flex items-center gap-2">
                  <Rss className="w-4 h-4 text-brand-accent" />
                  <h3 className="font-bold text-brand-ink text-sm">Actividad reciente</h3>
                </div>
                <Link href="/appointments" className="text-xs font-bold text-brand-accent hover:text-brand-ink flex items-center gap-1">
                  Ver citas <ExternalLink className="w-3 h-3" />
                </Link>
              </div>

              <p className="text-xs text-slate-500 mt-3 mb-4">
                Los últimos movimientos de {own ? 'tus citas' : 'las citas'}: reservas, confirmaciones, atenciones y cancelaciones.
              </p>

              <div className="space-y-3">
                {data.activity.length === 0 && <p className="p-6 text-center text-xs text-slate-500">Aún no hay movimientos.</p>}

                {data.activity.map((event, index) => (
                  <div key={index} className="p-3 bg-slate-50 rounded-xl border border-slate-200/60 flex items-start gap-3" data-activity={event.to}>
                    <div className={`w-2 h-2 rounded-full mt-1.5 shrink-0 ${statusStyle(event.to).dot}`} />
                    <div className="text-xs min-w-0">
                      <p className="text-slate-800">
                        <CustomerLink id={event.customer_id} className="font-bold">{event.who ?? `Un ${client}`}</CustomerLink> {activityText(event)}
                        {event.code && <> · <span className="font-mono text-brand-ink">{event.code}</span></>}
                      </p>
                      <span className="text-[10px] text-slate-500">
                        {[formatDateTime(event.at), event.service, event.by_customer ? 'desde el portal' : event.by].filter(Boolean).join(' • ')}
                      </span>
                    </div>
                  </div>
                ))}
              </div>
            </div>

            <div className="pt-3 border-t border-slate-100 text-[11px] text-slate-500 text-right mt-4">
              Se actualiza sola cada minuto
            </div>
          </div>
          )}
        </div>
      )}

      {data && ((data.low_stock?.length ?? 0) > 0 || data.marketing || data.assistant || can('marketplace.view')) && (
        <div className="grid grid-cols-1 lg:grid-cols-2 gap-6 empty:hidden">
          {data.marketing && <MarketingCard data={data.marketing} />}
          {data.assistant && <AssistantCard data={data.assistant} />}
          {(data.low_stock?.length ?? 0) > 0 && <LowStockCard items={data.low_stock!} />}
          {can('marketplace.view') && <MarketplaceHomeCard />}
        </div>
      )}

      {showsDashboard && panels}
    </div>
  );
}
