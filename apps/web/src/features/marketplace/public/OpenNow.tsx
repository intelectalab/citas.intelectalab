'use client';

import { useEffect, useState } from 'react';
import { Clock } from 'lucide-react';
import { openState, type DayHours } from './market';

export default function OpenNow({ hours, initial }: { hours: Record<string, DayHours>; initial: { open: boolean; text: string } | null }) {
  const [state, setState] = useState(initial);

  useEffect(() => {
    const update = () => setState(openState(hours));
    update();
    const timer = window.setInterval(update, 60000);
    return () => window.clearInterval(timer);
  }, [hours]);

  if (!state) return null;

  return (
    <span className={`inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-bold ${state.open ? 'bg-emerald-50 text-emerald-800' : 'bg-slate-100 text-slate-700'}`} data-open-now={state.open ? 'open' : 'closed'}>
      <Clock size={13} /> {state.text}
    </span>
  );
}
