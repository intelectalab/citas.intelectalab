'use client';

import { useState } from 'react';
import PlatformReports from '@/features/platform/components/PlatformReports';
import ConsoleReportBuilder from './ConsoleReportBuilder';

const VIEWS = [{ id: 'resumen', label: 'Resumen' }, { id: 'armar', label: 'Arma tu reporte' }] as const;

export default function ConsoleReports({ initialTab }: { initialTab?: string }) {
  const [view, setView] = useState<(typeof VIEWS)[number]['id']>(initialTab === 'armar' ? 'armar' : 'resumen');

  return (
    <div className="space-y-5">
      <div className="flex w-full sm:w-fit gap-1 p-1 rounded-2xl bg-slate-200/70" role="group" aria-label="Vistas de reportes">
        {VIEWS.map((item) => (
          <button key={item.id} type="button" data-reports-view={item.id} aria-pressed={view === item.id} onClick={() => setView(item.id)} className={`flex-1 sm:flex-none px-4 py-2 rounded-lg text-sm font-semibold whitespace-nowrap transition-colors cursor-pointer ${view === item.id ? 'bg-brand text-pure' : 'text-slate-700 hover:text-brand-ink'}`}>{item.label}</button>
        ))}
      </div>
      {view === 'armar' ? <ConsoleReportBuilder /> : <PlatformReports initialTab={initialTab} />}
    </div>
  );
}
