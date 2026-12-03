'use client';

import { deadlineText, type CancelTimeline } from '../cancelTimeline';

interface CancelTimelineBoxProps {
  timeline: CancelTimeline;
  highlight?: boolean;
}

const lower = (text: string) => text.charAt(0).toLowerCase() + text.slice(1);

export default function CancelTimelineBox({ timeline, highlight = false }: CancelTimelineBoxProps) {
  const row = (active: boolean) => `rounded-lg px-3 py-2 ${highlight && active ? 'bg-brand-soft/25 ring-1 ring-brand-accent/40' : ''}`;

  return (
    <div data-cancel-timeline className="text-xs text-slate-700 bg-slate-50 border border-slate-200/70 rounded-xl px-2 py-2 space-y-1">
      <p className="px-3 pt-1 font-bold text-slate-700">Si necesitas cancelar</p>
      <ul className="space-y-0.5">
        {timeline.steps.map((step) => (
          <li key={step.key} data-step={step.key} className={row(timeline.current === step.key)}>
            <span className="font-bold text-brand-ink">Hasta el {deadlineText(step.until).replace(/^./, (c) => c.toLowerCase())}:</span> {lower(step.text)}
          </li>
        ))}
        <li data-step="after" className={row(timeline.current === 'after')}>
          {timeline.steps.length > 0 && <span className="font-bold text-brand-ink">Después: </span>}
          {timeline.steps.length > 0 ? lower(timeline.after) : timeline.after}
        </li>
      </ul>
      <div data-if-missed className="px-3 pb-1 pt-1 space-y-0.5">
        {timeline.ifMissed.length > 0 ? (
          <>
            <p className="font-bold text-amber-800">Si no vienes y no cancelaste a tiempo:</p>
            <ul className="list-disc pl-4 text-amber-800 space-y-0.5">
              {timeline.ifMissed.map((text) => <li key={text}>{text}</li>)}
            </ul>
          </>
        ) : (
          <p className="text-slate-600">Si no puedes venir, avisa a la sede para que liberen el horario: no se cobra nada.</p>
        )}
      </div>
    </div>
  );
}
