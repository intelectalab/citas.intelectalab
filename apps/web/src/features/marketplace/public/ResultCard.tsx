import Image from 'next/image';
import Link from 'next/link';
import { BadgeCheck, CalendarX, CalendarCheck, Clock, MapPin, Store } from 'lucide-react';
import { RatingBadge } from './Stars';
import { distanceText, districtsOf, minutesText, price, withParams, type SearchCard } from './market';

export default function ResultCard({ card, dayText }: { card: SearchCard; dayText: string | null }) {
  const place = card.locations[0];
  const distance = distanceText(place?.distance_km);
  const districts = districtsOf(card);
  const from = price(card.price_from, card.currency);
  const matches = card.services ?? [];

  return (
    <article className={`relative flex flex-col overflow-hidden rounded-2xl border bg-white transition-shadow hover:shadow-md ${card.featured ? 'border-brand-accent/60' : 'border-slate-200'}`} data-marketplace-card={card.slug} data-featured={card.featured || undefined}>
      <div className="relative aspect-[16/9] bg-slate-100">
        {card.cover ? (
          <Image src={card.cover} alt="" fill unoptimized sizes="(min-width: 1024px) 33vw, (min-width: 640px) 50vw, 100vw" className="object-cover" />
        ) : (
          <span className="absolute inset-0 grid place-items-center bg-brand-tint text-brand-soft-ink" aria-hidden="true"><Store size={32} /></span>
        )}
        {card.featured && (
          <span className="absolute left-3 top-3 inline-flex items-center gap-1 rounded-full bg-white/95 px-2.5 py-1 text-[11px] font-black text-brand-ink shadow-sm" data-featured-seal>
            <BadgeCheck size={13} className="text-brand-accent" /> Destacado
          </span>
        )}
      </div>
      <div className="flex flex-1 flex-col gap-2 p-4">
        <div>
          <h3 className="text-base font-black text-brand-ink leading-snug">
            <Link href={`/negocio/${card.slug}`} className="after:absolute after:inset-0 hover:underline">{card.name}</Link>
          </h3>
          <p className="text-xs text-slate-600">{card.business_type}</p>
        </div>
        <RatingBadge rating={card.rating} reviews={card.reviews} size={13} />
        {(districts.length > 0 || distance) && (
          <p className="flex items-center gap-1 text-xs text-slate-600"><MapPin size={13} className="shrink-0 text-brand-accent" /> {[districts.join(', '), distance].filter(Boolean).join(' · ')}</p>
        )}
        {card.open_on_day !== null && dayText && (
          <p className={`flex items-center gap-1 text-xs font-semibold ${card.open_on_day ? 'text-emerald-700' : 'text-slate-500'}`} data-open-on-day={card.open_on_day ? 'yes' : 'no'}>
            {card.open_on_day ? <CalendarCheck size={13} /> : <CalendarX size={13} />} {card.open_on_day ? `Abre ${dayText}` : 'Cerrado ese día'}
          </p>
        )}
        {matches.length > 0 && (
          <ul className="space-y-1 border-t border-slate-100 pt-2" data-card-services>
            {matches.map((service) => (
              <li key={service.id} className="relative z-10 flex items-center justify-between gap-2 text-xs">
                <Link href={withParams(card.booking_path, { servicio: service.id })} className="min-w-0 truncate font-semibold text-slate-700 hover:text-brand-ink hover:underline">{service.name}</Link>
                <span className="shrink-0 text-slate-600 inline-flex items-center gap-1">{service.price_from !== null && <strong className="text-brand-ink">{price(service.price_from, card.currency)}</strong>} <Clock size={11} /> {minutesText(service.duration_minutes)}</span>
              </li>
            ))}
          </ul>
        )}
        <div className="mt-auto flex items-center justify-between gap-2 pt-1">
          {from ? <p className="text-xs text-slate-600">Desde <strong className="text-sm text-brand-ink">{from}</strong></p> : <span />}
          <Link href={card.booking_path} className="relative z-10 rounded-xl bg-brand px-3.5 py-2 text-xs font-bold text-white hover:bg-brand-hover" data-card-book>Reservar</Link>
        </div>
      </div>
    </article>
  );
}
