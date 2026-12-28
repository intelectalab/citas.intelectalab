'use client';

import { useState } from 'react';
import type { BuilderMetric, BuilderResult, GroupKey } from '../builder';
import { axisLabel, chartHelp, formatMetric, highest } from '../builder';
import { ListBars, niceMax } from './ReportParts';

interface BuilderChartProps {
  points: BuilderResult['chart'];
  group: GroupKey;
  time: boolean;
  metric: Pick<BuilderMetric, 'label' | 'type'>;
  currency?: string;
}

export function BuilderChart({ points, group, time, metric, currency }: BuilderChartProps) {
  const [picked, setPicked] = useState('');
  const format = (value: string | null) => formatMetric(metric, value, currency);
  const values = points.map((point) => Number(point.value ?? 0));
  const top = highest(points);

  if (!values.some((value) => value !== 0)) return <p className="px-5 sm:px-6 pb-6 text-sm text-slate-500" data-chart-empty>No hay datos con estos filtros.</p>;

  if (!time) {
    return (
      <div data-chart="builder-list">
        <ListBars items={points.map((point) => ({ key: point.key, label: point.label, value: Number(point.value ?? 0) }))} format={(value) => format(String(value))} empty="No hay datos con estos filtros." />
        {top && <p className="px-6 pb-5 -mt-2 text-xs text-slate-500" data-chart-top>Lo más alto: {format(top.value)}, {top.label}</p>}
      </div>
    );
  }

  const peak = Math.max(0, ...values);
  const lowest = Math.min(0, ...values);
  const high = peak > 0 ? niceMax(peak) : 0;
  const low = lowest < 0 ? -niceMax(-lowest) : 0;
  const span = high - low;
  const whole = metric.type === 'count' && high < 4;
  const ticks = low < 0 ? [high, 0, low] : whole ? [high, 0] : [high, high / 2, 0];
  const even = values.every((value) => value === values[0]);
  const labelEvery = Math.max(1, Math.ceil(points.length / 6));
  const gap = points.length > 100 ? 'gap-0' : points.length > 40 ? 'gap-px' : 'gap-1';
  const chosen = points.find((point) => point.key === picked);

  return (
    <div className="px-5 sm:px-6 pb-5" data-chart="builder-bars">
      <p className="mb-4 text-xs text-slate-500" data-chart-help>{chartHelp(group, metric.label)}</p>
      <div className="flex">
        <div className="relative w-16 shrink-0 h-44 text-xs text-slate-500 tabular-nums" aria-hidden="true">
          {[...new Set(ticks)].map((tick) => (
            <span key={tick} data-chart-tick className="absolute right-2 -translate-y-1/2 whitespace-nowrap" style={{ top: `${((high - tick) / span) * 100}%` }}>{formatMetric(metric, String(tick), currency, tick === 0 || Math.abs(tick) >= 10)}</span>
          ))}
        </div>
        <div className="relative flex-1 min-w-0 h-44">
          {[...new Set(ticks)].map((tick) => (
            <span key={tick} className={`absolute inset-x-0 border-t ${tick === 0 ? 'border-slate-300' : 'border-dashed border-slate-200'}`} style={{ top: `${((high - tick) / span) * 100}%` }} />
          ))}
          <div className={`relative flex ${gap} h-full`}>
            {points.map((point, index) => {
              const value = values[index];
              const height = (Math.abs(value) / span) * 100;
              const bottom = ((Math.min(0, value) - low) / span) * 100;
              return (
                <button key={point.key} type="button" data-chart-bar={point.key} aria-pressed={picked === point.key} aria-label={`${point.label}: ${format(point.value)}`} title={`${point.label}: ${format(point.value)}`} onClick={() => setPicked(picked === point.key ? '' : point.key)} className="group relative flex-1 min-w-0 h-full cursor-pointer">
                  {value !== 0 && (
                    <span className={`absolute inset-x-0 mx-auto max-w-10 rounded-t-md transition-opacity ${chosen && picked !== point.key ? 'opacity-40' : 'group-hover:opacity-80'} ${value < 0 ? 'bg-rose-600' : 'bg-[var(--brand-link)]'}`} style={{ height: `${Math.max(1, height)}%`, bottom: `${bottom}%` }} />
                  )}
                </button>
              );
            })}
          </div>
        </div>
      </div>
      <div className={`flex ${gap} mt-1.5 ml-16`} aria-hidden="true">
        {points.map((point, index) => (
          <span key={point.key} className="flex-1 min-w-0 flex justify-center text-xs text-slate-500 whitespace-nowrap overflow-visible">{index % labelEvery === 0 ? axisLabel(group, point.key) : ''}</span>
        ))}
      </div>
      <p className="mt-3 text-sm font-semibold text-slate-700" data-chart-top aria-live="polite">
        {chosen ? `${chosen.label}: ${format(chosen.value)}` : even ? `Todas las barras son iguales: ${format(points[0].value)}` : top ? `Lo más alto: ${format(top.value)}, ${top.label}` : ''}
      </p>
      {lowest < 0 && <p className="mt-0.5 text-xs text-slate-500">En rojo: se devolvió más de lo que se cobró.</p>}
    </div>
  );
}
