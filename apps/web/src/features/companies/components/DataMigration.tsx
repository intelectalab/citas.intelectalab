'use client';

import { useCallback, useEffect, useRef, useState } from 'react';
import { DatabaseZap, Download, FileSpreadsheet, Loader2, Upload } from 'lucide-react';
import { api } from '@/lib/axios';
import SectionTitle from '@/app/components/common/SectionTitle';
import Badge from '@/app/components/common/Badge';
import Button from '@/app/components/common/Button';
import OptionCard from '@/app/components/common/OptionCard';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { PagedList } from '@/app/components/common/Pager';
import { apiError } from '@/features/appointments/appointments';
import { momentOf } from '@/features/sales/sales';

type Action = 'create' | 'update' | 'skip' | 'error';

interface PreviewRow { row: number; label: string; external: string | null; action: Action; errors: string[]; exists: boolean }
interface Preview { rows: PreviewRow[]; missing_columns: string[]; counts: Record<Action, number> }
interface HistoryItem { id: string; kind: string; label: string; file: string | null; created: number; updated: number; skipped: number; rejected: number; details: { row: number; label: string; reason: string }[]; by: string | null; at: string }

const ACTIONS: Record<Action, { label: string; tone: string }> = {
  create: { label: 'Nuevo', tone: 'bg-emerald-50 text-emerald-700' },
  update: { label: 'Se actualiza', tone: 'bg-sky-50 text-sky-700' },
  skip: { label: 'Ya estaba', tone: 'bg-slate-100 text-slate-600' },
  error: { label: 'Con error', tone: 'bg-rose-50 text-rose-700' },
};

const ORDER = [
  { value: 'services', label: 'Servicios', hint: 'Nombre, duración y precio.' },
  { value: 'professionals', label: 'Profesionales', hint: 'Quién atiende y qué servicios hace.' },
  { value: 'appointments', label: 'Citas', hint: 'Historial y citas futuras.' },
  { value: 'balances', label: 'Saldos y puntos', hint: 'Saldo a favor y puntos de cada cliente.' },
];

export default function DataMigration() {
  const inputRef = useRef<HTMLInputElement>(null);
  const [history, setHistory] = useState<HistoryItem[]>([]);
  const [ready, setReady] = useState(true);
  const [open, setOpen] = useState(false);
  const [kind, setKind] = useState('services');
  const [file, setFile] = useState<File | null>(null);
  const [mode, setMode] = useState<'skip' | 'update'>('skip');
  const [preview, setPreview] = useState<Preview | null>(null);
  const [filter, setFilter] = useState<Action | ''>('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [done, setDone] = useState('');
  const [shown, setShown] = useState<string | null>(null);

  const load = useCallback(() => {
    api.get('/data-migration').then((res) => { setHistory(res.data.history ?? []); setReady(Boolean(res.data.ready)); }).catch(() => undefined);
  }, []);

  useEffect(() => { load(); }, [load]);

  const start = (next: string) => {
    setKind(next);
    setFile(null);
    setPreview(null);
    setFilter('');
    setError('');
    setDone('');
    setMode('skip');
    setOpen(true);
  };

  const send = (url: string, chosen: File, chosenMode: 'skip' | 'update') => {
    const data = new FormData();
    data.append('file', chosen);
    data.append('mode', chosenMode);
    return api.post(url, data, { headers: { 'Content-Type': 'multipart/form-data' } });
  };

  const analyze = (chosen: File | null, chosenMode: 'skip' | 'update') => {
    if (!chosen) return;
    setBusy(true);
    setError('');
    setDone('');
    send(`/data-migration/${kind}/preview`, chosen, chosenMode)
      .then((res) => setPreview(res.data))
      .catch((err) => { setPreview(null); setError(apiError(err, 'No se pudo leer el archivo.')); })
      .finally(() => setBusy(false));
  };

  const downloadTemplate = async () => {
    try {
      const res = await api.get(`/data-migration/${kind}/template`);
      const { default: writeExcelFile } = await import('write-excel-file/browser');
      const columns = res.data.columns as { header: string; example: string }[];
      const label = ORDER.find((o) => o.value === kind)?.label ?? 'Datos';
      await writeExcelFile([{
        sheet: label,
        columns: columns.map(() => ({ width: 24 })),
        data: [
          columns.map((c) => ({ value: c.header, fontWeight: 'bold' as const })),
          columns.map((c) => (c.example ? { value: c.example, type: String } : null)),
        ],
      }] as never).toFile(`Plantilla de ${label.toLowerCase()}.xlsx`);
    } catch (err) {
      setError(apiError(err, 'No se pudo descargar la plantilla.'));
    }
  };

  const run = () => {
    if (!file) return;
    setBusy(true);
    setError('');
    send(`/data-migration/${kind}`, file, mode)
      .then((res) => { setDone(res.data.message); setPreview(null); setFile(null); load(); })
      .catch((err) => setError(apiError(err, 'No se pudo migrar.')))
      .finally(() => setBusy(false));
  };

  const rows = preview ? preview.rows.filter((r) => !filter || r.action === filter) : [];
  const toApply = preview ? preview.counts.create + preview.counts.update : 0;
  const updatable = kind === 'services' || kind === 'professionals';
  const current = ORDER.find((o) => o.value === kind);

  return (
    <section className="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-6 space-y-4 xl:col-span-3" data-card="data-migration">
      <SectionTitle><DatabaseZap size={16} className="text-brand-accent" /> Traer tus datos de otro sistema</SectionTitle>
      <p className="text-sm text-slate-600">Sube tus datos en Excel, en este orden: primero clientes (en Clientes → Importar), luego servicios, profesionales, citas y saldos. Antes de guardar ves cómo quedará cada fila. Si vuelves a subir el mismo archivo, no se duplica nada.</p>
      {!ready && <ErrorAlert message="Falta actualizar la base de datos para migrar datos." />}
      <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-2">
        {ORDER.map((o) => (
          <button key={o.value} type="button" disabled={!ready} onClick={() => start(o.value)} data-migration-kind={o.value} className="text-left p-3 rounded-xl border border-slate-200 hover:border-brand-accent transition-colors disabled:opacity-50">
            <span className="flex items-center gap-1.5 text-sm font-bold text-brand-ink"><FileSpreadsheet size={15} className="text-brand-accent" /> {o.label}</span>
            <span className="block text-xs text-slate-500 mt-0.5">{o.hint}</span>
          </button>
        ))}
      </div>

      {history.length > 0 && (
        <div className="rounded-xl border border-slate-200 overflow-hidden" data-migration-history>
          <PagedList
            items={history}
            empty="Todavía no subiste datos."
            renderRow={(h) => (
              <li key={h.id} className="px-4 py-2.5 text-sm" data-migration-run={h.kind}>
                <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-1">
                  <span className="font-semibold text-slate-800">{h.label}{h.file ? ` · ${h.file}` : ''}</span>
                  <span className="text-xs text-slate-500">{momentOf(h.at)}{h.by ? ` · ${h.by}` : ''}</span>
                </div>
                <span className="block text-xs text-slate-600">{h.created === 1 ? '1 registrado' : `${h.created} registrados`} · {h.updated === 1 ? '1 actualizado' : `${h.updated} actualizados`} · {h.skipped === 1 ? '1 ya estaba' : `${h.skipped} ya estaban`} · {h.rejected === 1 ? '1 rechazado' : `${h.rejected} rechazados`}</span>
                {h.details.length > 0 && (
                  <button type="button" onClick={() => setShown(shown === h.id ? null : h.id)} className="text-xs font-semibold text-brand-accent hover:text-brand-ink">{shown === h.id ? 'Ocultar el detalle' : 'Ver qué no se migró'}</button>
                )}
                {shown === h.id && (
                  <ul className="mt-1 space-y-0.5">
                    {h.details.map((d) => <li key={`${h.id}-${d.row}`} className="text-xs text-rose-700">Fila {d.row} ({d.label}): {d.reason}</li>)}
                  </ul>
                )}
              </li>
            )}
          />
        </div>
      )}

      <FormDrawer isOpen={open} onClose={() => setOpen(false)} title={`Migrar ${current?.label.toLowerCase() ?? 'datos'}`} subtitle="Desde un Excel o un CSV. Primero ves cómo quedará y luego confirmas." icon={<FileSpreadsheet size={20} />} maxWidth="max-w-2xl">
        <div className="flex flex-col h-full">
          <div className="flex-1 overflow-y-auto px-1 pb-28 space-y-5">
            <section className="space-y-2">
              <p className="text-sm text-slate-600">1. Descarga la plantilla y copia en ella tus datos (uno por fila).</p>
              <button type="button" data-action="download-template" onClick={downloadTemplate} className="inline-flex items-center gap-1.5 text-sm font-semibold text-brand-accent hover:text-brand-ink"><Download size={15} /> Descargar plantilla de Excel</button>
            </section>
            <section className="space-y-2">
              <p className="text-sm text-slate-600">2. Elige el archivo.</p>
              <input ref={inputRef} type="file" accept=".xlsx,.csv,.txt" className="hidden" data-field="migration-file" onChange={(e) => { const chosen = e.target.files?.[0] ?? null; setFile(chosen); analyze(chosen, mode); }} />
              <button type="button" data-action="choose-file" onClick={() => inputRef.current?.click()} className="w-full flex items-center justify-center gap-2 px-4 py-6 rounded-xl border-2 border-dashed border-slate-200 text-sm font-semibold text-slate-600 hover:border-brand-accent hover:text-brand-ink transition-colors">
                {busy ? <Loader2 size={18} className="animate-spin" /> : <Upload size={18} />} {file ? file.name : 'Elegir archivo (.xlsx o .csv)'}
              </button>
            </section>
            {updatable && (
              <section className="space-y-2">
                <p className="text-sm text-slate-600">3. Si ya existe (mismo nombre, documento o código anterior):</p>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                  {([['skip', 'Dejarlo como está', 'No se cambia nada de lo que ya tienes.'], ['update', 'Actualizar sus datos', 'Se cambia con lo del archivo. Lo vacío no borra nada.']] as const).map(([value, title, text]) => (
                    <OptionCard key={value} selected={mode === value} onClick={() => { setMode(value); analyze(file, value); }} className="text-left p-3 rounded-xl border" data-mode={value}>
                      <span className="block text-sm font-bold text-brand-ink">{title}</span>
                      <span className="block text-xs text-slate-500 mt-0.5">{text}</span>
                    </OptionCard>
                  ))}
                </div>
              </section>
            )}
            <ErrorAlert message={error} />
            <SuccessAlert message={done} />
            {preview && (
              <section className="space-y-3" data-migration-preview>
                <div className="grid grid-cols-2 sm:grid-cols-4 gap-2">
                  {(Object.keys(ACTIONS) as Action[]).map((action) => (
                    <button key={action} type="button" data-count={action} aria-pressed={filter === action} onClick={() => setFilter((f) => (f === action ? '' : action))} className={`px-3 py-2 rounded-xl border text-left transition-colors ${filter === action ? 'border-brand-accent ring-2 ring-brand-accent/20' : 'border-slate-200 hover:border-slate-300'}`}>
                      <span className="block text-[10px] font-semibold tracking-wider text-slate-500 uppercase">{ACTIONS[action].label}</span>
                      <span className="block text-xl font-extrabold text-slate-900">{preview.counts[action]}</span>
                    </button>
                  ))}
                </div>
                {preview.missing_columns.length > 0 && <p className="text-xs text-slate-500">Columnas que no vienen en tu archivo (se dejan vacías): {preview.missing_columns.join(', ')}.</p>}
                <div className="rounded-xl border border-slate-200 overflow-hidden">
                  <PagedList
                    key={filter}
                    items={rows}
                    empty="No hay filas en este grupo."
                    renderRow={(r) => (
                      <li key={r.row} data-migration-row={r.row} data-action-type={r.action} className="px-4 py-2.5 flex items-start gap-3">
                        <span className="w-12 shrink-0 text-xs font-mono text-slate-500 pt-0.5">Fila {r.row}</span>
                        <div className="flex-1 min-w-0">
                          <span className="block text-sm font-semibold text-slate-800 truncate">{r.label}</span>
                          {r.external && <span className="block text-xs text-slate-500">Código anterior: {r.external}</span>}
                          {r.errors.map((e) => <span key={e} className="block text-xs font-semibold text-rose-700">{e}</span>)}
                        </div>
                        <Badge tone={ACTIONS[r.action].tone} nowrap>{ACTIONS[r.action].label}</Badge>
                      </li>
                    )}
                  />
                </div>
                {preview.counts.error > 0 && <p className="text-xs text-slate-500">Las filas con error no se migran y quedan en el informe. Corrígelas en tu archivo y vuelve a subirlo: lo que ya entró no se repite.</p>}
              </section>
            )}
          </div>
          <div className="absolute bottom-0 left-0 right-0 bg-white border-t border-slate-200 p-4 flex items-center justify-end gap-3 z-10">
            <Button variant="secondary" type="button" onClick={() => setOpen(false)}>Cerrar</Button>
            <Button variant="classic" type="button" data-action="run-migration" onClick={run} disabled={busy || !preview || toApply === 0}>{busy ? 'Procesando...' : toApply ? `Migrar ${toApply}` : 'Migrar'}</Button>
          </div>
        </div>
      </FormDrawer>
    </section>
  );
}
