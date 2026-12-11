'use client';

import Button from '@/app/components/common/Button';
import { ErrorAlert } from '@/app/components/common/Alert';
import { labelClass } from '@/app/components/ui/forms/styles';
import { useEffect, useState } from 'react';
import { AlertTriangle, Building2, CalendarOff, DoorOpen, UserRound } from 'lucide-react';
import { api } from '@/lib/axios';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import Select from '@/app/components/common/Select';
import DateField from '@/app/components/common/DateField';
import TimeField from '@/app/components/common/TimeField';
import Switch from '@/app/components/common/Switch';
import { useVocabulary } from '@/hooks/useVocabulary';
import { addDays, apiError, dateOf, formatDateTime, timeOf, todayISO } from '@/features/appointments/appointments';
import { isAllDay, type AffectedAppointment, type Block, type BlockKind, type BlockOptions } from '../blocks';
import type { SedesSchemas } from '@/types/panel';

interface FormBlockProps {
  isOpen: boolean;
  onClose: () => void;
  initialData: Block | null;
  options: BlockOptions | null;
  onSaved: () => void;
  preset?: { date?: string; time?: string; professional_id?: string; branch_id?: string; room_id?: string; scope?: 'room' } | null;
}

const ALL_BRANCHES = 'all';

const inputClass =
  'w-full text-sm border border-slate-200 rounded-lg px-3 py-2.5 focus:outline-none focus:ring-2 focus:ring-brand/20 focus:border-brand text-slate-800 bg-white';

const emptyForm = () => ({
  scope: 'professional' as 'professional' | 'branch' | 'room',
  professional_id: '',
  room_id: '',
  branch_id: '',
  kind: 'vacation' as BlockKind,
  allDay: true,
  startDate: todayISO(),
  endDate: todayISO(),
  startTime: '09:00',
  endTime: '13:00',
  reason: '',
  repeat: false,
  repeatUntil: '',
  repeatEvery: '1',
  repeatDays: [] as number[],
});

const REPEAT_DAYS = [
  { day: 1, label: 'Lu' }, { day: 2, label: 'Ma' }, { day: 3, label: 'Mi' }, { day: 4, label: 'Ju' },
  { day: 5, label: 'Vi' }, { day: 6, label: 'Sá' }, { day: 0, label: 'Do' },
];

const weekdayOf = (date: string) => new Date(`${date}T12:00:00`).getDay();

export default function FormBlock({ isOpen, onClose, initialData, options, onSaved, preset = null }: FormBlockProps) {
  const vocab = useVocabulary();
  const [form, setForm] = useState(emptyForm);
  const [affected, setAffected] = useState<AffectedAppointment[]>([]);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  const branches = options?.branches ?? [];
  const professionals = options?.professionals ?? [];
  const canBlockBranch = Boolean(options?.can_block_branch);
  const rooms = options?.rooms ?? [];
  const canBlockRoom = canBlockBranch && rooms.length > 0;
  const kinds = (form.scope === 'professional' ? options?.professional_kinds : options?.branch_kinds) ?? [];

  useEffect(() => {
    if (!isOpen) return;

    setError('');
    setAffected([]);

    if (initialData) {
      const allDay = isAllDay(initialData);
      setForm({
        scope: initialData.scope,
        professional_id: initialData.professional_id ?? '',
        room_id: initialData.room_id ?? '',
        branch_id: initialData.branch_id ?? '',
        kind: initialData.kind,
        allDay,
        startDate: dateOf(initialData.starts_at),
        endDate: allDay ? addDays(dateOf(initialData.ends_at), -1) : dateOf(initialData.ends_at),
        startTime: allDay ? '09:00' : timeOf(initialData.starts_at),
        endTime: allDay ? '13:00' : timeOf(initialData.ends_at),
        reason: initialData.reason ?? '',
        repeat: false,
        repeatUntil: '',
        repeatEvery: '1',
        repeatDays: [],
      });
      return;
    }

    const start = preset?.time && preset.time < '23:00' ? preset.time : '09:00';
    const end = `${String(Math.min(23, Number(start.slice(0, 2)) + 1)).padStart(2, '0')}:${start.slice(3, 5)}`;
    const asRoom = Boolean(preset?.room_id || (preset?.scope === 'room' && canBlockRoom));
    const branchRooms = rooms.filter((r) => r.kind === 'room' && (!preset?.branch_id || r.branch_id === preset.branch_id));
    const onlyRoom = asRoom && branchRooms.length === 1 ? branchRooms[0].id : '';
    setForm({
      ...emptyForm(),
      ...(asRoom ? { scope: 'room' as const, kind: 'room' as BlockKind } : {}),
      professional_id: preset?.professional_id ?? (professionals.length === 1 ? professionals[0].id : ''),
      room_id: preset?.room_id ?? onlyRoom,
      branch_id: preset?.branch_id ?? (branches.length === 1 ? branches[0].id : ''),
      ...(preset?.date ? { startDate: preset.date, endDate: preset.date, allDay: !preset.time, startTime: start, endTime: end, ...(asRoom ? {} : { kind: 'other' as BlockKind }) } : {}),
    });
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isOpen, initialData]);

  const set = (changes: Partial<ReturnType<typeof emptyForm>>) => setForm((current) => ({ ...current, ...changes }));

  const changeScope = (scope: 'professional' | 'branch' | 'room') => {
    if (scope === form.scope) return;
    set({ scope, kind: scope === 'professional' ? 'vacation' : scope === 'room' ? 'room' : 'closure' });
  };

  const startsAt = form.allDay ? `${form.startDate}T00:00` : `${form.startDate}T${form.startTime}`;
  const endsAt = form.allDay ? `${addDays(form.endDate || form.startDate, 1)}T00:00` : `${form.endDate}T${form.endTime}`;
  const datesReady = Boolean(form.startDate && form.endDate && (form.allDay || (form.startTime && form.endTime)));
  const rangeValid = datesReady && endsAt > startsAt;
  const repeating = !initialData && form.scope !== 'room' && form.repeat;

  const targetBranches = form.branch_id === ALL_BRANCHES ? branches.map((b) => b.id) : form.branch_id ? [form.branch_id] : [];
  const targetReady = form.scope === 'professional' ? Boolean(form.professional_id) : form.scope === 'room' ? Boolean(form.room_id) : targetBranches.length > 0;
  const targetKey = form.scope === 'professional' ? form.professional_id : form.scope === 'room' ? form.room_id : targetBranches.join(',');

  useEffect(() => {
    if (!isOpen || !targetReady || !rangeValid) {
      setAffected([]);
      return;
    }

    let cancelled = false;
    const timer = setTimeout(() => {
      const targets = form.scope === 'professional'
        ? [{ professional_id: form.professional_id }]
        : form.scope === 'room'
          ? [{ room_id: form.room_id }]
          : targetKey.split(',').map((branch_id) => ({ branch_id }));

      Promise.all(targets.map((target) => api.get<SedesSchemas['AffectedAppointment'][]>('/availability-blocks/affected', { params: { ...target, starts_at: startsAt, ends_at: endsAt } })))
        .then((responses) => {
          if (cancelled) return;
          const list: AffectedAppointment[] = responses.flatMap((res) => res.data ?? []);
          setAffected(list.sort((a, b) => a.starts_at.localeCompare(b.starts_at)));
        })
        .catch(() => { if (!cancelled) setAffected([]); });
    }, 350);

    return () => { cancelled = true; clearTimeout(timer); };
  }, [isOpen, form.scope, form.professional_id, targetKey, targetReady, rangeValid, startsAt, endsAt]);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();

    if (!targetReady) {
      setError(form.scope === 'professional' ? 'Elige a quién se bloquea la agenda.' : form.scope === 'room' ? 'Elige la sala o el equipo.' : 'Elige la sede.');
      return;
    }
    if (!rangeValid) {
      setError('La fecha de fin debe ser posterior a la de inicio.');
      return;
    }

    if (repeating && !form.repeatUntil) {
      setError('Indica hasta qué fecha se repite.');
      return;
    }

    const repeat = repeating
      ? { repeat_until: form.repeatUntil, repeat_every: Number(form.repeatEvery), repeat_days: form.repeatDays.length ? form.repeatDays : [weekdayOf(form.startDate)] }
      : {};
    const base = form.scope === 'room'
      ? { starts_at: startsAt, ends_at: endsAt, reason: form.reason.trim() }
      : { starts_at: startsAt, ends_at: endsAt, kind: form.kind, reason: form.reason.trim(), ...repeat };

    try {
      setSaving(true);
      setError('');

      if (initialData) {
        await api.put(`/availability-blocks/${initialData.id}`, {
          ...base,
          ...(form.scope === 'professional' ? { professional_id: form.professional_id } : form.scope === 'room' ? { room_id: form.room_id } : { branch_id: targetBranches[0] }),
        });
      } else if (form.scope === 'professional') {
        await api.post('/availability-blocks', { ...base, professional_id: form.professional_id });
      } else if (form.scope === 'room') {
        await api.post('/availability-blocks', { ...base, room_id: form.room_id });
      } else {
        await Promise.all(targetBranches.map((branch_id) => api.post('/availability-blocks', { ...base, branch_id })));
      }

      onSaved();
      onClose();
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar el bloqueo.'));
    } finally {
      setSaving(false);
    }
  };

  const formId = 'block-form';
  const toggleDay = (day: number) => set({ repeatDays: form.repeatDays.includes(day) ? form.repeatDays.filter((d) => d !== day) : [...form.repeatDays, day] });
  const shownDays = form.repeatDays.length ? form.repeatDays : form.startDate ? [weekdayOf(form.startDate)] : [];
  const who = initialData?.professional?.display_name ?? initialData?.room?.name ?? initialData?.branch?.name ?? '';

  const scopeButton = (scope: 'professional' | 'branch' | 'room', label: string, hint: string, icon: React.ReactNode) => {
    const isOn = form.scope === scope;

    return (
      <button
        type="button"
        data-scope={scope}
        aria-pressed={isOn}
        onClick={() => changeScope(scope)}
        className={`flex items-start gap-3 p-3.5 text-left border rounded-xl transition-colors ${
          isOn ? 'border-brand bg-blue-50 ring-2 ring-brand/10' : 'border-slate-200 bg-white hover:border-slate-300'
        }`}
      >
        <span className={`p-2 rounded-lg shrink-0 ${isOn ? 'bg-white text-brand-ink' : 'bg-slate-100 text-slate-600'}`}>{icon}</span>
        <span>
          <span className={`block text-sm font-bold ${isOn ? 'text-brand-ink' : 'text-slate-700'}`}>{label}</span>
          <span className="block text-xs text-slate-500">{hint}</span>
        </span>
      </button>
    );
  };

  return (
    <FormDrawer
      isOpen={isOpen}
      onClose={onClose}
      title={initialData ? `Editar bloqueo: ${who}` : 'Nuevo bloqueo'}
      subtitle={initialData ? initialData.kind_label : 'Un rango en el que no se agenda'}
      icon={<CalendarOff size={20} />}
    >
      <div className="flex flex-col h-full justify-between">
        <form id={formId} onSubmit={handleSubmit} className="space-y-6 overflow-y-auto flex-1 pr-1 pb-4">
          <div>
            <span className={labelClass}>¿A quién aplica?</span>
            {initialData || !canBlockBranch ? (
              <p className="text-sm font-semibold text-slate-800" data-target>
                {form.scope === 'professional'
                  ? professionals.find((p) => p.id === form.professional_id)?.display_name ?? who
                  : form.scope === 'room' ? who : `Toda la sede · ${who}`}
              </p>
            ) : (
              <div className={`grid grid-cols-1 gap-3 ${canBlockRoom ? 'sm:grid-cols-3' : 'sm:grid-cols-2'}`}>
                {scopeButton('professional', vocab.pro, 'Vacaciones, permisos, reuniones', <UserRound size={18} />)}
                {canBlockRoom && scopeButton('room', 'Una sala o equipo', 'Mantenimiento o avería', <DoorOpen size={18} />)}
                {scopeButton('branch', 'Toda la sede', 'Cierres y mantenimiento', <Building2 size={18} />)}
              </div>
            )}
          </div>

          {!initialData && form.scope === 'professional' && professionals.length > 1 && (
            <Select
              label={vocab.pro}
              placeholder="Elige a quién..."
              value={form.professional_id}
              onChange={(e) => set({ professional_id: String(e.target.value) })}
              options={professionals.map((p) => ({ value: p.id, label: p.display_name }))}
            />
          )}

          {form.scope === 'room' && (
            <Select
              label="Sala o equipo"
              placeholder="Elige cuál..."
              value={form.room_id}
              onChange={(e) => set({ room_id: String(e.target.value) })}
              options={rooms.map((r) => ({ value: r.id, label: `${r.kind === 'equipment' ? `Equipo: ${r.name}${r.parent_name ? ` (en ${r.parent_name})` : ''}` : `Sala: ${r.name}`}${branches.length > 1 ? ` · ${r.branch_name}` : ''}` }))}
            />
          )}

          {!initialData && form.scope === 'branch' && branches.length > 1 && (
            <Select
              label="Sede"
              placeholder="Elige la sede..."
              value={form.branch_id}
              onChange={(e) => set({ branch_id: String(e.target.value) })}
              options={[{ value: ALL_BRANCHES, label: 'Todas las sedes' }, ...branches.map((b) => ({ value: b.id, label: b.name }))]}
            />
          )}

          {form.scope === 'room' ? (
            <p className="text-xs text-slate-500" data-kind-hint>Mientras dure, nadie puede agendar en esa sala. Si es un equipo, se bloquea la sala donde está.</p>
          ) : (
          <div>
            <span className={labelClass}>Tipo</span>
            <div className="flex flex-wrap gap-2">
              {kinds.map((kind) => (
                <button
                  key={kind.key}
                  type="button"
                  data-kind={kind.key}
                  aria-pressed={form.kind === kind.key}
                  onClick={() => set({ kind: kind.key })}
                  className={`px-3.5 py-2 text-sm font-medium border rounded-full transition-colors ${
                    form.kind === kind.key
                      ? 'border-brand bg-brand text-white'
                      : 'border-slate-200 bg-white text-slate-600 hover:border-slate-300'
                  }`}
                >
                  {kind.label}
                </button>
              ))}
            </div>
            <p className="text-xs text-slate-500 mt-2" data-kind-hint>
              {form.kind === 'other'
                ? 'Para reuniones, capacitaciones o mantenimiento. El administrador puede agendar encima indicando un motivo.'
                : 'Nadie puede agendar dentro de este rango.'}
            </p>
          </div>
          )}

          <div className="space-y-3">
            <label className="flex items-center justify-between gap-3 px-4 py-3 border border-slate-200 rounded-xl cursor-pointer">
              <span>
                <span className="block text-sm font-semibold text-slate-800">Días completos</span>
                <span className="block text-xs text-slate-500">Apágalo para bloquear solo unas horas.</span>
              </span>
              <Switch checked={form.allDay} onChange={(allDay) => set({ allDay })} label="Bloquear días completos" />
            </label>

            <div className="grid grid-cols-2 gap-3">
              <div>
                <label className={labelClass} htmlFor="block-start-date">Desde *</label>
                <DateField
                  id="block-start-date"
                  required
                  value={form.startDate}
                  onChange={(value) => set({ startDate: value, endDate: form.endDate < value ? value : form.endDate })}
                />
              </div>
              <div>
                <label className={labelClass} htmlFor="block-end-date">Hasta *</label>
                <DateField
                  id="block-end-date"
                  required
                  min={form.startDate}
                  align="right"
                  value={form.endDate}
                  onChange={(value) => set({ endDate: value })}
                />
              </div>

              {!form.allDay && (
                <>
                  <div>
                    <label className={labelClass} htmlFor="block-start-time">Hora de inicio *</label>
                    <TimeField id="block-start-time" required value={form.startTime} onChange={(value) => set({ startTime: value })} />
                  </div>
                  <div>
                    <label className={labelClass} htmlFor="block-end-time">Hora de fin *</label>
                    <TimeField id="block-end-time" required value={form.endTime} onChange={(value) => set({ endTime: value })} />
                  </div>
                </>
              )}
            </div>
          </div>

          {!initialData && form.scope !== 'room' && (
            <div className="border border-slate-200 rounded-xl px-4 py-3 space-y-3" data-block-repeat>
              <label className="flex items-center justify-between gap-3 cursor-pointer">
                <span>
                  <span className="block text-sm font-semibold text-slate-800">Se repite cada semana</span>
                  <span className="block text-xs text-slate-500">Ej.: reunión de equipo todos los lunes de 8 a 9.</span>
                </span>
                <Switch checked={form.repeat} onChange={(repeat) => set({ repeat, endDate: repeat ? form.startDate : form.endDate, repeatUntil: form.repeatUntil || addDays(form.startDate || todayISO(), 84) })} label="Se repite cada semana" />
              </label>
              {form.repeat && (
                <>
                  <div>
                    <span className={labelClass}>Días</span>
                    <div className="flex flex-wrap gap-1.5">
                      {REPEAT_DAYS.map((d) => (
                        <button
                          key={d.day}
                          type="button"
                          data-repeat-day={d.day}
                          aria-pressed={shownDays.includes(d.day)}
                          onClick={() => toggleDay(d.day)}
                          className={`w-10 py-1.5 text-xs font-semibold border rounded-lg transition-colors ${shownDays.includes(d.day) ? 'border-brand bg-brand text-white' : 'border-slate-200 bg-white text-slate-600 hover:border-slate-300'}`}
                        >
                          {d.label}
                        </button>
                      ))}
                    </div>
                  </div>
                  <div className="grid grid-cols-2 gap-3">
                    <Select
                      label="Cada"
                      value={form.repeatEvery}
                      onChange={(e) => set({ repeatEvery: String(e.target.value) || '1' })}
                      options={[{ value: '1', label: 'Cada semana' }, { value: '2', label: 'Cada 2 semanas' }, { value: '3', label: 'Cada 3 semanas' }, { value: '4', label: 'Cada 4 semanas' }]}
                    />
                    <div>
                      <label className={labelClass} htmlFor="block-repeat-until">Hasta el *</label>
                      <DateField id="block-repeat-until" required min={form.startDate} align="right" value={form.repeatUntil} onChange={(value) => set({ repeatUntil: value })} />
                    </div>
                  </div>
                  <p className="text-xs text-slate-500">Cada fecha queda como un bloqueo aparte: puedes cambiar o borrar una sola, o todas las siguientes. Cada bloqueo dura como máximo un día.</p>
                </>
              )}
            </div>
          )}

          <div>
            <label className={labelClass} htmlFor="block-reason">Motivo *</label>
            <input
              id="block-reason"
              type="text"
              required
              maxLength={255}
              placeholder={form.scope === 'branch' ? 'Ej. Fumigación' : form.scope === 'room' ? 'Ej. Cambio del sillón' : 'Ej. Vacaciones de verano'}
              className={inputClass}
              value={form.reason}
              onChange={(e) => set({ reason: e.target.value })}
            />
            <p className="text-xs text-slate-500 mt-1.5">Se muestra en la agenda sobre las horas bloqueadas.</p>
          </div>

          {affected.length > 0 && (
            <div className="border border-amber-200 bg-amber-50 rounded-xl p-4 space-y-3" data-affected={affected.length}>
              <p className="flex items-start gap-2 text-sm font-semibold text-amber-800">
                <AlertTriangle size={16} className="mt-0.5 shrink-0" />
                <span>
                  {affected.length === 1 ? 'Hay 1 cita dentro de este rango.' : `Hay ${affected.length} citas dentro de este rango.`}{' '}
                  <span className="font-normal">El bloqueo no las mueve ni las cancela: después de guardar, reprográmalas desde la lista.</span>
                </span>
              </p>
              <ul className="divide-y divide-amber-200/70">
                {affected.slice(0, 8).map((a) => (
                  <li key={a.id} className="py-2 text-xs text-amber-800 flex items-center justify-between gap-3">
                    <span>
                      <span className="font-mono font-bold">{a.code}</span> · {a.customer ?? '—'}{a.package && <span data-affected-package className="ml-1.5 px-1.5 py-0.5 text-[10px] font-bold rounded bg-brand-soft/25 text-brand-ink">Paquete {a.package}</span>}
                      <span className="block opacity-80">{a.service}{a.professional ? ` · ${a.professional}` : ''}</span>
                    </span>
                    <span className="whitespace-nowrap">{formatDateTime(a.starts_at)}</span>
                  </li>
                ))}
              </ul>
              {affected.length > 8 && <p className="text-xs text-amber-800">y {affected.length - 8} más.</p>}
            </div>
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
            {saving ? 'Guardando...' : initialData ? 'Guardar cambios' : 'Registrar bloqueo'}
          </Button>
        </div>
      </div>
    </FormDrawer>
  );
}
