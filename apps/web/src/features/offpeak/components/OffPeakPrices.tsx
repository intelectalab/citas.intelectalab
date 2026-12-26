'use client';

import { useCallback, useEffect, useState } from 'react';
import { Edit2, Trash2 } from 'lucide-react';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import Badge from '@/app/components/common/Badge';
import Button from '@/app/components/common/Button';
import Can from '@/app/components/common/Can';
import { Pager, usePaged } from '@/app/components/common/Pager';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { formatDay } from '@/app/components/ui/table/dateFilters';
import { apiError, todayISO } from '@/features/appointments/appointments';
import { useVocabulary } from '@/hooks/useVocabulary';
import { api } from '@/lib/axios';
import { dayName, daysText, type OffPeakPrice, type OffPeakPricesData, type QuietHour } from '../offPeak';
import FormOffPeak from './FormOffPeak';

const stateOf = (item: OffPeakPrice) => {
  if (!item.active) return { label: 'Apagado', tone: 'bg-slate-100 text-slate-600' };
  if (item.ends_on && item.ends_on < todayISO()) return { label: 'Terminó', tone: 'bg-slate-100 text-slate-600' };
  return { label: 'Activo', tone: 'bg-emerald-50 text-emerald-700' };
};

export default function OffPeakPrices() {
  const vocab = useVocabulary();
  const [data, setData] = useState<OffPeakPricesData | null>(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [form, setForm] = useState<{ open: boolean; item: OffPeakPrice | null; suggestion: QuietHour | null }>({ open: false, item: null, suggestion: null });
  const [deleting, setDeleting] = useState<OffPeakPrice | null>(null);
  const [busy, setBusy] = useState(false);
  const { rows, page, pages, setPage } = usePaged(data?.items ?? []);

  const load = useCallback(() => {
    api.get<OffPeakPricesData>('/off-peak-prices')
      .then((res) => { setData(res.data); setError(''); })
      .catch((err) => setError(apiError(err, 'No se pudieron cargar los descuentos.')));
  }, []);

  useEffect(() => { load(); }, [load]);

  const open = (item: OffPeakPrice | null, suggestion: QuietHour | null = null) => {
    setNotice('');
    setForm({ open: true, item, suggestion });
  };

  const remove = async () => {
    if (!deleting) return;
    try {
      setBusy(true);
      await api.delete(`/off-peak-prices/${deleting.id}`);
      setNotice(`${deleting.name} se eliminó. Las citas ya agendadas conservan su precio.`);
      load();
    } catch (err) {
      setError(apiError(err, 'No se pudo eliminar el descuento.'));
    } finally {
      setBusy(false);
      setDeleting(null);
    }
  };

  const servicesText = (item: OffPeakPrice) => {
    if (!item.service_ids?.length) return 'Todos los servicios';
    const names = item.service_ids.map((id) => data?.services.find((s) => s.id === id)?.name).filter(Boolean);
    return names.length > 2 ? `${names.slice(0, 2).join(', ')} y ${names.length - 2} más` : names.join(' y ') || `${item.service_ids.length} servicios`;
  };

  return (
    <div className="space-y-8 pb-8">
      <header className="flex flex-wrap items-end justify-between gap-4">
        <div className="max-w-2xl">
          <h1 className="text-2xl font-bold text-brand-ink">Precio en horas vacías</h1>
          <p className="mt-1.5 text-base text-slate-600">Baja el precio solo en los días y horas que casi no se llenan. Tus {vocab.clients.toLowerCase()} lo ven al reservar en línea y también se aplica cuando agendas tú.</p>
        </div>
        <Can permission="services.edit" what="crear descuentos"><Button type="button" variant="primary" disabled={!data} onClick={() => open(null)}>Nuevo descuento</Button></Can>
      </header>

      <ErrorAlert message={error} />
      <SuccessAlert message={notice} />

      {data && data.suggestions.length > 0 && (
        <section data-quiet-hours aria-labelledby="quiet-hours" className="rounded-2xl bg-status-warning text-on-warn px-4 sm:px-6 py-5">
          <h2 id="quiet-hours" className="text-lg font-bold">Tus horas más flojas de los últimos dos meses</h2>
          <ul className="mt-3">
            {data.suggestions.map((hour) => (
              <li key={`${hour.weekday}-${hour.starts_local}`} className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 border-t border-on-warn/30 py-3">
                <span className="text-base"><strong>{dayName(hour.weekday)}</strong>, de {hour.starts_local} a {hour.ends_local}. Se ocupa el {hour.occupancy}%.</span>
                <Can permission="services.edit" what="crear descuentos"><button type="button" onClick={() => open(null, hour)} aria-label={`Poner descuento el ${dayName(hour.weekday).toLowerCase()} de ${hour.starts_local} a ${hour.ends_local}`} className="min-h-[44px] px-4 py-2 rounded-lg bg-white text-sm font-bold text-brand-ink hover:bg-slate-50 transition-colors">Poner descuento</button></Can>
              </li>
            ))}
          </ul>
        </section>
      )}

      <section aria-labelledby="off-peak-list">
        <h2 id="off-peak-list" className="text-lg font-bold text-brand-ink mb-3">Tus descuentos</h2>
        {!data ? (
          !error && <p className="text-sm text-slate-500">Cargando...</p>
        ) : data.items.length === 0 ? (
          <p className="rounded-2xl border border-slate-200 bg-white px-5 py-6 text-sm text-slate-600">Todavía no tienes ninguno. Empieza con un 10 o 15% en tu hora más floja y mira el resultado en dos semanas.</p>
        ) : (
          <>
            <ul className="rounded-2xl border border-slate-200 bg-white divide-y divide-slate-100">
              {rows.map((item) => {
                const state = stateOf(item);
                const editable = data.all_branches || item.branch_id !== null;
                return (
                  <li key={item.id} data-off-peak={item.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 sm:px-5 py-4">
                    <span className="text-xl font-bold text-brand-ink tabular-nums w-16 shrink-0">−{item.percent}%</span>
                    <div className="min-w-0 flex-1 basis-52">
                      <span className="flex flex-wrap items-center gap-2 text-sm font-bold text-slate-800">{item.name} <Badge tone={state.tone} nowrap>{state.label}</Badge></span>
                      <span className="block text-sm text-slate-600">{daysText(item.weekdays)}, de {item.starts_local.slice(0, 5)} a {item.ends_local.slice(0, 5)}{item.ends_on ? `, hasta el ${formatDay(item.ends_on)}` : ''}</span>
                      <span className="block text-xs text-slate-500">{servicesText(item)}{data.branches.length > 1 || !data.all_branches ? ` · ${item.branch_id ? data.branches.find((b) => b.id === item.branch_id)?.name ?? 'Sede inactiva' : 'Todas las sedes'}` : ''}</span>
                    </div>
                    {editable && (
                      <Can permission="services.edit" what="cambiar descuentos">
                        <div className="flex items-center gap-1">
                          <button type="button" title={`Editar ${item.name}`} aria-label={`Editar ${item.name}`} onClick={() => open(item)} className="p-2.5 rounded-lg text-slate-500 hover:text-brand-ink hover:bg-slate-100"><Edit2 size={16} /></button>
                          <button type="button" title={`Eliminar ${item.name}`} aria-label={`Eliminar ${item.name}`} onClick={() => { setNotice(''); setDeleting(item); }} className="p-2.5 rounded-lg text-slate-500 hover:text-red-600 hover:bg-red-50"><Trash2 size={16} /></button>
                        </div>
                      </Can>
                    )}
                  </li>
                );
              })}
            </ul>
            {pages > 1 && <Pager page={page} pages={pages} onChange={setPage} />}
          </>
        )}
      </section>

      {data && <FormOffPeak isOpen={form.open} onClose={() => setForm((current) => ({ ...current, open: false }))} onSaved={() => { setNotice('El descuento quedó guardado.'); load(); }} initialData={form.item} suggestion={form.suggestion} options={data} />}

      <AppModal
        isOpen={deleting !== null}
        type="confirm"
        variant="danger"
        title={`¿Eliminar ${deleting?.name ?? ''}?`}
        message="Las próximas reservas volverán al precio normal. Las citas ya agendadas conservan su precio."
        confirmText="Sí, eliminar"
        cancelText="Cancelar"
        isLoading={busy}
        onConfirm={remove}
        onClose={() => setDeleting(null)}
      />
    </div>
  );
}
