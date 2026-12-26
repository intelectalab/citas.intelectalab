'use client';

import { useCallback, useEffect, useState } from 'react';
import { Bookmark, Mail, Pencil, Trash2 } from 'lucide-react';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import Select from '@/app/components/common/Select';
import Switch from '@/app/components/common/Switch';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import { momentOf } from '@/features/sales/sales';
import { FREQUENCIES, parseEmails, toBody, type BuilderQuery, type ReportSchedule, type SavedReport } from '../builder';

const inputClass = 'w-full px-3 py-2.5 bg-white border border-slate-200 rounded-xl text-sm text-slate-800 placeholder-slate-500 focus:outline-hidden focus:border-brand-accent focus:ring-2 focus:ring-brand-accent/20';
const labelClass = 'block text-xs font-semibold text-slate-600 mb-1.5';

interface SaveReportProps {
  query: BuilderQuery;
  current: SavedReport | null;
  suggestion: string;
  onClose: () => void;
  onSaved: (saved: SavedReport) => void;
}

export function SaveReport({ query, current, suggestion, onClose, onSaved }: SaveReportProps) {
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
    const definition = Object.fromEntries(Object.entries(toBody(query)).filter(([key]) => key !== 'page'));
    const body = { name: name.trim(), shared, definition };
    try {
      const res = mine && replace ? await api.put<SavedReport>(`/reports/saved/${mine.id}`, body) : await api.post<SavedReport>('/reports/saved', body);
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
            {[[true, `Cambiar «${mine.name}»`], [false, 'Guardar como nuevo']].map(([value, label]) => (
              <button key={String(value)} type="button" role="radio" aria-checked={replace === value} onClick={() => setReplace(value as boolean)}
                className={`rounded-lg border px-2.5 py-1.5 text-xs font-semibold transition-colors ${replace === value ? 'border-brand bg-brand text-white' : 'border-slate-200 text-slate-600 hover:bg-slate-50'}`}>
                {label}
              </button>
            ))}
          </div>
        )}
        <div>
          <label htmlFor="report-name" className={labelClass}>Nombre</label>
          <input id="report-name" maxLength={80} value={name} onChange={(event) => setName(event.target.value)} className={inputClass} />
        </div>
        <div className="flex items-start justify-between gap-4">
          <div>
            <p className="text-sm font-semibold text-slate-800">Compartir con mi equipo</p>
            <p className="text-xs text-slate-500 mt-0.5">Lo verá quien tenga permiso de reportes. Cada persona ve los datos que le permite su cuenta.</p>
          </div>
          <Switch checked={shared} onChange={setShared} label="Compartir con mi equipo" />
        </div>
        {query.period === 'custom' && <p className="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">Este reporte tiene fechas fijas: siempre mostrará esos días.</p>}
        <ErrorAlert message={error} />
        <DrawerFooter onCancel={onClose} saving={saving} submitLabel="Guardar" />
      </form>
    </FormDrawer>
  );
}

interface ScheduleReportsProps {
  saved: SavedReport[];
  initialId: string;
  onSaveFirst: () => void;
  onClose: () => void;
}

const EMPTY = { id: '', reportId: '', frequency: 'weekly', format: 'xlsx', emails: '', active: true };

export function ScheduleReports({ saved, initialId, onSaveFirst, onClose }: ScheduleReportsProps) {
  const usable = saved.filter((item) => item.definition.period !== 'custom');
  const [items, setItems] = useState<ReportSchedule[] | null>(null);
  const [form, setForm] = useState({ ...EMPTY, reportId: usable.some((item) => item.id === initialId) ? initialId : '' });
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [outside, setOutside] = useState('');
  const [removing, setRemoving] = useState<ReportSchedule | null>(null);

  const load = useCallback(() => api.get<{ items: ReportSchedule[] }>('/reports/schedules')
    .then((res) => setItems(res.data.items))
    .catch((err) => setError(apiError(err, 'No se pudieron cargar los envíos.'))), []);

  useEffect(() => { void load(); }, [load]);

  const save = async (confirmed: boolean) => {
    const recipients = parseEmails(form.emails);
    if (!form.reportId) { setError('Elige qué reporte enviar.'); return; }
    if (recipients.length === 0) { setError('Escribe al menos un correo.'); return; }
    if (recipients.length > 5) { setError('Puedes enviar a 5 correos como máximo.'); return; }
    setSaving(true);
    setError('');
    setNotice('');
    const body = { saved_report_id: form.reportId, frequency: form.frequency, format: form.format, recipients, active: form.active, ...(confirmed ? { confirm_external: true } : {}) };
    try {
      const res = form.id ? await api.put<ReportSchedule>(`/reports/schedules/${form.id}`, body) : await api.post<ReportSchedule>('/reports/schedules', body);
      setOutside('');
      setForm(EMPTY);
      setNotice(res.data.active ? `Listo. El próximo envío sale el ${momentOf(res.data.next_run_at)}.` : 'Guardado. Este envío está en pausa.');
      await load();
    } catch (err) {
      const ask = (err as { response?: { data?: { errors?: { confirm_external?: string[] } } } }).response?.data?.errors?.confirm_external?.[0];
      if (ask) setOutside(ask);
      else { setOutside(''); setError(apiError(err, 'No se pudo programar el envío.')); }
    } finally {
      setSaving(false);
    }
  };

  const remove = async () => {
    if (!removing) return;
    setSaving(true);
    try {
      await api.delete(`/reports/schedules/${removing.id}`);
      if (form.id === removing.id) setForm(EMPTY);
      setNotice('Se quitó el envío.');
      await load();
    } catch (err) {
      setError(apiError(err, 'No se pudo quitar el envío.'));
    } finally {
      setRemoving(null);
      setSaving(false);
    }
  };

  const edit = (item: ReportSchedule) => {
    setError('');
    setNotice('');
    setForm({ id: item.id, reportId: item.saved_report_id, frequency: item.frequency, format: item.format, emails: item.recipients.join(', '), active: item.active });
  };

  return (
    <>
      <FormDrawer isOpen onClose={onClose} title="Enviar por correo" subtitle="A las 8:00 de la mañana, hora de tu negocio" icon={<Mail size={18} />} maxWidth="max-w-lg">
        <div className="space-y-6" data-report-schedules>
          <SuccessAlert message={notice} />
          {usable.length === 0 ? (
            <div className="rounded-xl border border-slate-200 bg-slate-50 px-4 py-4 space-y-3">
              <p className="text-sm text-slate-700">Primero guarda un reporte con un periodo como «Últimos 7 días». Después eliges cada cuánto enviarlo.</p>
              <button type="button" data-save-first onClick={onSaveFirst} className="px-4 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover">Guardar este reporte</button>
            </div>
          ) : (
            <form onSubmit={(event) => { event.preventDefault(); void save(false); }} className="space-y-4" data-schedule-form={form.id || 'new'}>
              <p className="text-sm font-extrabold text-brand-ink">{form.id ? 'Cambiar el envío' : 'Nuevo envío'}</p>
              <Select label="Reporte guardado" placeholder="Elige un reporte" clearable={false} value={form.reportId} onChange={(event) => setForm({ ...form, reportId: String(event.target.value) })} options={usable.map((item) => ({ value: item.id, label: item.name }))} />
              <div className="grid grid-cols-2 gap-3">
                <Select label="Cada cuánto" clearable={false} value={form.frequency} onChange={(event) => setForm({ ...form, frequency: String(event.target.value) })} options={FREQUENCIES} />
                <Select label="Archivo" clearable={false} value={form.format} onChange={(event) => setForm({ ...form, format: String(event.target.value) })} options={[{ value: 'xlsx', label: 'Excel' }, { value: 'pdf', label: 'PDF' }]} />
              </div>
              <div>
                <label htmlFor="schedule-emails" className={labelClass}>Correos (hasta 5, separados por comas)</label>
                <input id="schedule-emails" inputMode="email" autoComplete="off" value={form.emails} onChange={(event) => setForm({ ...form, emails: event.target.value })} placeholder="Ej. gerencia@minegocio.com" className={inputClass} />
                <p className="text-xs text-slate-500 mt-1.5">Llega un enlace que vence en 7 días, no el archivo. No gasta tu saldo de mensajes.</p>
              </div>
              {form.id && (
                <div className="flex items-center justify-between gap-4">
                  <p className="text-sm font-semibold text-slate-800">Envío encendido</p>
                  <Switch checked={form.active} onChange={(active) => setForm({ ...form, active })} label="Envío encendido" />
                </div>
              )}
              <ErrorAlert message={error} />
              <DrawerFooter onCancel={form.id ? () => { setForm(EMPTY); setError(''); } : onClose} saving={saving} submitLabel={form.id ? 'Guardar cambios' : 'Programar envío'} />
            </form>
          )}
          {usable.length === 0 && <ErrorAlert message={error} />}

          {(items ?? []).length > 0 && (
            <section className="space-y-2">
              <h4 className="text-sm font-extrabold text-brand-ink">Tus envíos programados</h4>
              <ul className="divide-y divide-slate-100 rounded-xl border border-slate-200">
                {(items ?? []).map((item) => (
                  <li key={item.id} data-schedule={item.id} className="px-4 py-3 flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <p className="text-sm font-semibold text-slate-800">{item.name}</p>
                      <p className="text-xs text-slate-500 mt-0.5 break-words">{FREQUENCIES.find((option) => option.value === item.frequency)?.label} · {item.format === 'pdf' ? 'PDF' : 'Excel'} · {item.recipients.join(', ')}</p>
                      <p className="text-xs text-slate-500 mt-0.5">{item.active ? `Próximo: ${momentOf(item.next_run_at)}` : 'En pausa'}</p>
                      {item.last_error && <p className="text-xs text-rose-700 mt-0.5">{item.last_error}</p>}
                    </div>
                    <div className="flex shrink-0 gap-1">
                      <button type="button" aria-label={`Cambiar el envío de ${item.name}`} onClick={() => edit(item)} className="p-2 rounded-lg text-slate-500 hover:text-brand-ink hover:bg-slate-100"><Pencil size={15} /></button>
                      <button type="button" aria-label={`Quitar el envío de ${item.name}`} onClick={() => setRemoving(item)} className="p-2 rounded-lg text-slate-500 hover:text-rose-700 hover:bg-rose-50"><Trash2 size={15} /></button>
                    </div>
                  </li>
                ))}
              </ul>
            </section>
          )}
        </div>
      </FormDrawer>
      <AppModal isOpen={outside !== ''} title="¿Enviar fuera de tu equipo?" message={outside} confirmText="Sí, enviar" onConfirm={() => void save(true)} onClose={() => setOutside('')} isLoading={saving} />
      <AppModal isOpen={removing !== null} variant="danger" title="¿Quitar este envío?" message={`«${removing?.name ?? ''}» dejará de llegar por correo. El reporte guardado se conserva.`} confirmText="Quitar" onConfirm={() => void remove()} onClose={() => setRemoving(null)} isLoading={saving} />
    </>
  );
}
