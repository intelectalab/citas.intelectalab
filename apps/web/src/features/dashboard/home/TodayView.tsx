'use client';

import { useState } from 'react';
import Link from 'next/link';
import { Plus } from 'lucide-react';
import { useVocabulary } from '@/hooks/useVocabulary';
import { statusStyle, timeOf } from '@/features/appointments/appointments';
import MyDay from '../MyDay';
import PendingPanel from './PendingPanel';
import { linkClass, outlineClass, Panel, plural, type HomeData, type HomeMate, type HomeTurn } from './shared';

export const TEAM_SHOWN = 6;

export interface TodayActions {
  onOpen: (id: string) => void;
  onOpenRecord: (id: string) => void;
  onNew: (initial: HomeTurn & { professional_id: string }) => void;
  onChanged: () => void;
}

const initialsOf = (name: string) => name.trim().split(/\s+/).slice(0, 2).map((word) => word[0]).join('').toUpperCase();

const QUIET: Record<string, (mate: HomeMate) => [string, string | null]> = {
  free: (mate) => ['Libre', mate.until ? `Hasta las ${mate.until}` : null],
  blocked: (mate) => ['No disponible', mate.until ? `Hasta las ${mate.until}` : 'El resto del día'],
  later: (mate) => ['Aún no empieza', `Atiende desde las ${mate.until}`],
  off: () => ['Fuera de su horario', null],
};

function Mate({ mate, onOpen, onNew }: { mate: HomeMate } & Pick<TodayActions, 'onOpen' | 'onNew'>) {
  const serving = mate.state === 'busy' || mate.state === 'waiting';
  const [title, detail] = serving ? ['', null] : QUIET[mate.state](mate);
  const heading = mate.state === 'waiting' ? `Le toca a las ${mate.until}` : mate.late ? `Debía terminar a las ${mate.until}` : `Atendiendo hasta ${mate.until}`;
  const Box = mate.appointment_id ? 'button' : 'div';

  return (
    <li className="rounded-2xl border border-slate-200 p-3.5 flex flex-col gap-3 min-w-0" data-mate={mate.id} data-state={mate.state}>
      <div className="flex items-center gap-3">
        {mate.photo
          // eslint-disable-next-line @next/next/no-img-element
          ? <img src={mate.photo} alt="" className="w-10 h-10 rounded-full object-cover shrink-0" />
          : <span aria-hidden="true" className="w-10 h-10 rounded-full bg-brand text-white text-sm font-bold flex items-center justify-center shrink-0">{initialsOf(mate.name)}</span>}
        <div className="min-w-0">
          <p className="text-sm font-bold text-brand-ink truncate" title={mate.name}>{mate.name}</p>
          <p className="text-xs text-slate-600">{plural(mate.count, 'cita', 'citas')} hoy{mate.occupancy !== null ? `, ${mate.occupancy}% ocupado` : ''}</p>
        </div>
      </div>

      {serving ? (
        <Box
          {...(mate.appointment_id ? { type: 'button' as const, onClick: () => onOpen(mate.appointment_id!) } : {})}
          className={`block w-full rounded-lg px-3 py-2.5 text-left min-w-0 ${mate.appointment_id ? 'cursor-pointer' : ''} ${mate.state === 'busy' ? 'bg-cta text-cta-on' : 'bg-visit-pending text-visit-pending-ink'}`}
        >
          <span className="block text-xs font-semibold">{heading}</span>
          <span className="block text-base font-bold truncate">{mate.who}</span>
          {mate.service && <span className="block text-xs truncate">{mate.service}</span>}
        </Box>
      ) : (
        <div className="rounded-lg bg-slate-100 px-3 py-2.5">
          {detail ? <><p className="text-xs text-slate-600">{title}</p><p className="text-base font-bold text-brand-ink">{detail}</p></> : <p className="text-sm font-semibold text-slate-700">{title}</p>}
          {mate.give && (
            <button type="button" data-give={mate.id} aria-label={`Dar este turno de ${mate.name}`} onClick={() => onNew({ ...mate.give!, professional_id: mate.id })} className={`${linkClass} mt-1.5 inline-flex items-center gap-1`}>
              <Plus className="w-3.5 h-3.5" /> Dar este turno
            </button>
          )}
        </div>
      )}

      {mate.next && <p className="text-xs text-slate-600 mt-auto">Sigue <strong className="font-semibold text-brand-ink">{mate.next.who}</strong> a las {mate.next.at}</p>}
    </li>
  );
}

export default function TodayView({ data, onOpen, onOpenRecord, onNew, onChanged }: { data: HomeData } & TodayActions) {
  const vocab = useVocabulary();
  const [all, setAll] = useState(false);
  const pending = <PendingPanel data={data} onOpen={onOpen} onChanged={onChanged} />;

  if (data.my_day) return <MyDay data={data.my_day} aside={pending} onOpen={onOpen} onOpenRecord={onOpenRecord} onChanged={onChanged} />;

  if (!data.agenda) return <div className="max-w-2xl">{pending}</div>;

  const team = all ? data.team : data.team.slice(0, TEAM_SHOWN);

  return (
    <div className="grid grid-cols-1 lg:grid-cols-3 gap-5 items-start">
      <div className="lg:order-2 min-w-0">{pending}</div>

      <div className="lg:order-1 lg:col-span-2 space-y-5 min-w-0">
        <Panel title={`Tu equipo ahora, ${timeOf(data.now)}`} card="team" action={<Link href="/agenda" className={linkClass}>Abrir la agenda</Link>}>
          {data.team.length === 0 ? (
            <p className="text-sm text-slate-600">Hoy nadie tiene horario de atención. <Link href="/schedules" className={linkClass}>Revisar los horarios</Link></p>
          ) : (
            <ul className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-3">
              {team.map((mate) => <Mate key={mate.id} mate={mate} onOpen={onOpen} onNew={onNew} />)}
            </ul>
          )}
          {data.team.length > TEAM_SHOWN && (
            <button type="button" data-team-all aria-expanded={all} onClick={() => setAll(!all)} className={`${outlineClass} mt-4`}>
              {all ? 'Ver menos' : `Ver a todos (${data.team.length})`}
            </button>
          )}
        </Panel>

        <Panel title="Las próximas en llegar" card="upcoming">
          {data.upcoming.length === 0 ? (
            <p className="text-sm text-slate-600">No quedan citas por llegar hoy.</p>
          ) : (
            <ul className="divide-y divide-slate-100 -my-3">
              {data.upcoming.map((visit) => (
                <li key={visit.id}>
                  <button type="button" data-upcoming={visit.id} onClick={() => onOpen(visit.id)} className="w-full flex items-center gap-3 sm:gap-4 py-3 text-left rounded-lg hover:bg-slate-50 transition-colors cursor-pointer">
                    <span className="w-12 text-sm font-bold text-brand-ink tabular-nums shrink-0">{timeOf(visit.starts_at)}</span>
                    <span className="flex-1 min-w-0">
                      <span className="block text-sm font-semibold text-brand-ink truncate">{visit.who || vocab.client}</span>
                      <span className="block text-xs text-slate-600 truncate">{[visit.service, visit.professional].filter(Boolean).join(', con ')}</span>
                    </span>
                    <span className={`px-2.5 py-1 rounded-md text-xs font-semibold shrink-0 ${statusStyle(visit.status).badge}`}>{visit.status_name}</span>
                  </button>
                </li>
              ))}
            </ul>
          )}
        </Panel>
      </div>
    </div>
  );
}
