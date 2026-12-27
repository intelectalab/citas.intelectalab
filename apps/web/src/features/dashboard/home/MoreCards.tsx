'use client';

import { useEffect, useState } from 'react';
import Link from 'next/link';
import { api } from '@/lib/axios';
import { useAuth } from '@/hooks/useAuth';
import { useVocabulary } from '@/hooks/useVocabulary';
import Select from '@/app/components/common/Select';
import { CustomerLink } from '@/app/components/common/PersonLink';
import { formatDateTime, statusStyle } from '@/features/appointments/appointments';
import { formatMoney } from '@/lib/currency';
import MarketplaceHomeCard from '@/features/marketplace/panel/MarketplaceHomeCard';
import type { ConfiguracionSchemas } from '@/types/panel';
import RevenueCard from '../RevenueCard';
import { AssistantCard, LowStockCard, MarketingCard } from '../SideCards';
import { linkClass, Panel, plural } from './shared';

type DashboardData = ConfiguracionSchemas['DashboardData'];

const EVERY = 60000;
const PERIODS = [7, 30, 90];

const activityText = (event: DashboardData['activity'][number]) => {
  if (event.from === null) return event.by_customer ? 'reservó desde el portal' : 'tiene una cita nueva';
  if (event.from === event.to) return 'cambió de fecha';
  return `pasó a ${event.to_name.toLowerCase()}`;
};

export default function MoreCards({ view, numbersHere }: { view: 'today' | 'grow' | 'progress'; numbersHere: boolean }) {
  const { can } = useAuth();
  const vocab = useVocabulary();
  const [days, setDays] = useState(30);
  const [data, setData] = useState<DashboardData | null>(null);

  useEffect(() => {
    let alive = true;
    const load = () => {
      if (document.visibilityState === 'hidden') return;
      api.get<DashboardData>('/dashboard', { params: { days } }).then((res) => { if (alive) setData(res.data); }).catch(() => undefined);
    };
    load();
    const timer = window.setInterval(load, EVERY);
    return () => {
      alive = false;
      window.clearInterval(timer);
    };
  }, [days]);

  if (!data?.month) return null;

  const own = data.scope === 'own';
  const month = data.month;
  const money = (value: number) => formatMoney(value, null, 0);
  const metrics = [
    { key: 'attendance', label: 'Asistencia', value: month.attendance === null ? '—' : `${month.attendance}%`, detail: `${month.no_show} no asistieron, ${month.cancelled} cancelaron` },
    { key: 'new-customers', label: `${vocab.clients} ${vocab.pick('client', 'nuevos', 'nuevas')} este mes`, value: String(month.new_customers), detail: `${month.new_customers_before} el mes pasado` },
    { key: 'value', label: own ? 'Tu producción' : 'Cobrado', value: month.value === null ? '—' : money(month.value), detail: plural(month.attended, 'cita atendida', 'citas atendidas') },
  ];
  const others = month.other_currencies ?? [];

  return (
    <div className="space-y-5 empty:hidden" data-more-cards={view}>
      {numbersHere && (
        <Panel
          title={own ? `Tus últimos ${days} días` : `Últimos ${days} días`}
          card="month"
          action={(
            <span className="flex flex-wrap items-center gap-3" data-home-period>
              <Select variant="chip" ariaLabel="Periodo del resumen" clearable={false} value={days} onChange={(e) => setDays(Number(e.target.value))} options={PERIODS.map((value) => ({ value, label: `${value} días` }))} />
              {can('attention.view') && <Link href="/attention-times" className={linkClass}>Tiempos de atención</Link>}
            </span>
          )}
        >
          <dl className="grid grid-cols-1 sm:grid-cols-3 gap-4 sm:gap-6">
            {metrics.map((metric) => (
              <div key={metric.key} data-metric={metric.key}>
                <dt className="text-sm text-slate-600">{metric.label}</dt>
                <dd className="text-2xl font-bold text-brand-ink">{metric.value}</dd>
                <dd className="text-xs text-slate-600">{metric.detail}</dd>
              </div>
            ))}
          </dl>
          {others.length > 0 && (
            <p className="text-xs text-slate-600 mt-3" data-other-currencies>
              Además: {others.map((item) => `${formatMoney(item.amount, item.code)}${item.equivalent !== null ? ` (≈ ${money(item.equivalent)})` : ''}`).join(', ')}
            </p>
          )}
          <p className="text-xs text-slate-600 mt-4 pt-3 border-t border-slate-100" data-top-services>
            <strong className="text-brand-ink">Lo más pedido:</strong> {month.top_services.length > 0 ? month.top_services.map((service) => `${service.name} (${service.count})`).join(', ') : 'aún no hay citas'}.{' '}
            {own ? 'Tu producción suma el precio de las citas atendidas; no es lo cobrado.' : month.value !== null ? 'Cobrado suma los pagos recibidos en ese periodo.' : ''}
          </p>
          {own && can('reports.own') && <Link href="/reports" data-link="my-numbers" className={`${linkClass} inline-block mt-2`}>Ver mis números</Link>}
        </Panel>
      )}

      {numbersHere && data.revenue && <RevenueCard days={data.revenue} ticket={month.ticket ?? null} sales={month.sales ?? null} canReports={can('reports.view')} />}

      {view === 'today' && can('agenda.view') && data.activity.length > 0 && (
        <Panel title="Actividad reciente" card="activity" action={<Link href="/appointments" className={linkClass}>Ver citas</Link>}>
          <ul className="grid grid-cols-1 lg:grid-cols-2 gap-x-6 divide-y divide-slate-100 lg:divide-y-0">
            {data.activity.map((event, index) => (
              <li key={`${event.at}-${index}`} className="py-2 flex items-start gap-3 min-w-0" data-activity={event.to}>
                <span className={`w-2 h-2 rounded-full mt-1.5 shrink-0 ${statusStyle(event.to).dot}`} aria-hidden="true" />
                <span className="min-w-0 text-sm text-slate-700">
                  <CustomerLink id={event.customer_id} className="font-semibold">{event.who ?? vocab.client}</CustomerLink> {activityText(event)}
                  <span className="block text-xs text-slate-600">{[formatDateTime(event.at), event.service, event.by_customer ? 'desde el portal' : event.by].filter(Boolean).join(', ')}</span>
                </span>
              </li>
            ))}
          </ul>
        </Panel>
      )}

      {view === 'today' && (data.low_stock?.length ?? 0) > 0 && <LowStockCard items={data.low_stock!} />}

      {view === 'grow' && (
        <div className="grid grid-cols-1 lg:grid-cols-2 gap-5 items-start empty:hidden">
          {data.marketing && <MarketingCard data={data.marketing} />}
          {data.assistant && <AssistantCard data={data.assistant} />}
          <MarketplaceHomeCard />
        </div>
      )}
    </div>
  );
}
