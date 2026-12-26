'use client';

import { useCallback, useEffect, useRef, useState } from 'react';
import Link from 'next/link';
import { ListTree } from 'lucide-react';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { ErrorAlert } from '@/app/components/common/Alert';
import { api } from '@/lib/axios';
import { formatMoney } from '@/lib/currency';
import { useAuth } from '@/hooks/useAuth';
import { apiError } from '@/features/appointments/appointments';
import { momentOf } from '@/features/sales/sales';
import { toBody, type BuilderOptions, type BuilderQuery, type MetricKey, type ReportDetailRow, type ReportRows } from '../builder';

const KIND_OF: Record<MetricKey, ReportRows['kind']> = {
  sales: 'payment', ticket: 'payment', commission: 'commission',
  completed: 'appointment', no_show: 'appointment', no_show_rate: 'appointment', customers: 'appointment', new_customers: 'appointment',
};

const WORDS: Record<ReportRows['kind'], [string, string]> = {
  appointment: ['cita', 'citas'],
  payment: ['cobro o devolución', 'cobros y devoluciones'],
  commission: ['comisión', 'comisiones'],
};

interface BuilderDetailProps {
  row: { key: string; label: string };
  query: BuilderQuery;
  options: BuilderOptions;
  currency?: string;
  onClose: () => void;
}

export function BuilderDetail({ row, query, options, currency, onClose }: BuilderDetailProps) {
  const { can, hasModule } = useAuth();
  const choices = options.metrics.filter((metric) => query.metrics.includes(metric.key));
  const [metric, setMetric] = useState<MetricKey>(query.metric);
  const [data, setData] = useState<ReportRows | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const turn = useRef(0);

  const load = useCallback((key: MetricKey, cursor: string | null) => {
    const mine = ++turn.current;
    api.post<ReportRows>('/reports/query/rows', { query: { ...toBody(query), metrics: [key], metric: key, sort: null, page: 1, compare: false }, key: row.key, cursor })
      .then((res) => {
        if (mine !== turn.current) return;
        setData((before) => (cursor && before ? { ...res.data, summary: before.summary, items: [...before.items, ...res.data.items] } : res.data));
        setError('');
      })
      .catch((err) => { if (mine === turn.current) setError(apiError(err, 'No se pudo abrir el detalle.')); })
      .finally(() => { if (mine === turn.current) setLoading(false); });
  }, [query, row.key]);

  useEffect(() => {
    load(query.metric, null);
    return () => { turn.current += 1; };
  }, [load, query.metric]);

  const choose = (key: MetricKey) => {
    setMetric(key);
    setData(null);
    setLoading(true);
    load(key, null);
  };

  const more = () => {
    setLoading(true);
    load(metric, data?.next_cursor ?? null);
  };

  const canOpen = (item: ReportDetailRow) => item.href && (item.type === 'appointment' ? can('appointments.view') : can('sales.view') && hasModule('pos'));
  const words = WORDS[data?.kind ?? KIND_OF[metric]];

  return (
    <FormDrawer isOpen onClose={onClose} title={row.label} subtitle="Lo que forma esta fila, de lo más reciente a lo más antiguo" icon={<ListTree size={18} />} allowWhenReadOnly>
      <div className="space-y-4" data-report-detail>
        {choices.length > 1 && (
          <div className="flex flex-wrap gap-1.5" role="radiogroup" aria-label="Qué cifra ver">
            {choices.map((item) => (
              <button key={item.key} type="button" role="radio" aria-checked={metric === item.key} data-detail-metric={item.key} onClick={() => choose(item.key)}
                className={`rounded-lg border px-2.5 py-1.5 text-xs font-semibold transition-colors ${metric === item.key ? 'border-brand bg-brand text-white' : 'border-slate-200 text-slate-600 hover:bg-slate-50'}`}>
                {item.label}
              </button>
            ))}
          </div>
        )}
        <ErrorAlert message={error} />
        {data?.summary && (
          <p className="text-sm font-semibold text-slate-700" data-detail-summary>
            {data.summary.count.toLocaleString('es-PE')} {data.summary.count === 1 ? words[0] : words[1]}
            {data.summary.amount !== null ? ` · ${formatMoney(data.summary.amount, currency)}` : ''}
          </p>
        )}
        {metric === 'ticket' && <p className="text-xs text-slate-500">El ticket promedio sale de lo vendido entre las ventas cobradas. Aquí ves los cobros del periodo.</p>}
        {data && data.items.length === 0 && <p className="text-sm text-slate-500">No hay {words[1]} en esta fila.</p>}
        <ul className="divide-y divide-slate-100">
          {(data?.items ?? []).map((item) => (
            <li key={item.id} className="py-3 flex items-start justify-between gap-3 text-sm" data-detail-row={item.type}>
              <div className="min-w-0">
                <p className="font-semibold text-slate-800">{item.customer ?? item.concept ?? 'Venta'}</p>
                <p className="text-xs text-slate-500 mt-0.5">{[momentOf(item.at), item.customer ? item.concept : null, item.professional, item.branch, item.channel].filter(Boolean).join(' · ')}</p>
                {canOpen(item) && (
                  <Link href={item.href as string} data-detail-link className="inline-block mt-1 text-xs font-bold text-brand-accent hover:text-brand-ink">
                    {item.type === 'appointment' ? 'Ver la cita' : 'Ver la venta'} {item.code}
                  </Link>
                )}
              </div>
              <div className="text-right shrink-0">
                {item.amount !== null && <p className={`font-semibold tabular-nums ${Number(item.amount) < 0 ? 'text-rose-700' : 'text-slate-800'}`}>{formatMoney(item.amount, currency)}</p>}
                <p className="text-xs text-slate-500">{item.amount !== null && Number(item.amount) < 0 && item.type === 'payment' ? 'Devolución' : item.status_label ?? item.method}</p>
              </div>
            </li>
          ))}
        </ul>
        {loading && <p className="text-sm text-slate-500">Cargando...</p>}
        {!loading && data?.next_cursor && (
          <button type="button" data-detail-more onClick={more} className="px-4 py-2.5 text-sm font-semibold text-slate-600 border border-slate-200 rounded-xl hover:bg-slate-50">Ver más</button>
        )}
      </div>
    </FormDrawer>
  );
}
