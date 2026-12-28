'use client';

import { HeartPulse } from 'lucide-react';
import { STANDING_TONE, type Standing } from '../standing';

export default function StandingCard({ standing, className }: { standing: Standing; className: string }) {
  const health = Math.max(0, 100 - standing.score);
  const tone = health > 80 ? 'bg-emerald-600' : health > 50 ? 'bg-amber-500' : 'bg-rose-600';
  const reasons = standing.signals.length > 0 ? standing.signals.map((signal) => signal.label) : [standing.reason];

  return (
    <section className={className} data-tenant-health={standing.tone}>
      <div className="flex flex-wrap items-center justify-between gap-2 mb-3">
        <h2 className="flex items-center gap-2 text-base font-bold text-brand-ink"><HeartPulse size={16} /> Salud <span className={`px-2 py-0.5 rounded-md text-xs font-semibold ${STANDING_TONE[standing.tone]}`}>{standing.reason}</span></h2>
        {standing.tone !== 'muted' && <span className="text-lg font-bold text-brand-ink tabular-nums">{health} de 100</span>}
      </div>
      {standing.tone !== 'muted' && <div className="h-2.5 rounded-full bg-slate-100 overflow-hidden" role="img" aria-label={`Salud: ${health} de 100`}><span className={`block h-full rounded-full ${tone}`} style={{ width: `${health}%` }} /></div>}
      <ul className="mt-3 space-y-1 text-sm text-slate-700" data-tenant-signals>
        {reasons.map((reason) => <li key={reason}>{reason}</li>)}
      </ul>
    </section>
  );
}
