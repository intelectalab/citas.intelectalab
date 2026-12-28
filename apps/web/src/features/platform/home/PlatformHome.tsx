'use client';

import { useCallback, useEffect, useRef, useState } from 'react';
import Link from 'next/link';
import { Building2, ChevronRight, Layers, Loader2, Megaphone, Settings, Store, Ticket, UserPlus } from 'lucide-react';
import { LoadError } from '@/app/components/common/Alert';
import { Panel, linkClass, outlineClass, plural } from '@/features/dashboard/home/shared';
import WriteOwnerDrawer from '@/features/tenants/components/WriteOwnerDrawer';
import { STANDING_FILTERS, STANDING_TONE, type StandingFilter } from '@/features/tenants/standing';
import SiteImage from '@/features/web/components/SiteImage';
import { apiError } from '@/features/appointments/appointments';
import { useMenu } from '@/app/components/layout/menu';
import { refreshMenuPending } from '@/hooks/useMenuPending';
import { api } from '@/lib/axios';
import { formatMoney } from '@/lib/currency';
import { formatPhone } from '@/lib/phone';
import type { ConsolaInicioSchemas } from '@/types/panel';
import RevenueChart from './RevenueChart';

type Home = ConsolaInicioSchemas['PlatformHome'];
type Item = ConsolaInicioSchemas['HomeQueueItem'];
type Photo = ConsolaInicioSchemas['HomePhoto'];

const EVERY = 60000;
const CAMPAIGNS = '/admin/campaigns';
const bandButton = 'inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-lg text-sm font-bold transition-colors cursor-pointer';

const QUICK = [
  { label: 'Empresas', icon: Building2, href: '/admin/tenants' },
  { label: 'Planes', icon: Ticket, href: '/admin/plans' },
  { label: 'Plantillas de rubros', icon: Layers, href: '/admin/business-types' },
  { label: 'Configuración', icon: Settings, href: '/admin/configuration' },
];

const dayText = (now: string) => {
  const text = new Date(`${now.slice(0, 10)}T12:00:00`).toLocaleDateString('es-PE', { weekday: 'long', day: 'numeric', month: 'long' });
  return text.charAt(0).toUpperCase() + text.slice(1);
};

function Face({ photo, className }: { photo: Photo | null; className: string }) {
  return photo?.url
    ? <SiteImage image={{ ...photo, alt: '' }} sizes="96px" className={`${className} rounded-xl shrink-0`} />
    : <span aria-hidden="true" className={`${className} rounded-xl shrink-0 bg-brand-tint text-brand-soft-ink flex items-center justify-center`}><Store size={20} /></span>;
}

const ACTIONS: Record<Item['kind'], string> = { conversation: 'Responder', demo: 'Ver', task: 'Ver', trial: 'Ver', collect: 'Cobrar', write: 'Escribir' };

function Queue({ id, title, queue, more, onWrite }: { id: string; title: string; queue: Home['sell']; more: { label: string; href: string } | null; onWrite: (item: Item) => void }) {
  return (
    <div className="min-w-0 flex flex-col" data-queue={id}>
      <h3 className="text-sm font-bold text-brand-ink mb-1">{title} <span className="text-slate-500 font-semibold" data-queue-total>{queue.total}</span></h3>
      {queue.items.length === 0 ? <p className="text-sm text-slate-500 py-3">Nada pendiente</p> : (
        <ul className="divide-y divide-slate-100">
          {queue.items.map((item) => (
            <li key={`${item.kind}-${item.id}`} className="flex items-center gap-3 py-3" data-queue-item={item.kind}>
              <Face photo={item.photo} className="w-11 h-11" />
              <span className="flex-1 min-w-0">
                <Link href={item.href} className="block text-sm font-semibold text-brand-ink hover:underline break-words">{/^\d{8,15}$/.test(item.title) ? formatPhone(`+${item.title}`) : item.title}</Link>
                <span className="block text-xs text-slate-600 break-words">{item.detail}</span>
              </span>
              {item.kind === 'collect' || item.kind === 'write'
                ? <button type="button" onClick={() => onWrite(item)} aria-label={`${ACTIONS[item.kind]} a ${item.title}`} className={outlineClass}>{ACTIONS[item.kind]}</button>
                : <Link href={item.href} aria-label={`${ACTIONS[item.kind]}: ${item.title}`} className={outlineClass}>{ACTIONS[item.kind]}</Link>}
            </li>
          ))}
        </ul>
      )}
      {more && <Link href={more.href} className={`${linkClass} mt-auto pt-2 self-start`}>{more.label}</Link>}
    </div>
  );
}

export default function PlatformHome({ admin }: { admin: boolean }) {
  const [data, setData] = useState<Home | null>(null);
  const [error, setError] = useState('');
  const [filter, setFilter] = useState<StandingFilter>('all');
  const [writing, setWriting] = useState<{ id: string; name: string } | null>(null);
  const { groups } = useMenu();
  const asked = useRef(0);

  const load = useCallback(() => {
    const turn = ++asked.current;
    api.get<Home>('/admin/home')
      .then((res) => { if (turn === asked.current) { setData(res.data); setError(''); } })
      .catch((err) => { if (turn === asked.current) setError(apiError(err, 'No se pudo cargar el inicio.')); });
  }, []);

  useEffect(() => {
    const visible = () => { if (document.visibilityState !== 'hidden') load(); };
    visible();
    refreshMenuPending();
    const timer = window.setInterval(visible, EVERY);
    document.addEventListener('visibilitychange', visible);
    return () => {
      window.clearInterval(timer);
      document.removeEventListener('visibilitychange', visible);
    };
  }, [load]);

  const inMenu = (href: string) => groups.some((entry) => entry.items.some((item) => item.href === href));
  const quick = (
    <nav aria-label="Accesos de la consola" data-card="quick" className="flex flex-wrap gap-2">
      {QUICK.filter((item) => admin || item.href === '/admin/tenants').map(({ label, icon: Icon, href }) => (
        <Link key={href} href={href} className="inline-flex items-center gap-2 px-3.5 py-2 bg-white rounded-xl border border-slate-200 text-sm font-semibold text-brand-ink hover:border-slate-300 hover:bg-slate-50 transition-colors">
          <Icon className="w-4 h-4 text-brand-accent" /> {label} <ChevronRight className="w-3.5 h-3.5 text-slate-500" />
        </Link>
      ))}
    </nav>
  );

  if (!data) {
    return error ? <><LoadError message={error} onRetry={load} />{quick}</> : (
      <div className="min-h-[40vh] flex items-center justify-center gap-3 text-sm text-slate-600" data-platform-home="loading">
        <Loader2 className="w-5 h-5 text-brand-accent animate-spin" /> Cargando el inicio...
      </div>
    );
  }

  const { counts, revenue, currency } = data;
  const figures = [
    { id: 'trial', label: 'En prueba', value: String(counts.trial), note: counts.trial === 1 ? 'negocio que aún no paga' : 'negocios que aún no pagan', href: '/admin/tenants?ver=trial' },
    { id: 'due', label: 'Por cobrar', value: counts.due_amount !== null ? formatMoney(counts.due_amount, currency) : String(counts.due), note: counts.due ? plural(counts.due, 'pago vencido', 'pagos vencidos') : 'Nadie debe', href: admin ? '/admin/cobros?tab=overdue' : '/admin/tenants?ver=owes' },
    { id: 'closing', label: 'Por cerrar', value: counts.closing_amount !== null ? formatMoney(counts.closing_amount, currency) : String(counts.closing), note: `${plural(counts.closing, 'interesado', 'interesados')} en camino`, href: '/admin/funnel' },
    ...(counts.email_margin !== null ? [{ id: 'margin', label: 'Ganancia en correos', value: formatMoney(counts.email_margin, currency), note: 'este mes, sin IGV', href: '/admin/messaging' }] : []),
  ];
  const shown = data.tenants.items[filter];

  return (
    <div className="space-y-5" data-platform-home="ready">
      {error && <LoadError message={error} onRetry={load} />}

      <section data-home-band className={`rounded-3xl bg-brand-menu text-pure grid grid-cols-1 ${revenue ? 'lg:grid-cols-[minmax(0,1fr)_minmax(0,40%)]' : ''}`}>
        <div className="p-5 sm:p-7 min-w-0">
          <p className="text-sm text-pure/80">{dayText(data.now)}</p>
          <h1 className="text-2xl sm:text-3xl font-bold mt-1">Así va tu plataforma</h1>
          <p className="text-base text-pure/90 mt-2" data-headline>{data.headline}</p>
          <div className="flex flex-wrap gap-2.5 mt-5">
            <Link href="/admin/funnel" data-action="new-lead" className={`${bandButton} bg-cta text-cta-on hover:bg-cta-hover`}><UserPlus className="w-4 h-4" /> Nuevo interesado</Link>
            {inMenu(CAMPAIGNS) && <Link href={CAMPAIGNS} data-action="send-campaign" className={`${bandButton} border border-pure/50 text-pure hover:bg-pure/10`}><Megaphone className="w-4 h-4" /> Enviar campaña</Link>}
          </div>
        </div>
        {revenue && (
          <div className="p-5 sm:p-7 min-w-0 border-t lg:border-t-0 lg:border-l border-pure/20" data-revenue>
            <p className="text-sm text-pure/80">Ingreso mensual</p>
            <p className="text-3xl font-bold tabular-nums mt-1" data-revenue-monthly>{formatMoney(revenue.monthly, currency)}</p>
            <p className="text-sm text-pure/80">{plural(revenue.paying, 'negocio paga', 'negocios pagan')} · {formatMoney(revenue.yearly, currency)} al año</p>
            {revenue.others.length > 0 && <p className="text-xs text-pure/80 mt-1">Además: {revenue.others.map((item) => formatMoney(item.amount, item.currency)).join(' y ')} al mes</p>}
            <RevenueChart months={revenue.months} currency={currency} />
          </div>
        )}
      </section>

      <div className={`grid grid-cols-2 gap-3 sm:gap-4 ${figures.length > 3 ? 'lg:grid-cols-4' : 'lg:grid-cols-3'}`}>
        {figures.map((item) => (
          <Link key={item.id} href={item.href} data-summary={item.id} className="bg-white px-4 py-3.5 rounded-2xl border border-slate-200 hover:border-slate-300 hover:bg-slate-50 transition-colors min-w-0">
            <span className="block text-sm text-slate-600">{item.label}</span>
            <span className="block mt-0.5 text-xl sm:text-2xl font-bold text-brand-ink tabular-nums break-words">{item.value}</span>
            <span className="block text-xs text-slate-500 mt-0.5">{item.note}</span>
          </Link>
        ))}
      </div>

      <Panel title="Lo que te espera hoy" card="today" action={data.reviews ? <Link href="/admin/cobros" data-reviews className={linkClass}>{plural(data.reviews, 'comprobante por revisar', 'comprobantes por revisar')}</Link> : undefined}>
        <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
          <Queue id="reply" title="Responder" queue={data.reply} more={inMenu('/admin/inbox') ? { label: 'Ver la bandeja', href: '/admin/inbox' } : null} onWrite={() => undefined} />
          <Queue id="sell" title="Vender" queue={data.sell} more={{ label: 'Ver interesados', href: '/admin/funnel' }} onWrite={() => undefined} />
          <Queue id="recover" title="Cobrar y recuperar" queue={data.recover} more={{ label: 'Ver empresas que necesitan atención', href: '/admin/tenants' }} onWrite={(item) => setWriting({ id: item.id, name: item.title })} />
        </div>
      </Panel>

      <Panel title="De la visita al pago" card="funnel" action={<span className="text-xs text-slate-500">Últimos 30 días</span>}>
        <ol className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-5">
          {data.funnel.map((step) => (
            <li key={step.step} data-funnel-step={step.step} className="min-w-0">
              <span className="block text-sm text-slate-600">{step.label}</span>
              <span className="block text-2xl font-bold text-brand-ink tabular-nums">{step.count.toLocaleString('es-PE')}</span>
              <span className="block h-2 rounded-full bg-slate-100 overflow-hidden mt-2" aria-hidden="true"><span className="block h-full rounded-full bg-[var(--brand-link)]" style={{ width: `${step.percent === null ? (step.count > 0 && step.step === 'visits' ? 100 : 0) : Math.min(100, step.percent)}%` }} /></span>
              <span className="block text-xs text-slate-500 mt-1.5">{step.percent === null ? (step.step === 'visits' ? 'Punto de partida' : 'Sin datos del paso anterior') : `${step.percent}% del paso anterior`}</span>
            </li>
          ))}
        </ol>
      </Panel>

      <Panel title="Tus negocios" card="tenants" action={data.tenants.totals[filter] > data.tenants.limit ? <Link href={filter === 'all' ? '/admin/tenants' : `/admin/tenants?ver=${filter}`} className={linkClass}>Ver todos</Link> : undefined}>
        <div className="flex flex-wrap gap-2 mb-4" role="group" aria-label="Filtrar negocios">
          {STANDING_FILTERS.map((item) => (
            <button key={item.id} type="button" data-tenants-filter={item.id} aria-pressed={filter === item.id} onClick={() => setFilter(item.id)} className={`px-3.5 py-1.5 rounded-lg border text-sm font-semibold transition-colors cursor-pointer ${filter === item.id ? 'bg-brand text-white border-brand' : 'bg-white text-slate-700 border-slate-300 hover:bg-slate-50'}`}>
              {item.label} {data.tenants.totals[item.id]}
            </button>
          ))}
        </div>
        {shown.length === 0 ? <p className="text-sm text-slate-500 py-3">{filter === 'all' ? 'Todavía no hay negocios.' : 'Ningún negocio está así ahora.'}</p> : (
          <ul className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-3">
            {shown.map((tenant) => (
              <li key={tenant.id}>
                <Link href={`/admin/tenants/${tenant.id}`} data-tenant-card={tenant.id} className="h-full flex items-center gap-3 p-3 rounded-2xl border border-slate-200 hover:border-slate-300 hover:bg-slate-50 transition-colors">
                  <Face photo={tenant.photo} className="w-14 h-14" />
                  <span className="flex-1 min-w-0">
                    <span className="block text-sm font-bold text-brand-ink break-words">{tenant.name}</span>
                    <span className="block text-xs text-slate-600">{[tenant.business_type, tenant.plan ? `plan ${tenant.plan}` : 'sin plan'].filter(Boolean).join(', ')}{admin && tenant.monthly !== null && Number(tenant.monthly) > 0 && <> · <span className="whitespace-nowrap">{formatMoney(tenant.monthly, tenant.currency)}</span></>}</span>
                    <span className={`inline-block mt-1 px-2 py-0.5 rounded-md text-xs font-semibold ${STANDING_TONE[tenant.tone]}`}>{tenant.reason}</span>
                  </span>
                </Link>
              </li>
            ))}
          </ul>
        )}
      </Panel>

      {quick}
      <WriteOwnerDrawer tenant={writing} onClose={() => setWriting(null)} />
    </div>
  );
}
