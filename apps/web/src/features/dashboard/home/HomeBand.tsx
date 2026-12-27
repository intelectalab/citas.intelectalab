import type { ReactNode } from 'react';
import { formatMoney } from '@/lib/currency';
import type { HomeData } from './shared';

const greeting = (now: string) => {
  const hour = Number(now.slice(11, 13));
  return hour < 12 ? 'Buenos días' : hour < 19 ? 'Buenas tardes' : 'Buenas noches';
};

const dayText = (now: string) => {
  const text = new Date(`${now.slice(0, 10)}T12:00:00`).toLocaleDateString('es-PE', { weekday: 'long', day: 'numeric', month: 'long' });
  return text.charAt(0).toUpperCase() + text.slice(1);
};

export default function HomeBand({ data, name, actions }: { data: HomeData; name: string; actions: ReactNode }) {
  const { appointments, collected, commission, occupancy } = data.figures;
  const own = data.scope === 'own';
  const figures = [
    appointments !== null && { id: 'appointments', value: String(appointments), label: appointments === 1 ? 'cita hoy' : 'citas hoy' },
    collected !== null && { id: 'collected', value: formatMoney(collected), label: 'cobrado hoy' },
    commission !== null && { id: 'commission', value: formatMoney(commission), label: 'tu comisión de hoy' },
    occupancy !== null && { id: 'occupancy', value: `${occupancy}%`, label: own ? 'de tu horario ocupado' : 'de la agenda ocupada' },
  ].filter((item): item is { id: string; value: string; label: string } => Boolean(item));

  return (
    <section data-home-band className="rounded-3xl overflow-hidden bg-brand-menu text-pure grid grid-cols-1 lg:grid-cols-[minmax(0,1fr)_minmax(0,38%)]">
      <div className="p-5 sm:p-7 min-w-0">
        <p className="text-sm text-pure/80">{dayText(data.now)}</p>
        <h1 className="text-2xl sm:text-3xl font-bold mt-1 break-words">{greeting(data.now)}{name ? `, ${name}` : ''}</h1>
        <p className="text-base text-pure/90 mt-2" data-headline={data.moment}>{data.headline}</p>
        <div className="flex flex-wrap gap-2.5 mt-5 empty:hidden">{actions}</div>
        {figures.length > 0 && (
          <dl className="flex flex-wrap gap-x-8 gap-y-3 mt-6 pt-5 border-t border-pure/20">
            {figures.map((item) => (
              <div key={item.id} data-figure={item.id} className="flex flex-col-reverse">
                <dt className="text-sm text-pure/80">{item.label}</dt>
                <dd className="text-2xl font-bold tabular-nums">{item.value}</dd>
              </div>
            ))}
          </dl>
        )}
      </div>
      {data.photo && (
        // eslint-disable-next-line @next/next/no-img-element
        <img
          src={data.photo.url}
          srcSet={data.photo.srcset ?? undefined}
          sizes="(min-width: 1024px) 38vw, 1px"
          alt=""
          className="hidden lg:block w-full h-full min-h-0 object-cover"
          style={{ objectPosition: `${data.photo.focus_x}% ${data.photo.focus_y}%`, contain: 'size' }}
        />
      )}
    </section>
  );
}
