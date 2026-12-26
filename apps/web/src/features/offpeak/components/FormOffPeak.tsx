'use client';

import { useEffect, useState } from 'react';
import { TrendingDown, X } from 'lucide-react';
import { ErrorAlert } from '@/app/components/common/Alert';
import DateField from '@/app/components/common/DateField';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import OptionCard from '@/app/components/common/OptionCard';
import Select from '@/app/components/common/Select';
import Switch from '@/app/components/common/Switch';
import TimeField from '@/app/components/common/TimeField';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError, todayISO } from '@/features/appointments/appointments';
import { api } from '@/lib/axios';
import { dayName, WEEK, type OffPeakPrice, type OffPeakPricesData, type QuietHour } from '../offPeak';

interface FormOffPeakProps {
  isOpen: boolean;
  onClose: () => void;
  onSaved: () => void;
  initialData: OffPeakPrice | null;
  suggestion?: QuietHour | null;
  options: OffPeakPricesData;
}

const empty = { name: '', branchId: '', weekdays: [] as number[], starts: '', ends: '', percent: '', serviceIds: [] as string[], endsOn: '', active: true };

export default function FormOffPeak({ isOpen, onClose, onSaved, initialData, suggestion = null, options }: FormOffPeakProps) {
  const [form, setForm] = useState(empty);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const { branches, services, all_branches: allBranches } = options;
  const onlyBranch = allBranches ? '' : branches[0]?.id ?? '';

  useEffect(() => {
    if (!isOpen) return;
    setError('');
    if (initialData) {
      setForm({
        name: initialData.name,
        branchId: initialData.branch_id ?? '',
        weekdays: initialData.weekdays,
        starts: initialData.starts_local.slice(0, 5),
        ends: initialData.ends_local.slice(0, 5),
        percent: String(initialData.percent),
        serviceIds: initialData.service_ids ?? [],
        endsOn: initialData.ends_on ?? '',
        active: initialData.active,
      });
    } else if (suggestion) {
      setForm({ ...empty, name: `${dayName(suggestion.weekday)} con descuento`, branchId: onlyBranch, weekdays: [suggestion.weekday], starts: suggestion.starts_local, ends: suggestion.ends_local });
    } else {
      setForm({ ...empty, branchId: onlyBranch });
    }
  }, [isOpen, initialData, suggestion, onlyBranch]);

  const set = (changes: Partial<typeof empty>) => setForm((current) => ({ ...current, ...changes }));

  const submit = async (event: React.FormEvent) => {
    event.preventDefault();
    if (form.weekdays.length === 0) return setError('Elige al menos un día.');
    if (!form.starts || !form.ends) return setError('Elige desde y hasta qué hora.');
    if (form.ends <= form.starts) return setError('La hora final tiene que ser después de la hora de inicio.');

    const payload = {
      name: form.name.trim(),
      branch_id: form.branchId || null,
      weekdays: form.weekdays,
      starts_local: form.starts,
      ends_local: form.ends,
      percent: Number(form.percent),
      service_ids: form.serviceIds.length ? form.serviceIds : null,
      ends_on: form.endsOn || null,
      active: form.active,
    };

    try {
      setSaving(true);
      setError('');
      if (initialData) await api.put(`/off-peak-prices/${initialData.id}`, payload);
      else await api.post('/off-peak-prices', payload);
      onSaved();
      onClose();
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar el descuento.'));
    } finally {
      setSaving(false);
    }
  };

  const formId = 'off-peak-form';

  return (
    <FormDrawer isOpen={isOpen} onClose={onClose} title={initialData ? `Editar: ${initialData.name}` : 'Nuevo descuento'} subtitle="Baja el precio solo en los días y horas que elijas" icon={<TrendingDown size={20} />}>
      <div className="flex flex-col h-full justify-between">
        <form id={formId} onSubmit={submit} className="space-y-5 overflow-y-auto flex-1 pr-1 pb-4">
          <div>
            <label className={labelClass} htmlFor="off-peak-name">Nombre *</label>
            <input id="off-peak-name" required maxLength={80} placeholder="Ej. Martes por la mañana" className={inputClass} value={form.name} onChange={(e) => set({ name: e.target.value })} />
          </div>

          <div>
            <span className={labelClass}>Días *</span>
            <div className="flex flex-wrap gap-2" role="group" aria-label="Días">
              {WEEK.map((day) => {
                const chosen = form.weekdays.includes(day.value);
                return (
                  <OptionCard key={day.value} type="button" data-weekday={day.value} aria-label={day.name} aria-pressed={chosen} selected={chosen} onClick={() => set({ weekdays: chosen ? form.weekdays.filter((d) => d !== day.value) : [...form.weekdays, day.value] })} className="min-h-[44px] min-w-[3.25rem] px-3 py-2 rounded-xl border text-sm font-semibold">
                    {day.short}
                  </OptionCard>
                );
              })}
            </div>
          </div>

          <div className="grid grid-cols-2 gap-3">
            <div>
              <label className={labelClass}>Desde las *</label>
              <TimeField ariaLabel="Desde las" value={form.starts} onChange={(starts) => set({ starts })} />
            </div>
            <div>
              <label className={labelClass}>Hasta las *</label>
              <TimeField ariaLabel="Hasta las" value={form.ends} onChange={(ends) => set({ ends })} />
            </div>
          </div>
          <p className="-mt-3 text-xs text-slate-500">Vale para las citas que empiezan dentro de ese rato.</p>

          <div>
            <label className={labelClass} htmlFor="off-peak-percent">Cuánto baja el precio (%) *</label>
            <input id="off-peak-percent" required inputMode="numeric" placeholder="Ej. 15" className={inputClass} value={form.percent} onChange={(e) => set({ percent: e.target.value.replace(/\D/g, '').slice(0, 2) })} />
          </div>

          <div data-off-peak-services>
            <span className={labelClass}>Servicios</span>
            <Select
              ariaLabel="Agregar un servicio"
              placeholder={form.serviceIds.length ? 'Agregar otro servicio' : 'Todos los servicios'}
              options={services.filter((s) => !form.serviceIds.includes(s.id)).map((s) => ({ value: s.id, label: s.name }))}
              value=""
              onChange={(e) => e.target.value && set({ serviceIds: [...form.serviceIds, String(e.target.value)] })}
            />
            {form.serviceIds.length > 0 && (
              <div className="flex flex-wrap gap-2 mt-2">
                {form.serviceIds.map((id) => {
                  const name = services.find((s) => s.id === id)?.name ?? 'Servicio inactivo';
                  return (
                    <span key={id} className="inline-flex items-center gap-1 rounded-full bg-slate-100 px-3 py-1 text-xs font-semibold text-slate-700">
                      {name}
                      <button type="button" aria-label={`Quitar ${name}`} onClick={() => set({ serviceIds: form.serviceIds.filter((x) => x !== id) })} className="text-slate-500 hover:text-rose-600"><X size={12} /></button>
                    </span>
                  );
                })}
              </div>
            )}
            <p className="text-xs text-slate-500 mt-1.5">Sin elegir ninguno, baja el precio de todos.</p>
          </div>

          {branches.length > 1 && (
            <Select
              label="Sede"
              clearable={false}
              value={form.branchId}
              onChange={(e) => set({ branchId: String(e.target.value) })}
              options={[...(allBranches ? [{ value: '', label: 'Todas las sedes' }] : []), ...branches.map((b) => ({ value: b.id, label: b.name }))]}
            />
          )}

          <div>
            <label className={labelClass}>Hasta qué fecha</label>
            <DateField ariaLabel="Hasta qué fecha" placeholder="Sin fecha final" min={todayISO()} value={form.endsOn} onChange={(endsOn) => set({ endsOn })} />
          </div>

          <div className="flex items-center justify-between gap-3 border border-slate-200 rounded-xl px-4 py-3">
            <div>
              <span className="block text-sm font-semibold text-slate-800">Activo</span>
              <span className="block text-xs text-slate-500">Apágalo para dejar de aplicarlo sin borrarlo.</span>
            </div>
            <Switch checked={form.active} onChange={(active) => set({ active })} label="Descuento activo" />
          </div>

          <p className="text-xs text-slate-500">Las citas ya agendadas conservan su precio. Las citas que usan un paquete no cambian de precio.</p>
          <ErrorAlert message={error} />
        </form>
        <DrawerFooter look="modern" onCancel={onClose} form={formId} saving={saving} submitLabel={initialData ? 'Guardar cambios' : 'Crear descuento'} />
      </div>
    </FormDrawer>
  );
}
