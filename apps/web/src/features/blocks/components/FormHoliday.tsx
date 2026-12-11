'use client';

import Button from '@/app/components/common/Button';
import { ErrorAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { useEffect, useState } from 'react';
import { PartyPopper } from 'lucide-react';
import { api } from '@/lib/axios';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import Select from '@/app/components/common/Select';
import DateField from '@/app/components/common/DateField';
import Switch from '@/app/components/common/Switch';
import TimeField from '@/app/components/common/TimeField';
import { apiError, formatDate } from '@/features/appointments/appointments';
import type { Holiday } from '../blocks';
import type { SedesSchemas } from '@/types/panel';

interface FormHolidayProps {
  isOpen: boolean;
  onClose: () => void;
  initialData: Holiday | null;
  branches: { id: string; name: string }[];
  onSaved: () => void;
}

const ALL_BRANCHES = 'all';


export default function FormHoliday({ isOpen, onClose, initialData, branches, onSaved }: FormHolidayProps) {
  const [name, setName] = useState('');
  const [date, setDate] = useState('');
  const [branchId, setBranchId] = useState(ALL_BRANCHES);
  const [closed, setClosed] = useState(true);
  const [halfDay, setHalfDay] = useState(false);
  const [openFrom, setOpenFrom] = useState('08:00');
  const [openUntil, setOpenUntil] = useState('13:00');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [preview, setPreview] = useState<{ count: number; existing: string | null } | null>(null);

  useEffect(() => {
    if (!isOpen) return;

    setError('');
    setName(initialData?.name ?? '');
    setDate(initialData?.date ?? '');
    setBranchId(initialData?.branch_id ?? ALL_BRANCHES);
    setClosed(initialData?.closed ?? true);
    setHalfDay(Boolean(initialData?.open_from));
    setOpenFrom(initialData?.open_from ?? '08:00');
    setOpenUntil(initialData?.open_until ?? '13:00');
  }, [isOpen, initialData]);

  useEffect(() => {
    if (!isOpen || !/^\d{4}-\d{2}-\d{2}$/.test(date)) { setPreview(null); return; }

    const timer = setTimeout(() => {
      api.get<SedesSchemas['HolidayAffected']>('/holidays/affected', { params: { date, branch_id: branchId === ALL_BRANCHES ? undefined : branchId, ignore_id: initialData?.id, ...(halfDay && openFrom && openUntil ? { open_from: openFrom, open_until: openUntil } : {}) } })
        .then((res) => setPreview(res.data))
        .catch(() => setPreview(null));
    }, 300);

    return () => clearTimeout(timer);
  }, [isOpen, date, branchId, initialData, halfDay, openFrom, openUntil]);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();

    const partial = closed && halfDay;
    const payload = { name: name.trim(), date, branch_id: branchId === ALL_BRANCHES ? null : branchId, closed, open_from: partial ? openFrom : null, open_until: partial ? openUntil : null };

    try {
      setSaving(true);
      setError('');
      if (initialData) {
        await api.put(`/holidays/${initialData.id}`, payload);
      } else {
        await api.post('/holidays', payload);
      }
      onSaved();
      onClose();
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar el feriado.'));
    } finally {
      setSaving(false);
    }
  };

  const formId = 'holiday-form';

  return (
    <FormDrawer
      isOpen={isOpen}
      onClose={onClose}
      title={initialData ? `Editar feriado: ${initialData.name}` : 'Agregar feriado'}
      subtitle={initialData ? formatDate(initialData.date) : 'Un día en que la agenda no ofrece horarios'}
      icon={<PartyPopper size={20} />}
    >
      <div className="flex flex-col h-full justify-between">
        <form id={formId} onSubmit={handleSubmit} className="space-y-5 overflow-y-auto flex-1 pr-1 pb-4">
          <div>
            <label className={labelClass} htmlFor="holiday-name">Nombre *</label>
            <input
              id="holiday-name"
              type="text"
              required
              maxLength={150}
              placeholder="Ej. Jueves Santo, aniversario de la empresa"
              className={inputClass}
              value={name}
              onChange={(e) => setName(e.target.value)}
            />
          </div>

          <div>
            <label className={labelClass} htmlFor="holiday-date">Fecha *</label>
            <DateField id="holiday-date" required value={date} onChange={setDate} />
          </div>

          {branches.length > 1 && (
            <Select
              label="¿A qué sedes aplica?"
              value={branchId}
              onChange={(e) => setBranchId(String(e.target.value) || ALL_BRANCHES)}
              options={[{ value: ALL_BRANCHES, label: 'Todas las sedes' }, ...branches.map((b) => ({ value: b.id, label: b.name }))]}
            />
          )}

          <label className="flex items-center justify-between gap-3 px-4 py-3 border border-slate-200 rounded-xl cursor-pointer">
            <span>
              <span className="block text-sm font-semibold text-slate-800">La sede cierra ese día</span>
              <span className="block text-xs text-slate-500" data-closed-hint>
                {!closed
                  ? 'Se atiende con normalidad; el feriado solo se recuerda en la agenda.'
                  : halfDay
                    ? `Solo se atiende de ${openFrom || '--:--'} a ${openUntil || '--:--'}; fuera de esas horas no se puede agendar.`
                    : 'Ese día no se ofrecen horarios ni se puede agendar.'}
              </span>
            </span>
            <Switch checked={closed} onChange={setClosed} label="La sede cierra ese día" />
          </label>

          {closed && (
            <div className="border border-slate-200 rounded-xl px-4 py-3 space-y-3" data-holiday-half-day>
              <label className="flex items-center justify-between gap-3 cursor-pointer">
                <span>
                  <span className="block text-sm font-semibold text-slate-800">Se atiende solo unas horas</span>
                  <span className="block text-xs text-slate-500">Ej.: el 24 de diciembre se atiende hasta la 1 p. m.</span>
                </span>
                <Switch checked={halfDay} onChange={setHalfDay} label="Se atiende solo unas horas" />
              </label>
              {halfDay && (
                <div className="grid grid-cols-2 gap-3">
                  <div>
                    <span className={labelClass}>Desde</span>
                    <TimeField value={openFrom} onChange={setOpenFrom} ariaLabel="Desde qué hora se atiende" required />
                  </div>
                  <div>
                    <span className={labelClass}>Hasta</span>
                    <TimeField value={openUntil} onChange={setOpenUntil} ariaLabel="Hasta qué hora se atiende" required />
                  </div>
                </div>
              )}
            </div>
          )}

          {preview?.existing && (
            <p className="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2" data-holiday-existing>
              Ese día ya tiene un feriado registrado: {preview.existing}.
            </p>
          )}

          {closed && preview && preview.count > 0 && (
            <p className="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2" data-holiday-affected>
              Ese día hay {preview.count} {preview.count === 1 ? 'cita agendada' : 'citas agendadas'}{halfDay ? ' fuera de esas horas' : ''}. Seguirán en la agenda: después de guardar, desde «Citas ese día» puedes reprogramarlas o cancelarlas todas juntas.
            </p>
          )}

          <ErrorAlert message={error} />
        </form>

        <div className="pt-4 border-t border-slate-100 flex items-center justify-end gap-3 bg-white sticky bottom-0 py-3 mt-auto">
          <button
            type="button"
            onClick={onClose}
            className="px-4 py-2.5 text-sm font-medium border border-slate-200 rounded-lg text-slate-600 hover:bg-slate-50 transition-colors"
          >
            Cancelar
          </button>
          <Button
            type="submit"
            form={formId}
            disabled={saving} variant="classic"
          >
            {saving ? 'Guardando...' : initialData ? 'Guardar cambios' : 'Agregar feriado'}
          </Button>
        </div>
      </div>
    </FormDrawer>
  );
}
