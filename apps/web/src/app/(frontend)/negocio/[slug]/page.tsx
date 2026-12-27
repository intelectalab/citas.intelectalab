import type { Metadata } from 'next';
import Image from 'next/image';
import Link from 'next/link';
import { notFound, permanentRedirect } from 'next/navigation';
import { AtSign, CalendarCheck, Clock, Globe, MapPin, MessageCircle, Music2, Navigation, Phone, Store, UserPlus } from 'lucide-react';
import TileMap from '@/features/marketplace/TileMap';
import { clip, jsonLd, siteUrl } from '@/features/web/web';
import { getSite } from '@/features/web/site';
import ListingShell from '@/features/marketplace/public/ListingShell';
import { listingIdentity, marketListing, marketStatus } from '@/features/marketplace/public/load';
import { RatingBadge, StarRow } from '@/features/marketplace/public/Stars';
import { appMetadata, businessSite } from '@/features/microsite/load';
import InstallApp from '@/features/microsite/InstallApp';
import { orNull } from '@/features/web/api';
import OpenNow from '@/features/marketplace/public/OpenNow';
import LiveSlots from '@/features/marketplace/public/LiveSlots';
import ReviewsList from '@/features/marketplace/public/ReviewsList';
import ReportButton from '@/features/marketplace/public/ReportButton';
import {
  WEEKDAYS, WEEK_ORDER, bookingSlug, dayHours, directionsUrl, districtsOf, hasHours, hoursText, limaNow, minutesText, openState, price, ratingText, reviewsText, schemaType, socialUrl, withParams,
  type MarketListing, type MarketService,
} from '@/features/marketplace/public/market';

export const revalidate = 120;

type Params = { params: Promise<{ slug: string }> };

async function load(slug: string): Promise<MarketListing> {
  const data = await marketListing(slug);
  if (!data) notFound();
  if ('redirect' in data) permanentRedirect(`/negocio/${data.redirect}`);
  return data;
}

const SOCIAL_ICONS = { instagram: AtSign, facebook: Globe, tiktok: Music2, whatsapp: MessageCircle };
const SOCIAL_NAMES = { instagram: 'Instagram', facebook: 'Facebook', tiktok: 'TikTok', whatsapp: 'WhatsApp' };

function titleOf(data: MarketListing): string {
  const card = data.listing;
  const district = districtsOf(card)[0];
  return `${card.name}${district ? ` en ${district}` : ''}${card.business_type ? `: ${card.business_type}` : ''}`;
}

function descriptionOf(data: MarketListing): string {
  const card = data.listing;
  const district = districtsOf(card)[0];
  const from = price(card.price_from, card.currency);
  const base = data.description?.trim() || `${card.business_type ?? 'Negocio'}${district ? ` en ${district}` : ''}.`;
  const extra = [card.rating !== null && card.reviews > 0 ? `${ratingText(card.rating)} de 5 en ${reviewsText(card.reviews)}` : null, from ? `Servicios desde ${from}` : null, 'Reserva tu cita en línea'].filter(Boolean).join('. ');
  return clip(`${base} ${extra}.`);
}

export async function generateMetadata({ params }: Params): Promise<Metadata> {
  const { slug } = await params;
  const data = await marketListing(slug);
  if (!data || 'redirect' in data) return { title: 'Negocio no encontrado', robots: { index: false } };
  const title = titleOf(data);
  const description = descriptionOf(data);
  const own = await businessSite(bookingSlug(data.listing.booking_path)).catch(orNull);
  const url = own?.active ? own.canonical_url : `/negocio/${data.listing.slug}`;
  const images = data.listing.cover ? [{ url: data.listing.cover }] : undefined;

  return { title: { absolute: title }, description, alternates: { canonical: url }, openGraph: { title, description, url, type: 'website', images }, ...appMetadata(own?.app) };
}

function tileClass(index: number, count: number): string {
  if (count === 1) return 'md:col-span-4 md:row-span-2';
  if (index === 0 || count === 2) return 'md:col-span-2 md:row-span-2';
  if (count === 3 || (count === 4 && index === 1)) return 'md:col-span-2';
  return '';
}

function groupServices(services: MarketService[]): { name: string; items: MarketService[] }[] {
  const groups = new Map<string, MarketService[]>();
  services.forEach((service) => {
    const name = service.category?.trim() || 'Servicios';
    groups.set(name, [...(groups.get(name) ?? []), service]);
  });
  return Array.from(groups, ([name, items]) => ({ name, items }));
}

export default async function ListingPage({ params }: Params) {
  const { slug } = await params;
  const [data, status, { site }] = await Promise.all([load(slug), marketStatus(), getSite()]);
  const card = data.listing;
  const identity = await listingIdentity(bookingSlug(card.booking_path));
  const own = await businessSite(bookingSlug(card.booking_path)).catch(orNull);
  const url = await siteUrl(site);
  const pageUrl = `${url}/negocio/${card.slug}`;
  const main = card.locations[0] ?? null;
  const districts = districtsOf(card);
  const photos = [card.cover, ...data.gallery].filter((photo): photo is string => Boolean(photo));
  const groups = groupServices(data.services);
  const points = card.locations.flatMap((place, index) => (place.latitude !== null && place.longitude !== null ? [{ latitude: place.latitude, longitude: place.longitude, label: place.name, id: String(index) }] : []));
  const today = limaNow().day;
  const totalStars = Object.values(data.stars).reduce((sum, value) => sum + value, 0);
  const socials = (Object.keys(SOCIAL_NAMES) as (keyof typeof SOCIAL_NAMES)[]).filter((key) => data.socials[key]);
  const from = price(card.price_from, card.currency);

  const schema = [
    {
      '@context': 'https://schema.org',
      '@type': schemaType(card),
      '@id': `${pageUrl}#negocio`,
      name: card.name,
      url: pageUrl,
      description: data.description || undefined,
      image: photos.length ? photos.slice(0, 5) : undefined,
      telephone: data.phone || main?.phone || undefined,
      priceRange: from ? `Desde ${from}` : undefined,
      currenciesAccepted: card.currency,
      address: main ? { '@type': 'PostalAddress', streetAddress: main.address || undefined, addressLocality: main.district || undefined, addressRegion: main.department || undefined, addressCountry: 'PE' } : undefined,
      geo: main && main.latitude !== null && main.longitude !== null ? { '@type': 'GeoCoordinates', latitude: main.latitude, longitude: main.longitude } : undefined,
      openingHoursSpecification: main && hasHours(main.hours)
        ? WEEK_ORDER.flatMap((day) => dayHours(main.hours, day).map((slot) => ({ '@type': 'OpeningHoursSpecification', dayOfWeek: `https://schema.org/${['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'][day]}`, opens: slot.opens, closes: slot.closes })))
        : undefined,
      aggregateRating: card.rating !== null && card.reviews > 0 ? { '@type': 'AggregateRating', ratingValue: card.rating, reviewCount: card.reviews, bestRating: 5, worstRating: 1 } : undefined,
      review: data.reviews.length
        ? data.reviews.slice(0, 5).map((review) => ({ '@type': 'Review', author: { '@type': 'Person', name: review.author }, datePublished: review.reviewed_at.slice(0, 10), reviewBody: review.comment || undefined, reviewRating: { '@type': 'Rating', ratingValue: review.stars, bestRating: 5, worstRating: 1 } }))
        : undefined,
      makesOffer: data.services.filter((service) => service.price_from !== null).slice(0, 20).map((service) => ({
        '@type': 'Offer',
        itemOffered: { '@type': 'Service', name: service.name },
        priceSpecification: { '@type': 'PriceSpecification', minPrice: service.price_from, priceCurrency: card.currency },
        url: `${url}${withParams(card.booking_path, { servicio: service.id })}`,
      })),
      potentialAction: { '@type': 'ReserveAction', target: `${url}${card.booking_path}` },
      sameAs: socials.filter((key) => key !== 'whatsapp').map((key) => socialUrl(key, data.socials[key] as string)),
    },
  ];

  return (
    <ListingShell site={site} slug={card.slug} name={card.name} identity={identity} bookingPath={card.booking_path}>
      <script type="application/ld+json" dangerouslySetInnerHTML={jsonLd(schema)} />

      <div className="max-w-6xl mx-auto px-4 sm:px-6 pt-4 sm:pt-6 pb-28 md:pb-16 space-y-5" data-market-listing={card.slug}>
        {photos.length > 0 ? (
          <div className="-mx-4 sm:mx-0" data-market-gallery>
            <div className="flex gap-2 overflow-x-auto snap-x snap-mandatory px-4 sm:px-0 md:grid md:grid-cols-4 md:grid-rows-2 md:overflow-visible md:h-[26rem]">
              {photos.slice(0, 5).map((photo, index) => (
                <div key={photo} className={`relative shrink-0 snap-center aspect-[4/3] overflow-hidden rounded-2xl bg-slate-200 md:w-auto md:aspect-auto ${photos.length === 1 ? 'w-full' : 'w-[85%] sm:w-[60%]'} ${tileClass(index, Math.min(photos.length, 5))}`}>
                  <Image src={photo} alt={index === 0 ? `Foto de ${card.name}` : `Foto ${index + 1} de ${card.name}`} fill unoptimized priority={index === 0} sizes="(min-width: 768px) 50vw, 85vw" className="object-cover" />
                </div>
              ))}
              {photos.slice(5).map((photo, index) => (
                <div key={photo} className="relative shrink-0 snap-center w-[85%] aspect-[4/3] overflow-hidden rounded-2xl bg-slate-200 sm:w-[60%] md:hidden">
                  <Image src={photo} alt={`Foto ${index + 6} de ${card.name}`} fill unoptimized sizes="85vw" className="object-cover" />
                </div>
              ))}
            </div>
            {photos.length > 1 && <p className="mt-1.5 px-4 text-xs text-slate-500 md:hidden">Desliza para ver {photos.length} fotos</p>}
          </div>
        ) : (
          <div className="grid h-40 place-items-center rounded-2xl border border-slate-200 bg-brand-tint text-brand-soft-ink" aria-hidden="true"><Store size={40} /></div>
        )}

        <div className="grid grid-cols-1 lg:grid-cols-[minmax(0,1fr)_22rem] gap-6 items-start">
          <div className="space-y-6 min-w-0">
            <header className="space-y-2.5" data-market-header>
              {card.business_type && <p className="text-xs font-bold uppercase tracking-wide text-brand-accent">{card.business_type}</p>}
              <h1 className="text-2xl sm:text-4xl font-black text-brand-ink tracking-tight leading-tight">{card.name}</h1>
              <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                {card.rating !== null && card.reviews > 0 ? <a href="#resenas" className="hover:underline"><RatingBadge rating={card.rating} reviews={card.reviews} /></a> : <RatingBadge rating={null} reviews={0} />}
                {main && <OpenNow hours={main.hours} initial={openState(main.hours)} />}
              </div>
              {main && (
                <p className="flex items-start gap-1.5 text-sm text-slate-600">
                  <MapPin size={15} className="mt-0.5 shrink-0 text-brand-accent" />
                  <span>{[main.address, main.district].filter(Boolean).join(', ')}{districts.length > 1 ? ` · también en ${districts.slice(1).join(', ')}` : ''}</span>
                </p>
              )}
              {own?.active && <Link href={card.booking_path} className="inline-flex items-center rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-sm font-bold text-brand-ink hover:bg-slate-50 lg:hidden" data-market-own-page>Ver su página</Link>}
              {data.description && <p className="text-sm sm:text-base text-slate-700 whitespace-pre-line max-w-3xl">{data.description}</p>}
            </header>

            {groups.length > 0 && (
              <section className="space-y-3" id="servicios" data-market-services>
                <h2 className="text-xl font-black text-brand-ink">Servicios</h2>
                {groups.map((group) => (
                  <div key={group.name} className="rounded-2xl border border-slate-200 bg-white overflow-hidden">
                    {groups.length > 1 && <h3 className="px-4 py-2.5 text-xs font-bold uppercase tracking-wide text-slate-600 bg-slate-50 border-b border-slate-100">{group.name}</h3>}
                    <ul className="divide-y divide-slate-100">
                      {group.items.map((service) => (
                        <li key={service.id} className="flex items-center justify-between gap-3 px-4 py-3" data-market-service={service.id}>
                          <div className="min-w-0">
                            <p className="font-bold text-slate-800 text-sm">{service.name}</p>
                            {service.description && <p className="text-xs text-slate-500 line-clamp-2">{service.description}</p>}
                            <p className="mt-0.5 text-xs text-slate-600 inline-flex items-center gap-1">
                              {service.price_from !== null && <><span className="font-bold text-brand-ink">desde {price(service.price_from, card.currency)}</span> · </>}
                              <Clock size={11} /> {minutesText(service.duration_minutes)}
                            </p>
                          </div>
                          <Link href={withParams(card.booking_path, { servicio: service.id })} className="shrink-0 rounded-xl bg-brand px-3.5 py-2 text-xs font-bold text-white hover:bg-brand-hover" data-market-book={service.id}>Reservar</Link>
                        </li>
                      ))}
                    </ul>
                  </div>
                ))}
              </section>
            )}

            <div className="lg:hidden">
              <LiveSlots media="(max-width: 1023px)" slug={bookingSlug(card.booking_path)} bookingPath={card.booking_path} services={data.services} />
            </div>

            {data.professionals.length > 0 && (
              <section className="space-y-3" data-market-team>
                <h2 className="text-xl font-black text-brand-ink">Quiénes atienden</h2>
                <ul className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  {data.professionals.map((pro) => (
                    <li key={pro.name} className="flex items-start gap-3 rounded-2xl border border-slate-200 bg-white p-3.5" data-market-pro>
                      {pro.photo ? (
                        <span className="relative h-14 w-14 shrink-0 overflow-hidden rounded-full bg-slate-200"><Image src={pro.photo} alt={pro.name} fill unoptimized sizes="56px" className="object-cover" /></span>
                      ) : (
                        <span className="grid h-14 w-14 shrink-0 place-items-center rounded-full bg-brand-tint text-lg font-black text-brand-soft-ink" aria-hidden="true">{pro.name.slice(0, 1).toUpperCase()}</span>
                      )}
                      <div className="min-w-0">
                        <p className="font-bold text-slate-800 text-sm">{pro.name}</p>
                        {pro.bio && <p className="text-xs text-slate-600 line-clamp-3">{pro.bio}</p>}
                      </div>
                    </li>
                  ))}
                </ul>
              </section>
            )}

            <section className="space-y-3 scroll-mt-24" id="resenas" data-market-reviews>
              <h2 className="text-xl font-black text-brand-ink">Reseñas</h2>
              {totalStars > 0 && card.rating !== null ? (
                <>
                  <div className="grid grid-cols-1 sm:grid-cols-[10rem_minmax(0,1fr)] gap-4 rounded-2xl border border-slate-200 bg-white p-4" data-review-summary>
                    <div className="text-center sm:border-r sm:border-slate-100 sm:pr-4">
                      <p className="text-4xl font-black text-brand-ink">{ratingText(card.rating)}</p>
                      <StarRow value={card.rating} />
                      <p className="mt-1 text-xs text-slate-500">{reviewsText(card.reviews)}</p>
                    </div>
                    <ul className="space-y-1.5 self-center">
                      {[5, 4, 3, 2, 1].map((n) => {
                        const count = data.stars[String(n)] ?? 0;
                        return (
                          <li key={n} className="flex items-center gap-2 text-xs text-slate-600" data-stars-row={n}>
                            <span className="w-20 shrink-0 whitespace-nowrap">{n} {n === 1 ? 'estrella' : 'estrellas'}</span>
                            <span className="h-2 flex-1 overflow-hidden rounded-full bg-slate-100"><span className="block h-full rounded-full bg-amber-400" style={{ width: `${totalStars ? Math.round((count / totalStars) * 100) : 0}%` }} /></span>
                            <span className="w-6 shrink-0 text-right">{count}</span>
                          </li>
                        );
                      })}
                    </ul>
                  </div>
                  <ReviewsList reviews={data.reviews} slug={card.slug} business={card.name} reasons={status.reasons} />
                </>
              ) : (
                <p className="rounded-2xl border border-slate-200 bg-white p-4 text-sm text-slate-600">Todavía no hay reseñas. Solo pueden dejarlas quienes ya fueron atendidos aquí.</p>
              )}
            </section>
          </div>

          <aside className="space-y-4 lg:sticky lg:top-24">
            <div className="hidden lg:block rounded-3xl border border-slate-200 bg-white p-5 space-y-3">
              {from && <p className="text-sm text-slate-600">Servicios desde <strong className="text-brand-ink">{from}</strong></p>}
              <Link href={card.booking_path} className="flex w-full items-center justify-center gap-2 rounded-xl bg-cta px-4 py-3 text-sm font-bold text-cta-on hover:bg-cta-hover" data-market-book="main">
                <CalendarCheck size={17} /> Reservar cita
              </Link>
              {own?.active && <Link href={card.booking_path} className="flex w-full items-center justify-center gap-2 rounded-xl border border-slate-200 px-4 py-2.5 text-sm font-bold text-brand-ink hover:bg-slate-50" data-market-own-page>Ver su página</Link>}
              <p className="text-xs text-slate-500 text-center">Sin crear cuenta. Te confirman por WhatsApp o correo.</p>
            </div>

            <div className="hidden lg:block">
              <LiveSlots media="(min-width: 1024px)" slug={bookingSlug(card.booking_path)} bookingPath={card.booking_path} services={data.services} />
            </div>

            {data.portal_signup && (
              <section className="rounded-3xl border border-slate-200 bg-white p-4 sm:p-5 space-y-3" data-market-signup>
                <div className="space-y-1">
                  <h2 className="text-base font-black text-brand-ink">¿Ya eres cliente o quieres serlo?</h2>
                  <p className="text-xs text-slate-600">Crea tu cuenta en {card.name} para ver tus citas, cambiarlas y reservar más rápido. No necesitas ningún código.</p>
                </div>
                <Link href={`/login?registro=${encodeURIComponent(bookingSlug(card.booking_path))}`} className="flex w-full items-center justify-center gap-2 rounded-xl border border-slate-200 px-4 py-2.5 text-sm font-bold text-brand-ink hover:bg-slate-50">
                  <UserPlus size={16} className="text-brand-accent" /> Crear mi cuenta
                </Link>
              </section>
            )}

            {card.locations.map((place, index) => {
              const route = directionsUrl(place);
              return (
                <section key={`${place.name}-${index}`} className="rounded-3xl border border-slate-200 bg-white p-4 sm:p-5 space-y-3" data-market-location={index}>
                  <h2 className="text-base font-black text-brand-ink">{card.locations.length > 1 ? place.name : 'Dónde queda'}</h2>
                  {place.latitude !== null && place.longitude !== null && (
                    <TileMap points={points.filter((point) => point.id === String(index))} zoom={16} height={200} label={`Mapa de ${place.name}`} />
                  )}
                  <p className="text-sm text-slate-700">{[place.address, place.district, place.department].filter(Boolean).join(', ') || 'Dirección a coordinar con el negocio'}</p>
                  <div className="flex flex-wrap gap-2">
                    {route && (
                      <a href={route} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 px-3 py-2 text-xs font-bold text-brand-ink hover:bg-slate-50" data-market-directions>
                        <Navigation size={14} /> Cómo llegar
                      </a>
                    )}
                    {place.phone && (
                      <a href={`tel:${place.phone.replace(/[^\d+]/g, '')}`} className="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 px-3 py-2 text-xs font-bold text-brand-ink hover:bg-slate-50"><Phone size={14} /> Llamar</a>
                    )}
                  </div>
                  {hasHours(place.hours) && (
                    <div className="space-y-1.5" data-market-hours>
                      <h3 className="text-xs font-bold uppercase tracking-wide text-slate-600">Horario de atención</h3>
                      <ul className="text-sm divide-y divide-slate-100">
                        {WEEK_ORDER.map((day) => (
                          <li key={day} className={`flex justify-between gap-3 py-1.5 ${day === today ? 'font-bold text-brand-ink' : 'text-slate-700'}`} data-hours-day={day}>
                            <span>{WEEKDAYS[day]}{day === today ? ' (hoy)' : ''}</span>
                            <span className={dayHours(place.hours, day).length ? '' : 'text-slate-500'}>{hoursText(dayHours(place.hours, day))}</span>
                          </li>
                        ))}
                      </ul>
                    </div>
                  )}
                </section>
              );
            })}

            {(socials.length > 0 || data.phone) && (
              <section className="rounded-3xl border border-slate-200 bg-white p-4 sm:p-5 space-y-3" data-market-contact>
                <h2 className="text-base font-black text-brand-ink">Contacto</h2>
                <div className="flex flex-wrap gap-2">
                  {data.socials.whatsapp && (
                    <a href={socialUrl('whatsapp', data.socials.whatsapp)} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 px-3 py-2 text-xs font-bold text-white hover:bg-emerald-700" data-market-whatsapp>
                      <MessageCircle size={14} /> Escribir por WhatsApp
                    </a>
                  )}
                  {data.phone && (
                    <a href={`tel:${data.phone.replace(/[^\d+]/g, '')}`} className="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 px-3 py-2 text-xs font-bold text-brand-ink hover:bg-slate-50"><Phone size={14} /> {data.phone}</a>
                  )}
                  {socials.filter((key) => key !== 'whatsapp').map((key) => {
                    const Icon = SOCIAL_ICONS[key];
                    return (
                      <a key={key} href={socialUrl(key, data.socials[key] as string)} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 px-3 py-2 text-xs font-bold text-brand-ink hover:bg-slate-50" data-market-social={key}>
                        <Icon size={14} /> {SOCIAL_NAMES[key]}
                      </a>
                    );
                  })}
                </div>
              </section>
            )}

            <div className="flex justify-end px-1 text-xs text-slate-500">
              <ReportButton slug={card.slug} reasons={status.reasons} />
            </div>
          </aside>
        </div>
      </div>

      <div className="lg:hidden fixed inset-x-0 z-30 px-4 pb-2 pointer-events-none" style={{ bottom: 'var(--site-bar, 0px)' }} data-market-sticky>
        <Link href={card.booking_path} className="pointer-events-auto flex w-full items-center justify-center gap-2 rounded-2xl bg-cta px-4 py-3.5 text-sm font-bold text-cta-on shadow-lg hover:bg-cta-hover">
          <CalendarCheck size={17} /> Reservar{from ? ` · desde ${from}` : ''}
        </Link>
      </div>
      <InstallApp app={own?.app} />
    </ListingShell>
  );
}
