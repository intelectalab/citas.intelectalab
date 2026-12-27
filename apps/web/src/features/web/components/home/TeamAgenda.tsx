'use client';

import { useState, type CSSProperties } from 'react';
import css from '../site.module.css';

type State = 'done' | 'now' | 'confirmed' | 'pending' | 'free';

interface Row {
  who: string;
  role: string;
  items: [from: number, to: number, name: string, what: string, state: State][];
}

const TONES: Record<State, { label: string; className: string }> = {
  done: { label: 'Atendida y cobrada', className: 'bg-visit-done text-visit-done-ink' },
  now: { label: 'En atención', className: 'bg-visit-now text-visit-now-ink' },
  confirmed: { label: 'Confirmada', className: 'bg-visit-confirmed text-visit-confirmed-ink' },
  pending: { label: 'Por confirmar', className: 'bg-visit-pending text-visit-pending-ink' },
  free: { label: 'Libre para reservar en línea', className: 'bg-white text-ink-soft border border-slate-300' },
};

const EXAMPLES: { id: string; label: string; title: string; rows: Row[] }[] = [
  {
    id: 'salon', label: 'Salón', title: 'Un miércoles en un salón de belleza', rows: [
      { who: 'Carla', role: 'Estilista', items: [[9, 10.5, 'Lucía Paredes', 'Corte y peinado', 'done'], [10.5, 12.5, 'Rosa Huamán', 'Tinte completo', 'now'], [12.5, 13.5, 'Libre', '12:30', 'free'], [15, 16.5, 'Sofía Medina', 'Alisado', 'confirmed'], [16.5, 17.5, 'Libre', '16:30', 'free']] },
      { who: 'Jorge', role: 'Barbero', items: [[9.5, 10.5, 'Marco Salas', 'Corte y barba', 'done'], [11, 12, 'Diego Ruiz', 'Corte', 'now'], [12, 13, 'Hugo León', 'Barba', 'confirmed'], [14, 15, 'Libre', '14:00', 'free'], [16, 17.5, 'Iván Torres', 'Corte y tinte', 'pending']] },
      { who: 'Ana', role: 'Manicurista', items: [[9, 10, 'Elena Ríos', 'Manicure', 'done'], [10, 11, 'Libre', '10:00', 'free'], [11.5, 13, 'Paola Vega', 'Uñas acrílicas', 'confirmed'], [14.5, 16, 'Julia Campos', 'Pedicure spa', 'pending'], [16.5, 18, 'Nora Díaz', 'Manicure', 'confirmed']] },
    ],
  },
  {
    id: 'consultorio', label: 'Consultorio', title: 'Un miércoles en un consultorio', rows: [
      { who: 'Dra. Salas', role: 'Medicina general', items: [[9, 9.5, 'Luis Ayala', 'Consulta', 'done'], [9.5, 10.5, 'Teresa Poma', 'Control', 'done'], [10.5, 11.5, 'Jorge Quiroz', 'Consulta', 'now'], [12, 13, 'Libre', '12:00', 'free'], [15, 16, 'Rosa Huamán', 'Videollamada', 'confirmed'], [16, 17, 'Libre', '16:00', 'free']] },
      { who: 'Dr. Vera', role: 'Pediatría', items: [[9.5, 10.5, 'Mateo Flores', 'Control', 'done'], [11, 12, 'Camila Soto', 'Consulta', 'confirmed'], [12, 13, 'Bruno Meza', 'Vacunas', 'pending'], [15, 16, 'Libre', '15:00', 'free'], [16.5, 17.5, 'Ariana Luna', 'Consulta', 'confirmed']] },
      { who: 'Lic. Ramos', role: 'Nutrición', items: [[9, 10, 'Libre', '9:00', 'free'], [10, 11.5, 'Karen Soto', 'Primera consulta', 'now'], [12, 13, 'Pilar Quispe', 'Control', 'confirmed'], [14.5, 15.5, 'Milagros Ñahui', 'Control', 'pending'], [16, 17, 'Libre', '16:00', 'free']] },
    ],
  },
  {
    id: 'veterinaria', label: 'Veterinaria', title: 'Un miércoles en una veterinaria', rows: [
      { who: 'Dra. Ponce', role: 'Consultas', items: [[9, 10, 'Toby', 'Vacuna anual', 'done'], [10, 11, 'Luna', 'Consulta', 'done'], [11, 12, 'Rocky', 'Control', 'now'], [12.5, 13.5, 'Libre', '12:30', 'free'], [15, 16, 'Michi', 'Consulta', 'confirmed'], [16.5, 17.5, 'Nala', 'Desparasitación', 'pending']] },
      { who: 'Dr. Arce', role: 'Cirugía', items: [[9, 11.5, 'Simba', 'Esterilización', 'now'], [12, 13, 'Libre', '12:00', 'free'], [14.5, 16, 'Kiara', 'Limpieza dental', 'confirmed'], [16, 17, 'Libre', '16:00', 'free']] },
      { who: 'Beto', role: 'Baño y corte', items: [[9.5, 11, 'Coco', 'Baño y corte', 'done'], [11, 12.5, 'Max', 'Baño', 'confirmed'], [14, 15.5, 'Lola', 'Baño y corte', 'pending'], [15.5, 17, 'Libre', '15:30', 'free']] },
    ],
  },
];

const HOURS = [9, 10, 11, 12, 13, 14, 15, 16, 17];
const column = (hour: number) => Math.round((hour - 9) * 2) + 2;

export default function TeamAgenda() {
  const [current, setCurrent] = useState(EXAMPLES[0].id);
  const example = EXAMPLES.find((item) => item.id === current) ?? EXAMPLES[0];

  return (
    <div className="bg-white border border-slate-200 rounded-3xl p-4 sm:p-6 space-y-5" data-team-agenda={example.id}>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <p className="font-semibold text-brand-ink">{example.title}</p>
        <div role="group" aria-label="Ver el ejemplo de" className="inline-flex rounded-lg border border-slate-300 overflow-hidden">
          {EXAMPLES.map((item) => (
            <button key={item.id} type="button" aria-pressed={item.id === current} onClick={() => setCurrent(item.id)} className={`min-h-11 px-3 sm:px-4 text-sm font-semibold cursor-pointer ${item.id === current ? 'bg-brand text-white' : 'bg-white text-brand-ink hover:bg-slate-50'}`}>{item.label}</button>
          ))}
        </div>
      </div>
      <div className="overflow-x-auto" role="region" aria-label="Agenda de ejemplo por profesional" tabIndex={0}>
        <div className={css.board}>
          {HOURS.map((hour) => <span key={hour} style={{ gridRow: 1, gridColumn: `${column(hour)} / span 2` }} className="text-sm text-ink-muted">{hour}:00</span>)}
          {example.rows.flatMap((row, index) => [
            <span key={row.who} style={{ gridRow: index + 2, gridColumn: 1 }} className="self-center text-sm leading-tight"><b className="block font-semibold text-brand-ink">{row.who}</b><span className="text-ink-muted">{row.role}</span></span>,
            ...row.items.map(([from, to, name, what, state]) => (
              <span key={`${row.who}-${from}`} style={{ gridRow: index + 2, '--from': column(from), '--to': column(to) } as CSSProperties} className={`${css.slot} ${TONES[state].className}`} title={`${name}, ${what}`}>
                <b className="font-semibold">{name}</b><span>{what}</span><span className="sr-only">{TONES[state].label}</span>
              </span>
            )),
          ])}
        </div>
      </div>
      <ul className="flex flex-wrap gap-x-5 gap-y-2 text-sm text-ink-soft" aria-label="Estados de las citas">
        {(Object.keys(TONES) as State[]).map((state) => <li key={state} className="inline-flex items-center gap-2"><span className={`w-3.5 h-3.5 rounded ${TONES[state].className}`} aria-hidden="true" /> {TONES[state].label}</li>)}
      </ul>
    </div>
  );
}
