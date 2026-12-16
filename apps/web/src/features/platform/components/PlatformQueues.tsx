'use client';

import { useCallback, useEffect, useState } from 'react';
import { Layers3, Loader2, RotateCcw, Trash2 } from 'lucide-react';
import { api } from '@/lib/axios';
import Badge from '@/app/components/common/Badge';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { DataTable, type Column } from '@/app/components/ui/table/DataTable';
import { apiError } from '@/features/appointments/appointments';
import { momentOf } from '@/features/sales/sales';
import type { PanelSchemas } from '@/types/panel';

type Overview = PanelSchemas['QueueOverview'];
type FailedJob = PanelSchemas['FailedJob'];
type ActionResult = PanelSchemas['QueueActionResult'];

const card = 'bg-white rounded-2xl border border-slate-200 shadow-sm p-4';

export default function PlatformQueues() {
  const [data, setData] = useState<Overview | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState('');
  const [discard, setDiscard] = useState<FailedJob | null>(null);
  const [search, setSearch] = useState('');

  const load = useCallback(() => {
    setLoading(true);
    api.get<Overview>('/admin/queues')
      .then((res) => { setData(res.data); setError(''); })
      .catch((err) => setError(apiError(err, 'No se pudieron cargar los trabajos en segundo plano.')))
      .finally(() => setLoading(false));
  }, []);

  useEffect(() => { load(); }, [load]);

  const act = async (key: string, request: () => Promise<{ data: ActionResult }>) => {
    try {
      setBusy(key);
      setError('');
      const res = await request();
      setData(res.data);
      setNotice(res.data.message);
    } catch (err) {
      setError(apiError(err, 'No se pudo completar la acción.'));
    } finally {
      setBusy('');
    }
  };

  const failed = data?.failed ?? [];
  const term = search.trim().toLowerCase();
  const shown = failed.filter((r) => !term || [r.job, r.label, r.error].some((v) => v.toLowerCase().includes(term)));

  const columns: Column<FailedJob>[] = [
    { header: 'Trabajo', cell: (r) => <span className="block min-w-0"><span className="block font-bold text-brand-ink">{r.job}</span><span className="block text-xs text-slate-500 line-clamp-2">{r.error || 'Sin detalle'}</span></span> },
    { header: 'Cola', cell: (r) => <Badge tone="bg-slate-100 text-slate-700" bold>{r.label}</Badge> },
    { header: 'Falló', cell: (r) => <span className="text-sm">{momentOf(r.failed_at)}</span> },
    {
      header: '',
      cell: (r) => (
        <div className="flex justify-end gap-2">
          <button type="button" data-job-retry={r.id} disabled={Boolean(busy)} onClick={() => act(`retry-${r.id}`, () => api.post<ActionResult>(`/admin/queues/${r.id}/retry`))} className="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-semibold text-brand-accent border border-slate-200 rounded-lg hover:bg-slate-50 disabled:opacity-50">
            {busy === `retry-${r.id}` ? <Loader2 size={13} className="animate-spin" /> : <RotateCcw size={13} />} Reintentar
          </button>
          <button type="button" data-job-discard={r.id} disabled={Boolean(busy)} onClick={() => setDiscard(r)} className="inline-flex items-center gap-1 px-3 py-1.5 text-xs font-semibold text-red-600 border border-slate-200 rounded-lg hover:bg-red-50 disabled:opacity-50">
            <Trash2 size={13} /> Quitar
          </button>
        </div>
      ),
    },
  ];

  return (
    <div className="space-y-5 pb-10 font-sans" data-queues-page>
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="flex items-center gap-2.5 text-2xl font-black text-brand-ink tracking-tight"><Layers3 className="w-6 h-6 text-brand-accent" /> Trabajos en segundo plano</h1>
          <p className="text-sm text-slate-500 font-medium">Mensajes, avisos a otros sistemas y exportaciones que el sistema hace por detrás. Si uno falla, se reintenta solo varias veces, cada vez esperando más; si aun así no sale, aparece aquí.</p>
        </div>
        {failed.length > 0 && (
          <button type="button" data-jobs-retry-all disabled={Boolean(busy)} onClick={() => act('all', () => api.post<ActionResult>('/admin/queues/retry-all'))} className="inline-flex items-center gap-1.5 px-4 py-2.5 text-sm font-semibold text-white bg-brand-accent rounded-xl hover:opacity-90 disabled:opacity-50">
            {busy === 'all' ? <Loader2 size={15} className="animate-spin" /> : <RotateCcw size={15} />} Reintentar todos
          </button>
        )}
      </div>

      <SuccessAlert message={notice} />
      <ErrorAlert message={error} />

      {data && !data.supervised && (
        <p className="text-xs text-slate-500" data-queues-mode>Ahora los trabajos se hacen justo después de cada acción, sin cola aparte. Para usar colas con reintentos, el servidor necesita QUEUE_SUPERVISED=true y los procesos de colas encendidos.</p>
      )}

      {data && data.reachable === false && (
        <p className="text-xs font-semibold text-red-600" data-queues-unreachable>No se pudo leer cuántos trabajos esperan: el servidor de colas (Redis) no responde. Los trabajos fallidos sí se ven abajo.</p>
      )}

      {loading && !data ? <p className="flex items-center gap-2 text-sm text-slate-500"><Loader2 size={15} className="animate-spin" /> Cargando…</p> : data && (
        <>
          <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
            {data.queues.map((q) => (
              <div key={q.name} className={card} data-queue={q.name}>
                <p className="text-sm font-bold text-brand-ink">{q.label}</p>
                <p className="mt-2 text-2xl font-black tabular-nums text-slate-800">{q.pending.toLocaleString('es-PE')}</p>
                <p className="text-xs text-slate-500">en espera{q.retrying ? ` · ${q.retrying} reintentando` : ''}</p>
                {q.failed > 0 && <p className="mt-1 text-xs font-semibold text-red-600">{q.failed} {q.failed === 1 ? 'fallido' : 'fallidos'}</p>}
                {q.oldest && <p className="mt-1 text-xs text-slate-500">El más antiguo: {momentOf(q.oldest)}</p>}
              </div>
            ))}
          </div>

          <DataTable<FailedJob>
            title="Trabajos fallidos"
            searchTerm={search}
            onSearchChange={setSearch}
            columns={columns}
            data={shown}
            getItemKey={(r) => r.id}
            entityLabel={shown.length === 1 ? 'trabajo fallido' : 'trabajos fallidos'}
          />
        </>
      )}

      <AppModal
        isOpen={Boolean(discard)}
        variant="danger"
        title="¿Quitar este trabajo?"
        message={discard ? `«${discard.job}» ya no se volverá a intentar.` : ''}
        confirmText="Quitar"
        isLoading={Boolean(busy)}
        onClose={() => setDiscard(null)}
        onConfirm={() => {
          const job = discard;
          setDiscard(null);
          if (job) act(`discard-${job.id}`, () => api.delete<ActionResult>(`/admin/queues/${job.id}`));
        }}
      />
    </div>
  );
}
