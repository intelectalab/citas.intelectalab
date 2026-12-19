'use client';

import { useEffect, useState } from 'react';
import { ErrorAlert } from '@/app/components/common/Alert';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import { momentOf } from '@/features/sales/sales';
import type { AccesosSchemas } from '@/types/panel';
import type { AuditRow } from '../audit';

const STEP = 20;

export default function AuditRepeatedList({ id, count }: { id: string; count: number }) {
  const [rows, setRows] = useState<AuditRow[] | null>(null);
  const [shown, setShown] = useState(STEP);
  const [error, setError] = useState('');

  useEffect(() => {
    let alive = true;
    api.get<AccesosSchemas['PlatformAudit']>('/admin/audit', { params: { group: id } })
      .then((res) => { if (alive) setRows(res.data.events); })
      .catch((err) => { if (alive) setError(apiError(err, 'No se pudieron cargar los accesos.')); });
    return () => { alive = false; };
  }, [id]);

  return (
    <section className="space-y-2" data-audit-repeated>
      <h3 className="text-sm font-bold text-brand-ink">Accesos del día ({rows?.length ?? count})</h3>
      <p className="text-xs text-slate-500">Se juntan en una sola fila de la bitácora, pero cada uno sigue guardado con su código.</p>
      <ErrorAlert message={error} />
      {!rows && !error && <p className="text-sm text-slate-500">Cargando…</p>}
      {rows && (
        <ul className="space-y-2">
          {rows.slice(0, shown).map((row) => (
            <li key={row.id} className="p-3 rounded-xl bg-slate-50 border border-slate-200">
              <span className="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-500">
                <span className="font-mono font-bold text-brand-ink">{row.code}</span>
                <span>{momentOf(row.at)}</span>
              </span>
              <span className="block mt-1 text-sm font-semibold text-slate-800 break-all">{row.entity_label ?? '—'}</span>
              {row.changes.filter((change) => change.field !== 'Lugar').map((change) => (
                <span key={change.field} className="block text-xs text-slate-500 break-words">{change.field}: {change.to}</span>
              ))}
              {(row.device || row.ip) && <span className="block text-xs text-slate-500">{[row.device, row.ip].filter(Boolean).join(' · ')}</span>}
            </li>
          ))}
        </ul>
      )}
      {rows && rows.length > shown && (
        <button type="button" data-audit-more onClick={() => setShown(shown + STEP)} className="w-full py-2 text-sm font-bold text-brand-accent border border-slate-200 rounded-xl hover:bg-slate-50 transition-colors">
          Ver más ({rows.length - shown})
        </button>
      )}
    </section>
  );
}
