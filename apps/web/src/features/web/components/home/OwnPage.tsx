'use client';

import { useState } from 'react';
import type { SiteHomeText } from '../../web';
import type { WebBusinessType } from '../../web';
import { toneVars } from '../../rubros';
import RubroPhoto from '../RubroPhoto';
import type { SiteImageData } from '../SiteImage';

const EXAMPLES: Record<string, { label: string; name: string; hours: string; services: [string, string, string][] }> = {
  salon: { label: 'Salón', name: 'Salón Violeta', hours: 'Abierto, cierra a las 8:00 p. m.', services: [['Corte y peinado', '60 min', 'S/ 60'], ['Tinte completo', '120 min', 'S/ 180'], ['Manicure', '45 min', 'S/ 35']] },
  barber: { label: 'Barbería', name: 'Barbería Don Lucho', hours: 'Abierto, cierra a las 9:00 p. m.', services: [['Corte clásico', '30 min', 'S/ 30'], ['Corte y barba', '50 min', 'S/ 45'], ['Perfilado de barba', '20 min', 'S/ 20']] },
  dental: { label: 'Dental', name: 'Clínica Dental Molina', hours: 'Abierto, cierra a las 7:00 p. m.', services: [['Evaluación', '30 min', 'S/ 50'], ['Limpieza dental', '45 min', 'S/ 120'], ['Control de ortodoncia', '30 min', 'S/ 100']] },
  aesthetics: { label: 'Estética', name: 'Estética Alba', hours: 'Abierto, cierra a las 8:00 p. m.', services: [['Limpieza facial', '60 min', 'S/ 90'], ['Masaje relajante', '60 min', 'S/ 110'], ['Depilación láser', '30 min', 'S/ 80']] },
  vet: { label: 'Veterinaria', name: 'Veterinaria San Roque', hours: 'Abierto, cierra a las 8:00 p. m.', services: [['Consulta', '30 min', 'S/ 50'], ['Vacuna', '15 min', 'S/ 60'], ['Baño y corte', '90 min', 'S/ 70']] },
};

const POINTS = [
  ['Una página pública para reservar', 'La compartes en Instagram, en WhatsApp o con un código QR. Tus clientes agendan sin llamarte.'],
  ['Una app con tu nombre y tu logo', 'Tus clientes la instalan desde la página, sin buscarla en una tienda, y reservan con un toque.'],
  ['Todo lo cambias tú', 'Fotos, servicios, precios, horarios y colores, desde tu panel y cuando quieras.'],
];

export default function OwnPage({ types, images, text }: { types: Pick<WebBusinessType, 'slug' | 'tones'>[]; images?: Record<string, SiteImageData>; text: SiteHomeText }) {
  const shown = Object.keys(EXAMPLES).filter((slug) => types.some((type) => type.slug === slug));
  const [current, setCurrent] = useState(shown[0] ?? 'salon');
  const example = EXAMPLES[current];

  return (
    <section style={toneVars(types.find((type) => type.slug === current))} className="bg-[var(--s)] py-16 sm:py-24 transition-colors motion-reduce:transition-none" data-home-section="propia" data-own-page={current}>
      <div className="max-w-6xl mx-auto px-4 sm:px-6 grid grid-cols-1 lg:grid-cols-2 gap-12 items-center">
        <div className="space-y-6">
          <div className="space-y-3">
            <h2 className="text-3xl sm:text-[2.6rem] leading-[1.12] font-semibold tracking-tight text-[var(--d)] text-balance">{text.title}</h2>
            {text.text && <p className="text-lg text-ink-soft">{text.text}</p>}
          </div>
          <ul className="space-y-4">
            {POINTS.map(([title, body]) => <li key={title}><h3 className="text-lg font-semibold text-[var(--d)]">{title}</h3><p className="text-ink-soft">{body}</p></li>)}
          </ul>
          {shown.length > 1 && (
            <div className="space-y-2.5">
              <p className="font-semibold text-[var(--d)]" id="colores-de-rubro">Míralo con los colores de cada rubro</p>
              <div role="group" aria-labelledby="colores-de-rubro" className="flex flex-wrap gap-2">
                {shown.map((slug) => <button key={slug} type="button" aria-pressed={slug === current} onClick={() => setCurrent(slug)} className={`min-h-11 px-4 rounded-lg border text-sm font-semibold cursor-pointer ${slug === current ? 'bg-[var(--d)] text-[var(--dt)] border-[var(--d)]' : 'bg-white text-ink border-slate-400 hover:border-[var(--d)]'}`}>{EXAMPLES[slug].label}</button>)}
              </div>
            </div>
          )}
        </div>
        <figure className="justify-self-center w-full max-w-[21rem] space-y-3">
          <div className="rounded-4xl border-[9px] border-[var(--d)] bg-white overflow-hidden">
            <RubroPhoto image={images?.[`rubro:${current}`]} sizes="336px" className="w-full h-44" />
            <div className="p-5 space-y-3">
              <div><p className="text-2xl font-semibold text-ink">{example.name}</p><p className="text-sm text-ink-muted">{example.hours}</p></div>
              <ul className="divide-y divide-slate-200">
                {example.services.map(([name, time, price]) => <li key={name} className="flex items-center justify-between gap-3 py-2.5 text-sm"><span><b className="block font-semibold text-ink">{name}</b><span className="text-ink-muted">{time}</span></span><b className="font-semibold text-ink whitespace-nowrap">{price}</b></li>)}
              </ul>
              <span className="flex min-h-12 items-center justify-center rounded-lg bg-[var(--a)] text-[var(--at)] font-semibold" aria-hidden="true">Reservar cita</span>
            </div>
          </div>
          <figcaption className="text-center text-sm text-ink-soft">Negocio de ejemplo</figcaption>
        </figure>
      </div>
    </section>
  );
}
