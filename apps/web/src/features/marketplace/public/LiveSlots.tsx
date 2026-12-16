'use client';

import { useEffect, useMemo, useState } from 'react';
import Link from 'next/link';
import { CalendarClock, Loader2 } from 'lucide-react';
import { api } from '@/lib/axios';
import { useMediaQuery } from '@/hooks/useMediaQuery';
import Select from '@/app/components/common/Select';
import { SHORT_LABELS, limaDate, withParams, type MarketService } from './market';

type Catalog = {
  branches: { id: string; name: string }[];
  services: { id: string; branch_ids: string[] }[];
};

const MAX_TIMES = 8;

function LiveSlots({ slug, bookingPath, services }: { slug: string; bookingPath: string; services: MarketService[] }) {
  const [catalog, setCatalog] = useState<Catalog | null>(null);
  const [failed, setFailed] = useState(false);
  const [serviceId, setServiceId] = useState(services[0]?.id ?? '');
  const [branchPick, setBranchPick] = useState('');
  const [dayIndex, setDayIndex] = useState(0);
  const [times, setTimes] = useState<{ key: string; list: string[] } | null>(null);
  const [loadError, setLoadError] = useState('');

  const days = useMemo(() => Array.from({ length: 7 }, (_, offset) => {
    const at = limaDate(offset);
    return { ...at, label: offset === 0 ? 'Hoy' : offset === 1 ? 'Mañana' : SHORT_LABELS[at.day], number: Number(at.date.slice(8, 10)) };
  }), []);

  useEffect(() => {
    let alive = true;
    api.get<Catalog>(`/public/booking/${slug}/catalog`)
      .then((res) => { if (alive) setCatalog(res.data); })
      .catch(() => { if (alive) setFailed(true); });
    return () => { alive = false; };
  }, [slug]);

  const branches = useMemo(() => {
    if (!catalog) return [];
    const service = catalog.services.find((item) => item.id === serviceId);
    if (!service) return [];
    return service.branch_ids.length ? catalog.branches.filter((branch) => service.branch_ids.includes(branch.id)) : catalog.branches;
  }, [catalog, serviceId]);

  const branchId = branches.some((branch) => branch.id === branchPick) ? branchPick : branches[0]?.id ?? '';
  const date = days[dayIndex].date;
  const key = `${serviceId}|${branchId}|${date}`;

  useEffect(() => {
    if (!serviceId || !branchId) return;
    let alive = true;
    api.get<{ times: string[] }>(`/public/booking/${slug}/availability`, { params: { service_id: serviceId, branch_id: branchId, date } })
      .then((res) => { if (alive) { setTimes({ key, list: res.data.times ?? [] }); setLoadError(''); } })
      .catch(() => { if (alive) { setTimes({ key, list: [] }); setLoadError('No pudimos ver los horarios ahora. Puedes elegirlos al reservar.'); } });
    return () => { alive = false; };
  }, [slug, serviceId, branchId, date, key]);

  if (services.length === 0 || failed) return null;

  const loading = !catalog || (branchId !== '' && times?.key !== key);
  const notBookable = catalog !== null && branches.length === 0;
  const link = (extra: Record<string, string>) => withParams(bookingPath, { servicio: serviceId, ...extra });
  const shown = times?.key === key ? times.list.slice(0, MAX_TIMES) : [];

  return (
    <section className="rounded-3xl border border-slate-200 bg-white p-4 sm:p-5 space-y-4" data-live-slots>
      <div className="flex items-center gap-2">
        <CalendarClock size={18} className="text-brand-accent" />
        <h2 className="text-base font-black text-brand-ink">Horarios libres</h2>
      </div>
      <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
        <Select label="Servicio" options={services.map((item) => ({ value: item.id, label: item.name, group: item.category ?? undefined }))} value={serviceId} onChange={(e) => { setServiceId(String(e.target.value)); setBranchPick(''); }} clearable={false} />
        {branches.length > 1 && (
          <Select label="Sede" options={branches.map((branch) => ({ value: branch.id, label: branch.name }))} value={branchId} onChange={(e) => setBranchPick(String(e.target.value))} clearable={false} />
        )}
      </div>
      <div className="-mx-1 flex gap-2 overflow-x-auto px-1 pb-1 snap-x" role="group" aria-label="Día">
        {days.map((day, index) => (
          <button
            key={day.date}
            type="button"
            aria-pressed={dayIndex === index}
            onClick={() => setDayIndex(index)}
            className={`snap-start shrink-0 min-w-[4.25rem] rounded-2xl border px-3 py-2 text-center transition-colors ${dayIndex === index ? 'border-brand bg-brand text-white' : 'border-slate-200 bg-white text-slate-700 hover:border-brand-accent'}`}
            data-slot-day={day.date}
          >
            <span className="block text-[11px] font-bold">{day.label}</span>
            <span className="block text-base font-black">{day.number}</span>
          </button>
        ))}
      </div>
      <div aria-live="polite">
        {notBookable ? (
          <p className="text-sm text-slate-600">Este servicio no se reserva en línea. Escríbele al negocio para coordinar.</p>
        ) : loading ? (
          <p className="flex items-center gap-2 text-sm text-slate-600"><Loader2 size={15} className="animate-spin" /> Buscando horarios...</p>
        ) : shown.length > 0 ? (
          <div className="flex flex-wrap gap-2">
            {shown.map((time) => (
              <Link key={time} href={link({ fecha: date })} className="rounded-xl border border-brand/30 bg-brand-tint px-3.5 py-2 text-sm font-bold text-brand-soft-ink hover:border-brand hover:bg-white" data-slot-time={time}>
                {time}
              </Link>
            ))}
          </div>
        ) : (
          <p className="text-sm text-slate-600">{loadError || 'No quedan horarios libres ese día. Prueba con otro día.'}</p>
        )}
      </div>
      {!notBookable && (
        <Link href={link({ fecha: date })} className="inline-flex items-center gap-1 text-sm font-bold text-brand-accent hover:text-brand-ink" data-slot-more>
          Ver todos los horarios y reservar
        </Link>
      )}
      <p className="text-xs text-slate-500">La hora se confirma al reservar.</p>
    </section>
  );
}

export default function LiveSlotsWhen({ media, ...props }: { media: string; slug: string; bookingPath: string; services: MarketService[] }) {
  const active = useMediaQuery(media, false);
  return active ? <LiveSlots {...props} /> : null;
}
