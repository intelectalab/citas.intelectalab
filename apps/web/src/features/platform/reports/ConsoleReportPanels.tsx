'use client';

import { useState } from 'react';
import Link from 'next/link';
import { Bookmark, Loader2, Mail, Receipt } from 'lucide-react';
import { ErrorAlert, LoadError } from '@/app/components/common/Alert';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import { Pager } from '@/app/components/common/Pager';
import Select from '@/app/components/common/Select';
import Switch from '@/app/components/common/Switch';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { apiError } from '@/features/appointments/appointments';
import { FREQUENCIES, parseEmails } from '@/features/reports/builder';
import { money, momentOf } from '@/features/sales/sales';
import { useLoad } from '@/hooks/useLoad';
import { api } from '@/lib/axios';
import { toBody, type Payments, type Query, type ResultRow, type Saved } from './consoleQuery';

export function SaveConsoleReport({ query, current, suggestion, onClose, onSaved }: { query: Query; current: Saved | null; suggestion: string; onClose: () => void; onSaved: (saved: Saved) => void }) {
  const mine = current?.mine ? current : null;
  const [replace, setReplace] = useState(Boolean(mine));
  const [name, setName] = useState(mine?.name ?? suggestion);
  const [shared, setShared] = useState(mine?.shared ?? false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  const submit = async (event: React.FormEvent) => {
    event.preventDefault();
    if (!name.trim()) { setError('Ponle un nombre al reporte.'); return; }
    setSaving(true);
    setError('');
    const { page: _page, ...definition } = toBody(query);
    const body = { name: name.trim(), shared, definition };
    try {
      const res = mine && replace ? await api.put<Saved>(`/admin/reports/saved/${mine.id}`, body) : await api.post<Saved>('/admin/reports/saved', body);
      onSaved(res.data);
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar el reporte.'));
      setSaving(false);
    }
  };

  return (
    <FormDrawer isOpen onClose={onClose} title="Guardar este reporte" subtitle="Lo abres después con un toque, siempre con datos al día" icon={<Bookmark size={18} />} maxWidth="max-w-md">
      <form onSubmit={submit} className="space-y-5" data-save-report>
        {mine && (
          <div className="flex flex-wrap gap-1.5" role="radiogroup" aria-label="Cómo guardar">
            {[{ value: true, label: `Cambiar «${mine.name}»` }, { value: false, label: 'Guardar como nuevo' }].map((item) => (
              <button key={String(item.value)} type="button" role="radio" aria-checked={replace === item.value} onClick={() => setReplace(item.value)} className={`rounded-lg border px-2.5 py-1.5 text-xs font-semibold transition-colors ${replace === item.value ? 'border-brand bg-brand text-white' : 'border-slate-200 text-slate-600 hover:bg-slate-50'}`}>{item.label}</button>
            ))}
          </div>
        )}
        <div><label htmlFor="console-report-name" className={labelClass}>Nombre</label><input id="console-report-name" maxLength={80} value={name} onChange={(event) => setName(event.target.value)} className={inputClass} /></div>
        <div className="flex items-start justify-between gap-4">
          <div><p className="text-sm font-semibold text-slate-800">Compartir con los administradores</p><p className="text-xs text-slate-500 mt-0.5">Lo verán los demás administradores de la plataforma. Solo tú puedes cambiarlo.</p></div>
          <Switch checked={shared} onChange={setShared} label="Compartir con los administradores" />
        </div>
        {query.period === 'custom' && <p className="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">Este reporte tiene fechas fijas: siempre mostrará esos días y no se puede enviar por correo.</p>}
        <ErrorAlert message={error} />
        <DrawerFooter onCancel={onClose} saving={saving} submitLabel="Guardar" />
      </form>
    </FormDrawer>
  );
}

export function ScheduleConsoleReport({ report, onClose, onSaved }: { report: Saved; onClose: () => void; onSaved: (saved: Saved, text: string) => void }) {
  const [frequency, setFrequency] = useState<string>(report.schedule?.frequency ?? 'weekly');
  const [emails, setEmails] = useState(report.schedule?.recipients.join(', ') ?? '');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [outside, setOutside] = useState('');

  const save = async (confirmed: boolean) => {
    const recipients = parseEmails(emails);
    if (recipients.length === 0) { setError('Escribe al menos un correo.'); return; }
    if (recipients.length > 5) { setError('Puedes enviar a 5 correos como máximo.'); return; }
    setSaving(true);
    setError('');
    try {
      const res = await api.put<Saved>(`/admin/reports/saved/${report.id}/schedule`, { frequency, recipients, ...(confirmed ? { confirm_external: true } : {}) });
      setOutside('');
      onSaved(res.data, `Listo. El próximo envío sale el ${momentOf(res.data.schedule?.next_run_at)}.`);
    } catch (err) {
      const ask = (err as { response?: { data?: { errors?: { confirm_external?: string[] } } } }).response?.data?.errors?.confirm_external?.[0];
      setOutside(ask ?? '');
      if (!ask) setError(apiError(err, 'No se pudo programar el envío.'));
      setSaving(false);
    }
  };

  const stop = async () => {
    try {
      setSaving(true);
      setError('');
      await api.delete(`/admin/reports/saved/${report.id}/schedule`);
      onSaved({ ...report, schedule: null }, 'Se quitó el envío. El reporte guardado se conserva.');
    } catch (err) {
      setError(apiError(err, 'No se pudo quitar el envío.'));
      setSaving(false);
    }
  };

  return (
    <>
      <FormDrawer isOpen onClose={onClose} title="Enviar por correo" subtitle={report.name} icon={<Mail size={18} />} maxWidth="max-w-md">
        <form onSubmit={(event) => { event.preventDefault(); void save(false); }} className="space-y-4" data-schedule-report>
          <Select label="Cada cuánto" clearable={false} value={frequency} onChange={(event) => setFrequency(String(event.target.value))} options={FREQUENCIES} />
          <div>
            <label htmlFor="console-report-emails" className={labelClass}>Correos (hasta 5, separados por comas)</label>
            <input id="console-report-emails" inputMode="email" autoComplete="off" value={emails} onChange={(event) => setEmails(event.target.value)} className={inputClass} />
            <p className="text-xs text-slate-500 mt-1.5">Llega un correo con la tabla del reporte, con los datos de ese momento.</p>
          </div>
          {report.schedule && <p className="text-xs text-slate-600">Próximo envío: {momentOf(report.schedule.next_run_at)}{report.schedule.last_error ? `. El último falló: ${report.schedule.last_error}` : ''}</p>}
          {report.schedule && <button type="button" data-schedule-stop disabled={saving} onClick={stop} className="text-sm font-semibold text-rose-700 hover:underline disabled:opacity-50">Dejar de enviarlo</button>}
          <ErrorAlert message={error} />
          <DrawerFooter onCancel={onClose} saving={saving} submitLabel="Guardar envío" />
        </form>
      </FormDrawer>
      <AppModal isOpen={outside !== ''} title="¿Enviar fuera de tu equipo?" message={outside} confirmText="Sí, enviar" onConfirm={() => void save(true)} onClose={() => setOutside('')} isLoading={saving} />
    </>
  );
}

export function ConsoleReportPayments({ row, query, currency, onClose }: { row: ResultRow; query: Query; currency: string; onClose: () => void }) {
  const [page, setPage] = useState(1);
  const { data, error, reload } = useLoad(() => api.post<Payments>('/admin/reports/query/rows', { query: toBody(query), key: row.key, page }).then((res) => res.data), [row.key, page], (err) => apiError(err, 'No se pudieron cargar los pagos.'));

  return (
    <FormDrawer isOpen onClose={onClose} title={row.label} subtitle="Pagos que forman esta fila" icon={<Receipt size={18} />}>
      <div className="space-y-4" data-report-payments>
        {error && <LoadError message={error} onRetry={reload} />}
        {!data && !error && <p className="flex items-center gap-2 text-sm text-slate-500"><Loader2 size={15} className="animate-spin" /> Cargando los pagos...</p>}
        {data && (
          <>
            <p className="text-sm text-slate-600">{data.count} {data.count === 1 ? 'pago' : 'pagos'} · <b className="text-slate-800 tabular-nums">{money(data.total, currency)}</b></p>
            {data.items.length === 0 ? <p className="text-sm text-slate-500">En esta fila no hay pagos en el periodo.</p> : (
              <ul className="divide-y divide-slate-100">
                {data.items.map((item) => (
                  <li key={item.id} className="flex items-start justify-between gap-3 py-2.5" data-payment={item.id}>
                    <span className="min-w-0">
                      <Link href={`/admin/tenants/${item.tenant_id}`} className="block text-sm font-semibold text-slate-800 hover:underline break-words">{item.tenant}</Link>
                      <span className="block text-xs text-slate-500">{item.concept} · {item.method} · {momentOf(item.paid_at)}</span>
                    </span>
                    <span className="text-sm font-bold text-slate-800 tabular-nums whitespace-nowrap">{money(item.amount, currency)}</span>
                  </li>
                ))}
              </ul>
            )}
            {(data.more || page > 1) && <Pager page={page} pages={data.more ? page + 1 : page} onChange={setPage} />}
          </>
        )}
      </div>
    </FormDrawer>
  );
}
