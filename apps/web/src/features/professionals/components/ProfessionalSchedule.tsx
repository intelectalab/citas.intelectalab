'use client';

import Button from '@/app/components/common/Button';
import { labelClass } from '@/app/components/ui/forms/styles';
import { useEffect, useState } from 'react';
import { CalendarClock, CalendarOff, Plus, Trash2, X } from 'lucide-react';
import { api } from '@/lib/axios';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import Select from '@/app/components/common/Select';
import DateField from '@/app/components/common/DateField';
import TimeField from '@/app/components/common/TimeField';
import Switch from '@/app/components/common/Switch';
import { AppModal } from '@/app/components/ui/modals/AppModal';

import type { ProfesionalesSchemas } from '@/types/panel';
interface Range {
  starts: string;
  ends: string;
}

type ScheduleRow = ProfesionalesSchemas['ScheduleRow'];

interface Period {
  valid_from: string;
  valid_until: string;
  week: Record<number, Range[]>;
}

type Branch = ProfesionalesSchemas['ScheduleBranch'];

type Block = ProfesionalesSchemas['ProfessionalBlock'];

interface ProfessionalScheduleProps {
  isOpen: boolean;
  onClose: () => void;
  professional: { id: string; display_name: string } | null;
  initialBranchId?: string | null;
}

const DAYS: { weekday: number; label: string }[] = [
  { weekday: 1, label: 'Lunes' },
  { weekday: 2, label: 'Martes' },
  { weekday: 3, label: 'Miércoles' },
  { weekday: 4, label: 'Jueves' },
  { weekday: 5, label: 'Viernes' },
  { weekday: 6, label: 'Sábado' },
  { weekday: 0, label: 'Domingo' },
];

const BLOCK_KINDS = [
  { value: 'vacation', label: 'Vacaciones' },
  { value: 'leave', label: 'Permiso o descanso médico' },
  { value: 'other', label: 'Bloqueo de horario' },
];

const emptyBlock = () => ({ starts_at: '', ends_at: '', reason: '', kind: 'vacation' });

const DEFAULT_RANGE: Range = { starts: '09:00', ends: '18:00' };

const inputClass =
  'text-sm border border-slate-200 rounded-lg px-2.5 py-2 focus:outline-none focus:ring-2 focus:ring-brand/20 focus:border-brand text-slate-800 bg-white';

const MOMENTS: { key: 'starts_at' | 'ends_at'; label: string; time: string }[] = [
  { key: 'starts_at', label: 'Desde', time: '00:00' },
  { key: 'ends_at', label: 'Hasta', time: '23:59' },
];

const emptyWeek = (): Record<number, Range[]> => ({ 0: [], 1: [], 2: [], 3: [], 4: [], 5: [], 6: [] });

const shortDate = (value: string) => value.split('-').reverse().join('/');

const periodLabel = (period: Period) => {
  if (period.valid_from && period.valid_until) return `Del ${shortDate(period.valid_from)} al ${shortDate(period.valid_until)}`;
  if (period.valid_from) return `Desde el ${shortDate(period.valid_from)}`;
  if (period.valid_until) return `Hasta el ${shortDate(period.valid_until)}`;
  return 'Vale siempre';
};

const copyWeek = (week: Record<number, Range[]>) =>
  Object.fromEntries(Object.entries(week).map(([day, ranges]) => [day, ranges.map((range) => ({ ...range }))])) as Record<number, Range[]>;

const formatDateTime = (value: string) =>
  new Date(value).toLocaleString('es-PE', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });

const firstError = (error: any, fallback: string): string => {
  const errors = error?.response?.data?.errors;
  if (errors) {
    const first = Object.values(errors)[0];
    if (Array.isArray(first) && first[0]) return String(first[0]);
  }
  return error?.response?.data?.message || fallback;
};

export default function ProfessionalSchedule({ isOpen, onClose, professional, initialBranchId }: ProfessionalScheduleProps) {
  const [branches, setBranches] = useState<Branch[]>([]);
  const [branchId, setBranchId] = useState('');
  const [rows, setRows] = useState<ScheduleRow[]>([]);
  const [branchHours, setBranchHours] = useState<ProfesionalesSchemas['BranchHourRow'][]>([]);
  const [periods, setPeriods] = useState<Period[]>([{ valid_from: '', valid_until: '', week: emptyWeek() }]);
  const [active, setActive] = useState(0);
  const [periodsReady, setPeriodsReady] = useState(false);
  const week = periods[active]?.week ?? emptyWeek();
  const [blocks, setBlocks] = useState<Block[]>([]);
  const [blockForm, setBlockForm] = useState(emptyBlock);
  const [removing, setRemoving] = useState<Block | null>(null);

  const [loading, setLoading] = useState(false);
  const [saving, setSaving] = useState(false);
  const [addingBlock, setAddingBlock] = useState(false);
  const [error, setError] = useState('');
  const [blockError, setBlockError] = useState('');
  const [saved, setSaved] = useState(false);
  const [outside, setOutside] = useState<ProfesionalesSchemas['OutsideAppointment'][]>([]);
  const [beyondBranch, setBeyondBranch] = useState<string[]>([]);

  const periodsFor = (allRows: ScheduleRow[], branch: string): Period[] => {
    const byKey = new Map<string, Period>();
    allRows
      .filter((row) => row.branch_id === branch)
      .forEach((row) => {
        const key = `${row.valid_from ?? ''}|${row.valid_until ?? ''}`;
        if (!byKey.has(key)) byKey.set(key, { valid_from: row.valid_from ?? '', valid_until: row.valid_until ?? '', week: emptyWeek() });
        byKey.get(key)!.week[row.weekday].push({ starts: row.starts, ends: row.ends });
      });
    const list = Array.from(byKey.values()).sort((a, b) => (a.valid_from || a.valid_until ? 1 : 0) - (b.valid_from || b.valid_until ? 1 : 0) || a.valid_from.localeCompare(b.valid_from));
    return list.length ? list : [{ valid_from: '', valid_until: '', week: emptyWeek() }];
  };

  const showPeriods = (list: Period[]) => {
    setPeriods(list);
    const today = new Date().toLocaleDateString('en-CA');
    const current = list.findIndex((p) => (p.valid_from || p.valid_until) && (!p.valid_from || p.valid_from <= today) && (!p.valid_until || today <= p.valid_until));
    setActive(current >= 0 ? current : 0);
  };

  useEffect(() => {
    if (!isOpen || !professional) return;

    setLoading(true);
    setError('');
    setBlockError('');
    setSaved(false);
    setBlockForm(emptyBlock());

    Promise.all([
      api.get<ProfesionalesSchemas['ProfessionalScheduleData']>(`/professionals/${professional.id}/schedule`),
      api.get<Block[]>('/availability-blocks', { params: { professional_id: professional.id } }),
    ])
      .then(([scheduleRes, blocksRes]) => {
        const branchList: Branch[] = scheduleRes.data.branches ?? [];
        const allRows: ScheduleRow[] = scheduleRes.data.schedules ?? [];
        const firstBranch = branchList.find((b) => b.id === initialBranchId)?.id
          ?? branchList.find((b) => allRows.some((row) => row.branch_id === b.id))?.id
          ?? branchList[0]?.id ?? '';

        setBranches(branchList);
        setRows(allRows);
        setBranchHours(scheduleRes.data.branch_hours ?? []);
        setPeriodsReady(Boolean(scheduleRes.data.periods_ready));
        setBranchId(firstBranch);
        showPeriods(periodsFor(allRows, firstBranch));
        setBlocks(blocksRes.data ?? []);
      })
      .catch((err) => setError(firstError(err, 'No se pudo cargar el horario.')))
      .finally(() => setLoading(false));
  }, [isOpen, professional]);

  const changeBranch = (id: string) => {
    setBranchId(id);
    showPeriods(periodsFor(rows, id));
    setSaved(false);
    setError('');
  };

  const updateDay = (weekday: number, ranges: Range[]) => {
    setPeriods((current) => current.map((period, index) => (index === active ? { ...period, week: { ...period.week, [weekday]: ranges } } : period)));
    setSaved(false);
  };

  const updatePeriod = (changes: Partial<Period>) => {
    setPeriods((current) => current.map((period, index) => (index === active ? { ...period, ...changes } : period)));
    setSaved(false);
  };

  const addPeriod = () => {
    const tomorrow = new Date(Date.now() + 86400000).toLocaleDateString('en-CA');
    setPeriods((current) => [...current, { valid_from: tomorrow, valid_until: '', week: copyWeek(week) }]);
    setActive(periods.length);
    setSaved(false);
  };

  const removePeriod = () => {
    const next = periods.filter((_, index) => index !== active);
    setPeriods(next.length ? next : [{ valid_from: '', valid_until: '', week: emptyWeek() }]);
    setActive(0);
    setSaved(false);
  };

  const toggleDay = (weekday: number, on: boolean) => {
    if (!on) return updateDay(weekday, []);

    const index = DAYS.findIndex((day) => day.weekday === weekday);
    const previous = DAYS.slice(0, index).reverse().find((day) => week[day.weekday].length > 0);
    updateDay(weekday, previous ? week[previous.weekday].map((range) => ({ ...range })) : [{ ...DEFAULT_RANGE }]);
  };

  const addRange = (weekday: number) => {
    const last = week[weekday][week[weekday].length - 1];
    updateDay(weekday, [...week[weekday], { starts: last?.ends ?? DEFAULT_RANGE.starts, ends: '20:00' }]);
  };

  const saveSchedule = async () => {
    if (!professional || !branchId) return;

    try {
      setSaving(true);
      setError('');
      const rangesOf = (target: Record<number, Range[]>) => DAYS.flatMap((day) => target[day.weekday].map((range) => ({ weekday: day.weekday, ...range })));
      const res = await api.put<ProfesionalesSchemas['SavedProfessionalSchedule']>(`/professionals/${professional.id}/schedule`, periodsReady
        ? { branch_id: branchId, periods: periods.map((period) => ({ valid_from: period.valid_from || null, valid_until: period.valid_until || null, ranges: rangesOf(period.week) })) }
        : { branch_id: branchId, ranges: rangesOf(week) });
      setRows(res.data.schedules ?? []);
      showPeriods(periodsFor(res.data.schedules ?? [], branchId));
      setOutside(res.data.outside ?? []);
      setBeyondBranch(res.data.branch_closed ?? []);
      setSaved(true);
    } catch (err) {
      setError(firstError(err, 'No se pudo guardar el horario.'));
    } finally {
      setSaving(false);
    }
  };

  const addBlock = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!professional) return;

    try {
      setAddingBlock(true);
      setBlockError('');
      const res = await api.post<Block>('/availability-blocks', { professional_id: professional.id, ...blockForm });
      setBlocks((current) => [...current, res.data].sort((a, b) => a.starts_at.localeCompare(b.starts_at)));
      setBlockForm(emptyBlock());
    } catch (err) {
      setBlockError(firstError(err, 'No se pudo registrar la ausencia.'));
    } finally {
      setAddingBlock(false);
    }
  };

  const setMoment = (key: 'starts_at' | 'ends_at', part: { day?: string; hour?: string }, fallbackHour: string) => {
    const [day = '', hour = ''] = blockForm[key].split('T');
    const nextDay = part.day ?? (day || new Date().toLocaleDateString('en-CA'));
    setBlockForm({ ...blockForm, [key]: nextDay ? `${nextDay}T${part.hour ?? (hour || fallbackHour)}` : '' });
  };

  const removeBlock = async (id: string) => {
    try {
      setBlockError('');
      await api.delete(`/availability-blocks/${id}`);
      setBlocks((current) => current.filter((block) => block.id !== id));
    } catch (err) {
      setBlockError(firstError(err, 'No se pudo quitar la ausencia.'));
    } finally {
      setRemoving(null);
    }
  };

  return (
    <FormDrawer
      isOpen={isOpen}
      onClose={onClose}
      title={`Horario de ${professional?.display_name ?? ''}`}
      subtitle="Días y horas en que atiende, y sus ausencias"
      icon={<CalendarClock size={20} />}
    >
      {loading ? (
        <p className="text-sm text-slate-500">Cargando horario...</p>
      ) : branches.length === 0 ? (
        <p className="text-sm text-slate-500">{error || 'Tu empresa no tiene sedes activas. Crea una sede para definir horarios.'}</p>
      ) : (
        <div className="space-y-8 pb-4">
          <section className="space-y-4">
            <div className="flex items-end justify-between gap-4">
              <h4 className="text-sm font-extrabold text-brand-ink uppercase tracking-wider">Horario semanal</h4>
              {branches.length === 1 && (
                <span className="px-2.5 py-1 text-xs font-medium bg-slate-100 text-slate-600 rounded-full">{branches[0].name}</span>
              )}
            </div>

            {branches.length > 1 && (
              <Select
                label="Sede"
                value={branchId}
                onChange={(e) => changeBranch(String(e.target.value))}
                options={branches.map((branch) => ({ value: branch.id, label: branch.name }))}
              />
            )}

            {periodsReady && (
              <div className="space-y-3 rounded-xl border border-slate-200 p-4" data-schedule-periods>
                <Select
                  label="Vigencia"
                  clearable={false}
                  value={active}
                  onChange={(e) => setActive(Number(e.target.value))}
                  options={periods.map((period, index) => ({ value: index, label: periodLabel(period) }))}
                  onAdd={addPeriod}
                  addLabel="Nuevo horario desde una fecha"
                />
                {periods[active] && (periods[active].valid_from || periods[active].valid_until || active > 0) ? (
                  <>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                      <div data-period-from>
                        <span className={labelClass}>Desde</span>
                        <DateField ariaLabel="Vigencia: desde" value={periods[active].valid_from} max={periods[active].valid_until || undefined} onChange={(value) => updatePeriod({ valid_from: value })} />
                      </div>
                      <div data-period-until>
                        <span className={labelClass}>Hasta (opcional)</span>
                        <DateField ariaLabel="Vigencia: hasta" value={periods[active].valid_until} min={periods[active].valid_from || undefined} onChange={(value) => updatePeriod({ valid_until: value })} />
                      </div>
                    </div>
                    <div className="flex items-center justify-between gap-3">
                      <span className="text-xs text-slate-500">En estas fechas reemplaza al horario de siempre. Sin «hasta», sigue hasta que lo cambies.</span>
                      <button type="button" onClick={removePeriod} className="shrink-0 text-xs font-semibold text-red-600 hover:text-red-700" data-period-remove>
                        Quitar este horario
                      </button>
                    </div>
                  </>
                ) : (
                  <span className="block text-xs text-slate-500">Vale siempre, salvo en las fechas de otro horario. Usa el «+» si desde una fecha atiende distinto (por ejemplo, «desde el 1 de diciembre, de 9 a 1»).</span>
                )}
              </div>
            )}

            <div className="border border-slate-200 rounded-xl divide-y divide-slate-100">
              {DAYS.map((day) => {
                const ranges = week[day.weekday];
                const isOn = ranges.length > 0;

                return (
                  <div key={day.weekday} className="flex items-start gap-3 px-4 py-3" data-day={day.weekday}>
                    <div className="flex items-center gap-3 w-36 shrink-0 pt-1.5">
                      <Switch checked={isOn} onChange={(on) => toggleDay(day.weekday, on)} label={`Atiende el ${day.label.toLowerCase()}`} />
                      <span className={`text-sm font-semibold ${isOn ? 'text-slate-800' : 'text-slate-500'}`}>{day.label}</span>
                    </div>

                    <div className="flex-1 space-y-2">
                      {(() => {
                        const open = branchHours.filter((h) => h.branch_id === branchId && h.weekday === day.weekday);
                        const elsewhere = rows.filter((r) => r.branch_id !== branchId && r.weekday === day.weekday);
                        const nameOf = (id: string) => branches.find((b) => b.id === id)?.name ?? 'otra sede';
                        return (
                          <div className="flex flex-wrap gap-x-3 gap-y-0.5 text-[11px] text-slate-500" data-day-hints={day.weekday}>
                            <span data-branch-hours>{open.length ? `Sede: ${open.map((h) => `${h.starts}–${h.ends}`).join(', ')}` : branchHours.some((h) => h.branch_id === branchId) ? 'Sede cerrada' : 'La sede no tiene horario fijo'}</span>
                            {elsewhere.length > 0 && (
                              <span data-other-branch className="text-amber-700">En {elsewhere.map((r) => `${nameOf(r.branch_id)} ${r.starts}–${r.ends}`).join(', ')}</span>
                            )}
                          </div>
                        );
                      })()}
                      {!isOn && <span className="block text-sm text-slate-500 pt-1.5">No atiende</span>}

                      {ranges.map((range, index) => (
                        <div key={index} className="flex items-center gap-2">
                          <TimeField
                            size="compact"
                            clearable={false}
                            ariaLabel={`${day.label}: desde`}
                            value={range.starts}
                            onChange={(value) => updateDay(day.weekday, ranges.map((r, i) => (i === index ? { ...r, starts: value } : r)))}
                          />
                          <span className="text-sm text-slate-500">a</span>
                          <TimeField
                            size="compact"
                            clearable={false}
                            ariaLabel={`${day.label}: hasta`}
                            value={range.ends}
                            onChange={(value) => updateDay(day.weekday, ranges.map((r, i) => (i === index ? { ...r, ends: value } : r)))}
                          />
                          {ranges.length > 1 && (
                            <button
                              type="button"
                              title="Quitar tramo"
                              onClick={() => updateDay(day.weekday, ranges.filter((_, i) => i !== index))}
                              className="p-1.5 text-slate-500 hover:text-red-600 hover:bg-red-50 rounded-lg transition-colors"
                            >
                              <X size={15} />
                            </button>
                          )}
                        </div>
                      ))}

                      {isOn && (
                        <button
                          type="button"
                          onClick={() => addRange(day.weekday)}
                          className="flex items-center gap-1 text-xs font-semibold text-brand-accent hover:text-brand-ink transition-colors"
                        >
                          <Plus size={13} /> Agregar tramo
                        </button>
                      )}
                    </div>
                  </div>
                );
              })}
            </div>

            {error && <p className="text-sm text-red-600 bg-red-50 border border-red-100 rounded-lg px-3 py-2">{error}</p>}
            {saved && <p className="text-sm text-emerald-700 bg-emerald-50 border border-emerald-100 rounded-lg px-3 py-2">Horario guardado.</p>}
            {saved && beyondBranch.length > 0 && (
              <div data-schedule-beyond-branch className="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2 space-y-1">
                <p className="font-semibold">Parte de este horario queda fuera del horario de la sede. En esas horas no se podrá agendar.</p>
                <ul className="text-xs space-y-0.5">
                  {beyondBranch.map((line) => <li key={line}>{line}</li>)}
                </ul>
              </div>
            )}
            {saved && outside.length > 0 && (
              <div data-schedule-outside className="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2 space-y-1">
                <p className="font-semibold">{outside.length === 1 ? 'Queda 1 cita por venir fuera del nuevo horario' : `Quedan ${outside.length} citas por venir fuera del nuevo horario`}. Siguen agendadas: reprográmalas o avisa.</p>
                <ul className="text-xs space-y-0.5">
                  {outside.slice(0, 10).map((a) => (
                    <li key={a.id}><span className="font-semibold">{a.code}</span> · {a.starts_at.slice(0, 10).split('-').reverse().join('/')} {a.starts_at.slice(11, 16)}{a.customer ? ` · ${a.customer}` : ''}</li>
                  ))}
                </ul>
              </div>
            )}

            <div className="flex justify-end">
              <Button
                type="button"
                onClick={saveSchedule}
                disabled={saving} variant="classic"
              >
                {saving ? 'Guardando...' : 'Guardar horario'}
              </Button>
            </div>
          </section>

          <section className="space-y-4 pt-6 border-t border-slate-100">
            <div>
              <h4 className="flex items-center gap-2 text-sm font-extrabold text-brand-ink uppercase tracking-wider">
                <CalendarOff size={16} className="text-brand-accent" /> Ausencias
              </h4>
              <p className="text-xs text-slate-500 mt-1">Vacaciones, permisos o cualquier rango en que no atiende aunque su horario lo indique.</p>
            </div>

            {blocks.length === 0 ? (
              <p className="text-sm text-slate-500">No tiene ausencias próximas.</p>
            ) : (
              <ul className="border border-slate-200 rounded-xl divide-y divide-slate-100">
                {blocks.map((block) => (
                  <li key={block.id} className="flex items-center justify-between gap-3 px-4 py-3">
                    <div>
                      <span className="block text-sm font-semibold text-slate-800">{block.reason}</span>
                      {block.kind_label && <span className="block text-xs text-slate-500">{block.kind_label}</span>}
                      <span className="block text-xs text-slate-500">
                        {formatDateTime(block.starts_at)} — {formatDateTime(block.ends_at)}
                      </span>
                    </div>
                    <button
                      type="button"
                      title="Quitar ausencia"
                      onClick={() => setRemoving(block)}
                      className="p-1.5 text-slate-500 hover:text-red-600 hover:bg-red-50 rounded-lg transition-colors"
                    >
                      <Trash2 size={16} />
                    </button>
                  </li>
                ))}
              </ul>
            )}

            <form onSubmit={addBlock} className="space-y-3 p-4 bg-slate-50 border border-slate-200/80 rounded-xl">
              <Select
                label="Tipo"
                value={blockForm.kind}
                onChange={(e) => setBlockForm({ ...blockForm, kind: String(e.target.value) || 'vacation' })}
                options={BLOCK_KINDS}
              />
              {MOMENTS.map((moment) => {
                const [day = '', hour = ''] = blockForm[moment.key].split('T');
                return (
                  <div key={moment.key} data-moment={moment.key}>
                    <span className={labelClass}>{moment.label} *</span>
                    <div className="flex items-center gap-2">
                      <DateField
                        required
                        ariaLabel={`${moment.label}: fecha`}
                        className="flex-1 min-w-0"
                        min={moment.key === 'ends_at' ? blockForm.starts_at.slice(0, 10) || undefined : undefined}
                        value={day}
                        onChange={(value) => setMoment(moment.key, { day: value }, moment.time)}
                      />
                      <TimeField
                        required
                        ariaLabel={`${moment.label}: hora`}
                        className="w-28 shrink-0"
                        value={hour}
                        onChange={(value) => setMoment(moment.key, { hour: value }, moment.time)}
                      />
                    </div>
                  </div>
                );
              })}
              <div>
                <label className={labelClass}>Motivo *</label>
                <input
                  type="text"
                  required
                  maxLength={255}
                  placeholder="Ej. Vacaciones"
                  className={`${inputClass} w-full`}
                  value={blockForm.reason}
                  onChange={(e) => setBlockForm({ ...blockForm, reason: e.target.value })}
                />
              </div>

              {blockError && <p className="text-sm text-red-600 bg-red-50 border border-red-100 rounded-lg px-3 py-2">{blockError}</p>}

              <div className="flex justify-end">
                <button
                  type="submit"
                  disabled={addingBlock}
                  className="px-4 py-2.5 text-sm font-medium border border-slate-200 bg-white rounded-lg text-slate-700 hover:bg-slate-50 transition-colors disabled:opacity-50"
                >
                  {addingBlock ? 'Agregando...' : 'Agregar ausencia'}
                </button>
              </div>
            </form>
          </section>
        </div>
      )}

      <AppModal
        isOpen={Boolean(removing)}
        variant="danger"
        title="Quitar ausencia"
        message={`Se quitará "${removing?.reason ?? ''}". Ese horario volverá a estar disponible para agendar.`}
        confirmText="Sí, quitar"
        cancelText="No, mantenerla"
        onConfirm={() => removing && removeBlock(removing.id)}
        onClose={() => setRemoving(null)}
      />
    </FormDrawer>
  );
}
