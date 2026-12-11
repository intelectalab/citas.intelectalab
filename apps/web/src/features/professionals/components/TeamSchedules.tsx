'use client';

import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import Link from 'next/link';
import { AlertTriangle, CalendarOff, ChevronLeft, ChevronRight, Clock, Loader2, MoveHorizontal, Pencil, Store, Users } from 'lucide-react';
import { api } from '@/lib/axios';
import { useVocabulary } from '@/hooks/useVocabulary';
import { addDays, apiError, formatDate, fromMinutes, todayISO, toMinutes } from '@/features/appointments/appointments';
import { WEEK } from '@/features/branches/branches';
import ProfessionalSchedule from './ProfessionalSchedule';
import { ProfessionalLink } from '@/app/components/common/PersonLink';

import type { ProfesionalesSchemas } from '@/types/panel';
type Range = ProfesionalesSchemas['TeamRange'];
type Member = ProfesionalesSchemas['TeamMember'];
type BranchSchedule = ProfesionalesSchemas['TeamBranchSchedule'];
type TeamData = ProfesionalesSchemas['TeamSchedules'];

const card = 'bg-white rounded-2xl border border-slate-200/80 shadow-xs';

const STEP = 15;

type Grab = { id: string; weekday: number; mode: 'start' | 'end' | 'move'; startX: number; width: number; starts: number; ends: number };

const TONES = [
  { bar: 'bg-sky-400', soft: 'bg-sky-50 text-sky-700' },
  { bar: 'bg-emerald-400', soft: 'bg-emerald-50 text-emerald-700' },
  { bar: 'bg-violet-400', soft: 'bg-violet-50 text-violet-700' },
  { bar: 'bg-amber-400', soft: 'bg-amber-50 text-amber-700' },
  { bar: 'bg-rose-400', soft: 'bg-rose-50 text-rose-700' },
  { bar: 'bg-teal-400', soft: 'bg-teal-50 text-teal-700' },
];

const initials = (name: string) =>
  name.replace(/^(Dra?|Ps|Lic|Tec)\.\s+/i, '').split(' ').filter(Boolean).slice(0, 2).map((part) => part[0]).join('').toUpperCase();

const mondayOf = (date: string) => addDays(date, -((new Date(`${date}T12:00:00`).getDay() + 6) % 7));

const hoursLabel = (minutes: number) => {
  const hours = minutes / 60;
  return `${Number.isInteger(hours) ? hours : hours.toFixed(1)} h`;
};

export default function TeamSchedules() {
  const vocab = useVocabulary();
  const [data, setData] = useState<TeamData | null>(null);
  const [error, setError] = useState('');
  const [branchId, setBranchId] = useState<string | null>(null);
  const [editing, setEditing] = useState<{ id: string; display_name: string } | null>(null);
  const [gridEdit, setGridEdit] = useState(false);
  const grab = useRef<Grab | null>(null);
  const [preview, setPreview] = useState<{ id: string; starts: number; ends: number } | null>(null);
  const [saving, setSaving] = useState('');
  const [notice, setNotice] = useState('');
  const [week, setWeek] = useState<string | null>(null);

  const load = useCallback(() => {
    api.get<TeamData>('/schedules', { params: week ? { week } : undefined })
      .then((res) => {
        setData(res.data);
        setBranchId((current) => (res.data.branches.some((b) => b.id === current) ? current : res.data.branches[0]?.id ?? null));
        setError('');
      })
      .catch((err) => setError(apiError(err, 'No se pudieron cargar los horarios.')));
  }, [week]);

  useEffect(() => { load(); }, [load]);

  const branch = data?.branches.find((b) => b.id === branchId) ?? null;

  const [from, to] = useMemo(() => {
    if (!branch) return [8 * 60, 20 * 60];
    const points = [
      ...branch.professionals.flatMap((p) => p.ranges.flatMap((r) => [toMinutes(r.starts), toMinutes(r.ends)])),
      ...Object.values(branch.hours).flat().flatMap((h) => [toMinutes(h.opens), toMinutes(h.closes)]),
    ];
    if (points.length === 0) return [8 * 60, 20 * 60];
    return [Math.floor(Math.min(...points) / 60) * 60, Math.ceil(Math.max(...points) / 60) * 60];
  }, [branch]);

  const left = (time: string) => `${((toMinutes(time) - from) * 100) / (to - from)}%`;
  const width = (starts: string, ends: string) => `${((toMinutes(ends) - toMinutes(starts)) * 100) / (to - from)}%`;
  const today = new Date().getDay();
  const weekInfo = week ? branch?.week ?? null : null;
  const isToday = (weekday: number) => (weekInfo ? weekInfo.days.find((d) => d.weekday === weekday)?.date === todayISO() : weekday === today);
  const dayOf = (weekday: number) => weekInfo?.days.find((d) => d.weekday === weekday) ?? null;
  const absencesOf = (personId: string, weekday: number) => (weekInfo?.absences ?? []).filter((a) => a.weekday === weekday && (a.professional_id === personId || a.professional_id === null));

  const shifted = (state: Grab, clientX: number) => {
    const delta = Math.round((((clientX - state.startX) / Math.max(1, state.width)) * (to - from)) / STEP) * STEP;
    const length = state.ends - state.starts;
    if (state.mode === 'start') return { starts: Math.max(from, Math.min(state.ends - STEP, state.starts + delta)), ends: state.ends };
    if (state.mode === 'end') return { starts: state.starts, ends: Math.min(to, Math.max(state.starts + STEP, state.ends + delta)) };
    const starts = Math.max(from, Math.min(to - length, state.starts + delta));
    return { starts, ends: starts + length };
  };

  const startGrab = (range: Range, mode: Grab['mode'], event: React.PointerEvent<HTMLElement>) => {
    if (saving) return;
    event.preventDefault();
    event.stopPropagation();
    const track = (event.currentTarget.closest('[data-track]') as HTMLElement | null)?.getBoundingClientRect();
    (event.currentTarget as HTMLElement).setPointerCapture(event.pointerId);
    grab.current = { id: range.id, weekday: range.weekday, mode, startX: event.clientX, width: track?.width ?? 1, starts: toMinutes(range.starts), ends: toMinutes(range.ends) };
    setPreview({ id: range.id, starts: toMinutes(range.starts), ends: toMinutes(range.ends) });
    setNotice('');
    setError('');
  };

  const moveGrab = (event: React.PointerEvent<HTMLElement>) => {
    const state = grab.current;
    if (!state) return;
    const next = shifted(state, event.clientX);
    setPreview((current) => (current && current.starts === next.starts && current.ends === next.ends ? current : { id: state.id, ...next }));
  };

  const endGrab = async (event: React.PointerEvent<HTMLElement>) => {
    const state = grab.current;
    if (!state) return;
    grab.current = null;
    const next = shifted(state, event.clientX);
    if (next.starts === state.starts && next.ends === state.ends) {
      setPreview(null);
      return;
    }
    try {
      setSaving(state.id);
      const res = await api.patch<{ outside: { id: string }[]; branch_closed: string[] }>(`/schedules/${state.id}`, { weekday: state.weekday, starts: fromMinutes(next.starts), ends: fromMinutes(next.ends) });
      const warnings = [
        res.data.branch_closed.length ? `Ojo: ${res.data.branch_closed.join('; ')}.` : '',
        res.data.outside.length ? `${res.data.outside.length === 1 ? 'Hay 1 cita' : `Hay ${res.data.outside.length} citas`} que ahora quedan fuera de su horario: revísalas en la agenda.` : '',
      ].filter(Boolean).join(' ');
      setNotice(`Tramo cambiado a ${fromMinutes(next.starts)}–${fromMinutes(next.ends)}.${warnings ? ` ${warnings}` : ''}`);
    } catch (err) {
      setError(apiError(err, 'No se pudo cambiar el tramo.'));
    } finally {
      setSaving('');
      setPreview(null);
      load();
    }
  };

  const cancelGrab = () => {
    grab.current = null;
    setPreview(null);
  };

  if (!data) {
    return error
      ? <p role="alert" className="text-sm text-red-600">{error}</p>
      : <div className="min-h-[50vh] flex items-center justify-center"><Loader2 className="w-8 h-8 text-brand-accent animate-spin" /></div>;
  }

  const stats = branch ? [
    { id: 'people', title: `${vocab.pros} en la sede`, value: branch.professionals.length, icon: <Users size={18} /> },
    { id: 'hours', title: 'Horas de atención por semana', value: hoursLabel(branch.professionals.reduce((sum, p) => sum + p.weekly_minutes, 0)), icon: <Clock size={18} /> },
    weekInfo
      ? { id: 'absences', title: 'Días con ausencias', value: new Set(weekInfo.absences.map((a) => `${a.professional_id ?? 'sede'}|${a.weekday}`)).size, icon: <CalendarOff size={18} /> }
      : { id: 'today', title: 'Atienden hoy', value: branch.professionals.filter((p) => p.ranges.some((r) => r.weekday === today)).length, icon: <Store size={18} /> },
  ] : [];

  return (
    <div className="space-y-5 pb-8 font-sans" data-team-schedules>
      <div className="flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 className="text-2xl font-black text-brand-ink tracking-tight">Horarios del equipo</h1>
          <p className="text-sm text-slate-500 font-medium">Quién atiende cada día y a qué hora. Una persona atiende en una sede cuando tiene horario ahí.</p>
        </div>
        <div className="flex flex-wrap items-center gap-3">
          {data.can_edit && !week && branch && branch.professionals.length > 0 && (
            <button
              type="button"
              data-grid-edit
              aria-pressed={gridEdit}
              onClick={() => { setGridEdit((value) => !value); setNotice(''); }}
              className={`flex items-center gap-2 px-3.5 py-2 rounded-xl text-sm font-semibold border transition-colors ${gridEdit ? 'bg-brand border-brand text-white shadow-sm' : 'bg-white border-slate-200 text-slate-700 hover:bg-slate-50'}`}
            >
              <MoveHorizontal size={15} /> {gridEdit ? 'Listo' : 'Editar en la grilla'}
            </button>
          )}
          <Link href="/professionals" className="text-sm font-bold text-brand-accent hover:text-brand-ink transition-colors">Ver {vocab.pros.toLowerCase()}</Link>
        </div>
      </div>

      <ErrorAlert message={data ? error : ''} />
      <SuccessAlert message={notice} />
      {gridEdit && (
        <p className="text-xs text-slate-600 bg-slate-100 border border-slate-200/70 rounded-xl px-4 py-3" data-grid-help>
          Arrastra los bordes de un tramo para que empiece o termine antes o después, o arrástralo entero para moverlo. Se guarda al soltar. Para cambiar de día o agregar tramos usa el lápiz.
        </p>
      )}

      <div className="flex flex-wrap items-center gap-2" data-week-picker>
        <button
          type="button"
          data-week-mode="template"
          onClick={() => setWeek(null)}
          className={`px-3.5 py-2 rounded-xl text-sm font-semibold border transition-colors ${week === null ? 'bg-brand border-brand text-white shadow-sm' : 'bg-white border-slate-200 text-slate-600 hover:border-slate-300'}`}
        >
          Semana tipo
        </button>
        <button
          type="button"
          data-week-mode="dated"
          onClick={() => { setGridEdit(false); setWeek((current) => current ?? mondayOf(todayISO())); }}
          className={`px-3.5 py-2 rounded-xl text-sm font-semibold border transition-colors ${week !== null ? 'bg-brand border-brand text-white shadow-sm' : 'bg-white border-slate-200 text-slate-600 hover:border-slate-300'}`}
        >
          Por fechas
        </button>
        {week && (
          <div className="flex items-center gap-1" data-week-nav>
            <button type="button" aria-label="Semana anterior" onClick={() => setWeek(addDays(week, -7))} className="p-2 rounded-lg border border-slate-200 bg-white text-slate-600 hover:bg-slate-50"><ChevronLeft size={16} /></button>
            <span className="px-2 text-sm font-semibold text-slate-700" data-week-label>
              {formatDate(week, { day: 'numeric', month: 'short' })} al {formatDate(addDays(week, 6), { day: 'numeric', month: 'short', year: 'numeric' })}
            </span>
            <button type="button" aria-label="Semana siguiente" onClick={() => setWeek(addDays(week, 7))} className="p-2 rounded-lg border border-slate-200 bg-white text-slate-600 hover:bg-slate-50"><ChevronRight size={16} /></button>
            {week !== mondayOf(todayISO()) && <button type="button" onClick={() => setWeek(mondayOf(todayISO()))} className="px-2 text-sm font-semibold text-brand-accent hover:text-brand-ink">Esta semana</button>}
          </div>
        )}
      </div>

      {data.branches.length > 1 && (
        <div className="flex flex-wrap gap-2" data-branch-tabs>
          {data.branches.map((item) => (
            <button
              key={item.id}
              type="button"
              data-branch={item.id}
              onClick={() => setBranchId(item.id)}
              className={`flex items-center gap-2 px-3.5 py-2 rounded-xl text-sm font-semibold border transition-colors ${
                item.id === branchId ? 'bg-brand border-brand text-white shadow-sm' : 'bg-white border-slate-200 text-slate-600 hover:border-slate-300'
              }`}
            >
              {item.name}
              <span className={`px-1.5 py-0.5 rounded-md text-[11px] font-bold ${item.id === branchId ? 'bg-white/15 text-white' : 'bg-slate-100 text-slate-600'}`}>{item.professionals.length}</span>
            </button>
          ))}
        </div>
      )}

      {data.without_schedule.length > 0 && (
        <div className="flex items-start gap-2 text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-xl px-4 py-3" data-without-schedule>
          <AlertTriangle size={16} className="mt-0.5 shrink-0" />
          <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
            <span>Sin horario en ninguna sede (la agenda no les ofrece citas):</span>
            {data.without_schedule.map((person) => (
              data.can_edit
                ? <button key={person.id} type="button" onClick={() => setEditing(person)} className="font-bold underline underline-offset-2 hover:text-amber-950">{person.display_name}</button>
                : <span key={person.id} className="font-bold">{person.display_name}</span>
            ))}
          </div>
        </div>
      )}

      {branch && (
        <>
          <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
            {stats.map((stat) => (
              <div key={stat.id} data-stat={stat.id} className="bg-white px-4 py-3 rounded-2xl border border-slate-100 shadow-[0_4px_20px_-4px_rgba(0,0,0,0.05)] flex items-start justify-between gap-2">
                <div>
                  <span className="text-[10px] font-semibold tracking-wider text-slate-500 uppercase">{stat.title}</span>
                  <div className="mt-0.5 text-2xl font-extrabold tracking-tight text-slate-900">{stat.value}</div>
                </div>
                <span className="text-brand-accent">{stat.icon}</span>
              </div>
            ))}
          </div>

          <section className={`${card} overflow-hidden`} data-week>
            <div className="overflow-x-auto">
              <div className="min-w-[980px]">
                <div className="grid grid-cols-[220px_repeat(7,minmax(0,1fr))] border-b border-slate-200 bg-slate-50/70">
                  <div className="px-5 py-3 text-[11px] font-bold uppercase tracking-wider text-slate-500 flex items-end">{vocab.pro}</div>
                  {WEEK.map((day) => {
                    const hours = branch.hours[String(day.weekday)] ?? [];
                    const limits = Object.keys(branch.hours).length > 0;
                    const dated = dayOf(day.weekday);
                    const holiday = dated?.holiday ?? null;

                    return (
                      <div key={day.weekday} data-week-day={dated?.date} className={`px-2 py-3 text-center border-l border-slate-200/70 ${isToday(day.weekday) ? 'bg-brand-soft/15' : ''}`}>
                        <span className={`block text-xs font-bold ${isToday(day.weekday) ? 'text-brand-ink' : 'text-slate-700'}`}>{day.label}{dated ? ` ${Number(dated.date.slice(8, 10))}` : ''}</span>
                        <span className="block text-[10px] text-slate-500 mt-0.5">
                          {!limits ? 'Sin horario de sede' : hours.length ? hours.map((h) => `${h.opens}–${h.closes}`).join(' · ') : 'Cerrada'}
                        </span>
                        {holiday && (
                          <span data-week-holiday className="block mt-1 text-[10px] font-semibold text-rose-700 truncate" title={holiday.name}>
                            {holiday.open_from ? `Feriado: solo ${holiday.open_from}–${holiday.open_until}` : 'Feriado: cerrado'}
                          </span>
                        )}
                      </div>
                    );
                  })}
                </div>

                {branch.professionals.length === 0 && (
                  <div className="p-10 text-center space-y-2">
                    <CalendarOff className="w-8 h-8 text-slate-300 mx-auto" />
                    <p className="text-sm font-semibold text-slate-700">Nadie atiende en esta sede todavía.</p>
                    <p className="text-sm text-slate-500">Dale horario a alguien aquí desde {vocab.pros}.</p>
                  </div>
                )}

                {branch.professionals.map((person, index) => {
                  const tone = TONES[index % TONES.length];

                  return (
                    <div key={person.id} data-member={person.display_name} className="grid grid-cols-[220px_repeat(7,minmax(0,1fr))] border-b border-slate-100 last:border-b-0 hover:bg-slate-50/50 transition-colors group">
                      <div className="px-5 py-3 flex items-center gap-3 min-w-0">
                        <span className={`w-9 h-9 rounded-xl flex items-center justify-center text-xs font-black shrink-0 ${tone.soft}`}>{initials(person.display_name)}</span>
                        <div className="min-w-0 flex-1">
                          <ProfessionalLink id={person.id} className="block text-sm font-bold text-slate-800 truncate">{person.display_name}</ProfessionalLink>
                          <span className="block text-[11px] text-slate-500">{hoursLabel(person.weekly_minutes)} a la semana</span>
                          {person.next_change && <span className="block text-[11px] text-amber-700" data-next-change>Cambia desde el {person.next_change.split('-').reverse().join('/')}</span>}
                        </div>
                        {data.can_edit && (
                          <button type="button" data-action="edit-schedule" title={`Cambiar el horario de ${person.display_name}`} onClick={() => setEditing(person)} className="p-1.5 text-slate-300 group-hover:text-slate-500 hover:!text-brand-ink hover:bg-slate-100 rounded-lg transition-colors shrink-0">
                            <Pencil size={14} />
                          </button>
                        )}
                      </div>

                      {WEEK.map((day) => {
                        const ranges = person.ranges.filter((r) => r.weekday === day.weekday);
                        const sede = branch.hours[String(day.weekday)] ?? [];
                        const away = absencesOf(person.id, day.weekday);
                        const holiday = dayOf(day.weekday)?.holiday ?? null;

                        return (
                          <div key={day.weekday} data-day={day.weekday} className={`px-2 py-3 border-l border-slate-100 flex flex-col justify-center gap-1.5 ${isToday(day.weekday) ? 'bg-brand-soft/10' : ''} ${holiday && !holiday.open_from ? 'bg-rose-50/50' : ''}`}>
                            {weekInfo && (holiday || away.length > 0) && (
                              <span data-week-absence className="block text-center text-[10px] font-semibold text-rose-700 leading-tight" title={away.map((a) => `${a.kind_label}${a.reason ? `: ${a.reason}` : ''}`).join(' · ')}>
                                {holiday && !holiday.open_from
                                  ? 'Feriado'
                                  : away.map((a) => `${a.professional_id ? a.kind_label : 'Sede cerrada'}${a.starts === '00:00' && a.ends === '24:00' ? '' : ` ${a.starts}–${a.ends}`}`).join(' · ') || `Feriado: solo ${holiday?.open_from}–${holiday?.open_until}`}
                              </span>
                            )}
                            {ranges.length === 0 ? (
                              <span className="block text-center text-xs text-slate-300">—</span>
                            ) : (
                              <>
                                {gridEdit ? (
                                  <div data-track className="relative h-7 rounded-lg bg-slate-100">
                                    {sede.map((h, i) => <span key={i} className="absolute inset-y-0 bg-slate-200 rounded-lg" style={{ left: left(h.opens), width: width(h.opens, h.closes) }} />)}
                                    {ranges.map((r) => {
                                      const live = preview?.id === r.id ? preview : null;
                                      const starts = live ? fromMinutes(live.starts) : r.starts;
                                      const ends = live ? fromMinutes(live.ends) : r.ends;
                                      return (
                                        <span
                                          key={r.id}
                                          data-range={r.id}
                                          title={`${starts}–${ends} · arrastra para mover`}
                                          onPointerDown={(event) => startGrab(r, 'move', event)}
                                          onPointerMove={moveGrab}
                                          onPointerUp={endGrab}
                                          onPointerCancel={cancelGrab}
                                          className={`absolute inset-y-0.5 rounded-md ${tone.bar} touch-none ${saving === r.id ? 'opacity-60' : 'cursor-grab active:cursor-grabbing'} ${live ? 'ring-2 ring-brand-ink/40 z-10' : ''}`}
                                          style={{ left: left(starts), width: width(starts, ends) }}
                                        >
                                          <span
                                            data-range-start
                                            onPointerDown={(event) => startGrab(r, 'start', event)}
                                            onPointerMove={moveGrab}
                                            onPointerUp={endGrab}
                                            onPointerCancel={cancelGrab}
                                            className="absolute inset-y-0 left-0 w-2.5 cursor-ew-resize touch-none rounded-l-md bg-black/10"
                                          />
                                          <span
                                            data-range-end
                                            onPointerDown={(event) => startGrab(r, 'end', event)}
                                            onPointerMove={moveGrab}
                                            onPointerUp={endGrab}
                                            onPointerCancel={cancelGrab}
                                            className="absolute inset-y-0 right-0 w-2.5 cursor-ew-resize touch-none rounded-r-md bg-black/10"
                                          />
                                        </span>
                                      );
                                    })}
                                  </div>
                                ) : (
                                  <div className="relative h-2 rounded-full bg-slate-100 overflow-hidden">
                                    {sede.map((h, i) => <span key={i} className="absolute inset-y-0 bg-slate-200" style={{ left: left(h.opens), width: width(h.opens, h.closes) }} />)}
                                    {ranges.map((r, i) => <span key={i} className={`absolute inset-y-0 rounded-full ${tone.bar}`} style={{ left: left(r.starts), width: width(r.starts, r.ends) }} />)}
                                  </div>
                                )}
                                <span className="block text-center text-[11px] font-semibold text-slate-600 leading-tight" data-range-label>
                                  {ranges.map((r) => (preview?.id === r.id ? `${fromMinutes(preview.starts)}–${fromMinutes(preview.ends)}` : `${r.starts}–${r.ends}`)).join(' · ')}
                                </span>
                              </>
                            )}
                          </div>
                        );
                      })}
                    </div>
                  );
                })}
              </div>
            </div>

            <div className="px-5 py-3 border-t border-slate-100 text-[11px] text-slate-500 flex flex-wrap items-center justify-between gap-2">
              <span>Cada barra va de las {String(from / 60).padStart(2, '0')}:00 a las {String(to / 60).padStart(2, '0')}:00. El fondo gris marca cuándo abre la sede.</span>
              <span>{weekInfo ? 'En rojo, las ausencias, cierres y feriados de esta semana.' : 'Para ver ausencias y feriados de una semana, elige «Por fechas».'}</span>
            </div>
          </section>
        </>
      )}

      <ProfessionalSchedule
        isOpen={editing !== null}
        onClose={() => { setEditing(null); load(); }}
        professional={editing}
        initialBranchId={branchId}
      />
    </div>
  );
}
