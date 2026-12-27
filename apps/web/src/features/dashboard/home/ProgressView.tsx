'use client';

import { useState } from 'react';
import Link from 'next/link';
import { formatMoney } from '@/lib/currency';
import { formatDate } from '@/features/appointments/appointments';
import GoalDrawer from './GoalDrawer';
import { linkClass, outlineClass, Panel, type HomeGrowth } from './shared';

const RING = 52;
const LENGTH = 2 * Math.PI * RING;
const DAYS = ['Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb'];
const WEEK = [1, 2, 3, 4, 5, 6, 0];
const SHADES = ['bg-cyan-50 text-cyan-950', 'bg-cyan-100 text-cyan-950', 'bg-cyan-200 text-cyan-950', 'bg-cyan-300 text-cyan-950', 'bg-cyan-800 text-pure'];

const shade = (percent: number) => SHADES[Math.min(SHADES.length - 1, Math.floor(percent / 20))];

function Goal({ goal, currency, onSaved }: { goal: NonNullable<HomeGrowth['goal']>; currency: string; onSaved: () => void }) {
  const [editing, setEditing] = useState(false);
  const sold = Number(goal.sold);
  const amount = Number(goal.amount ?? 0);
  const percent = amount > 0 ? Math.max(0, Math.round((sold * 100) / amount)) : 0;
  const missing = amount - sold;

  return (
    <Panel title="Meta del mes" card="goal" action={goal.can_edit && goal.amount !== null ? <button type="button" data-edit-goal onClick={() => setEditing(true)} className={linkClass}>Cambiar la meta</button> : undefined}>
      {goal.amount === null ? (
        <div className="space-y-3">
          <p className="text-2xl font-bold text-brand-ink tabular-nums">{formatMoney(sold, currency)}</p>
          <p className="text-sm text-slate-600">Es lo que cobraste este mes. {goal.can_edit ? 'Ponte una meta para saber cuánto te falta.' : 'Aún no hay una meta del mes.'}</p>
          {goal.can_edit && <button type="button" data-edit-goal onClick={() => setEditing(true)} className={outlineClass}>Poner una meta</button>}
        </div>
      ) : (
        <div className="flex flex-wrap items-center gap-5">
          <div className="relative w-32 h-32 shrink-0">
            <svg viewBox="0 0 120 120" className="w-full h-full -rotate-90" role="img" aria-label={`Vas en ${percent}% de tu meta`}>
              <circle cx="60" cy="60" r={RING} fill="none" strokeWidth="11" className="stroke-slate-100" />
              {percent > 0 && <circle cx="60" cy="60" r={RING} fill="none" strokeWidth="11" strokeLinecap="round" strokeDasharray={`${(LENGTH * Math.min(100, percent)) / 100} ${LENGTH}`} className="stroke-status-success" />}
            </svg>
            <span className="absolute inset-0 flex items-center justify-center text-2xl font-bold text-brand-ink" data-goal-percent>{percent}%</span>
          </div>
          <div className="min-w-0">
            <p className="text-2xl font-bold text-brand-ink tabular-nums">{formatMoney(sold, currency)}</p>
            <p className="text-sm text-slate-600">de {formatMoney(amount, currency)}</p>
            <p className="text-sm font-semibold text-brand-ink mt-2">{missing > 0 ? `Te faltan ${formatMoney(missing, currency)}` : '¡Llegaste a tu meta!'}</p>
          </div>
        </div>
      )}
      {editing && <GoalDrawer goal={goal} currency={currency} onClose={() => setEditing(false)} onSaved={() => { setEditing(false); onSaved(); }} />}
    </Panel>
  );
}

function Week({ days, currency }: { days: NonNullable<HomeGrowth['week']>; currency: string }) {
  const amounts = days.map((item) => Number(item.amount));
  const top = Math.max(1, ...amounts);
  const total = amounts.reduce((sum, value) => sum + value, 0);

  return (
    <Panel title="Últimos 7 días" card="week" action={<span className="text-sm text-slate-600">Total <strong className="text-brand-ink tabular-nums">{formatMoney(total, currency)}</strong></span>}>
      <ul className="grid grid-cols-7 gap-1.5 sm:gap-3">
        {days.map((item, index) => {
          const today = index === days.length - 1;
          return (
            <li key={item.day} data-day={item.day} title={`${formatDate(item.day, { weekday: 'long', day: 'numeric', month: 'long' })}: ${formatMoney(item.amount, currency)}`} className="flex flex-col items-center min-w-0">
              <div className="h-40 w-full flex flex-col items-center justify-end">
                <span className="text-xs font-semibold text-brand-ink tabular-nums mb-1">{Math.round(amounts[index]).toLocaleString('es-PE')}</span>
                <span className={`block w-full max-w-10 rounded-t ${today ? 'bg-cta' : 'bg-slate-400'}`} style={{ height: `${Math.max(amounts[index] > 0 ? 3 : 1, (Math.max(0, amounts[index]) * 80) / top)}%` }} />
              </div>
              <span className={`text-xs mt-1.5 ${today ? 'font-bold text-brand-ink' : 'text-slate-600'}`}>{today ? 'Hoy' : formatDate(item.day, { weekday: 'short' }).replace('.', '')}</span>
            </li>
          );
        })}
      </ul>
    </Panel>
  );
}

function Heat({ cells }: { cells: NonNullable<HomeGrowth['heat']> }) {
  const slots = [...new Set(cells.map((cell) => cell.slot))].sort((a, b) => parseInt(a, 10) - parseInt(b, 10));
  const days = WEEK.filter((day) => cells.some((cell) => cell.weekday === day && cell.percent !== null));

  return (
    <Panel title="Cuándo te llenas" card="heat">
      {cells.length === 0 ? (
        <p className="text-sm text-slate-600" data-heat-empty>Aún no hay suficientes citas. Con 20 o más verás qué días y horas se llenan.</p>
      ) : (
        <>
          <div className="overflow-x-auto" tabIndex={0} role="region" aria-label="Ocupación por día y hora">
            <table className="w-full min-w-[420px] border-separate border-spacing-0.5 text-xs">
              <thead>
                <tr>
                  <th scope="col" className="sr-only">Día</th>
                  {slots.map((slot) => <th key={slot} scope="col" className="font-semibold text-slate-600 pb-1 whitespace-nowrap">{slot}</th>)}
                </tr>
              </thead>
              <tbody>
                {days.map((day) => (
                  <tr key={day}>
                    <th scope="row" className="font-semibold text-slate-600 text-left pr-2">{DAYS[day]}</th>
                    {slots.map((slot) => {
                      const percent = cells.find((cell) => cell.weekday === day && cell.slot === slot)?.percent ?? null;
                      if (percent === null) return <td key={slot} className="rounded bg-slate-50 text-center text-slate-500 py-2" title="Sin horario de atención">–</td>;
                      return (
                        <td key={slot} data-heat={percent} title={`${DAYS[day]}, ${slot}: ${percent}% ocupado`} className={`rounded text-center py-2 font-semibold tabular-nums ${shade(percent)}`}>
                          {percent}%
                        </td>
                      );
                    })}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <p className="text-xs text-slate-600 mt-3">Más oscuro, más lleno. En las horas claras puedes poner un <Link href="/off-peak" className="font-semibold text-brand-accent hover:text-brand-ink">precio en horas vacías</Link>.</p>
        </>
      )}
    </Panel>
  );
}

export default function ProgressView({ data, onChanged }: { data: HomeGrowth; onChanged: () => void }) {
  return (
    <div className="grid grid-cols-1 lg:grid-cols-3 gap-5 items-start">
      {data.goal && <Goal goal={data.goal} currency={data.currency} onSaved={onChanged} />}
      {data.week && <div className="lg:col-span-2 min-w-0"><Week days={data.week} currency={data.currency} /></div>}
      {data.heat && <div className={`${data.wallet ? 'lg:col-span-2' : 'lg:col-span-3'} min-w-0`}><Heat cells={data.heat} /></div>}
      {data.wallet && (
        <Panel title="Saldo para correos" card="wallet">
          <p className="text-2xl font-bold text-brand-ink tabular-nums">{formatMoney(data.wallet.available, data.wallet.currency)}</p>
          {data.wallet.emails !== null && <p className="text-sm text-slate-600">Alcanza para {data.wallet.emails.toLocaleString('es-PE')} {data.wallet.emails === 1 ? 'correo' : 'correos'}.</p>}
          <p className="text-xs text-slate-600 mt-2">WhatsApp no sale de este saldo: Meta te lo cobra aparte.</p>
          <Link href="/wallet" className={`${outlineClass} mt-3`}>{data.wallet.can_topup ? 'Recargar' : 'Ver el saldo'}</Link>
        </Panel>
      )}
    </div>
  );
}
