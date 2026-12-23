'use client';

import { useEffect, useState } from 'react';
import { MessageSquareHeart } from 'lucide-react';
import { api } from '@/lib/axios';
import LoadFailed from '@/app/components/common/LoadFailed';

import type { EncuestasSchemas } from '@/types/panel';
type PendingSurvey = EncuestasSchemas['PortalPendingSurvey'];

export default function PortalSurveys() {
  const [items, setItems] = useState<PendingSurvey[]>([]);

  const [failed, setFailed] = useState(false);
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    api.get<{ surveys: PendingSurvey[] }>('/portal/surveys')
      .then((res) => { setItems(res.data.surveys ?? []); setFailed(false); })
      .catch((err) => setFailed(![403, 404].includes(err?.response?.status)));
  }, [attempt]);

  if (failed) return <LoadFailed what="tus encuestas por responder" onRetry={() => { setFailed(false); setAttempt((n) => n + 1); }} />;

  if (items.length === 0) return null;

  return (
    <section className="bg-white rounded-3xl border border-slate-200/80 shadow-xs p-5 space-y-3" data-portal-surveys>
      <h2 className="flex items-center gap-2 text-sm font-bold text-brand-ink"><MessageSquareHeart className="w-4 h-4 text-brand-accent" /> ¿Cómo te fue?</h2>
      <ul className="space-y-2">
        {items.map((item) => (
          <li key={item.url} className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 text-sm">
            <span className="text-slate-600">{[item.service, item.professional ? `con ${item.professional}` : null].filter(Boolean).join(' ') || 'Tu última atención'}</span>
            <a href={item.url} className="inline-flex justify-center px-4 py-2 text-xs font-bold bg-brand text-white rounded-xl hover:bg-brand-hover">Responder la encuesta</a>
          </li>
        ))}
      </ul>
    </section>
  );
}
