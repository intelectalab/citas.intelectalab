'use client';

import { Fragment, type ReactNode } from 'react';
import { ChevronDown, MapPin, MessageCircle, Phone } from 'lucide-react';
import { SOCIAL_ICONS, SOCIAL_NAMES, socialLink, telOf, type PublicInfo } from '@/features/booking/components/PublicBookingPage';
import { WEEKDAYS, WEEK_ORDER, hoursText } from '@/features/marketplace/public/market';
import SitePackages from './SitePackages';
import { giftCardLink } from '@/features/gift-cards/chosen';
import SiteReviewsBlock, { SiteStars } from './SiteReviewsBlock';
import type { PublicSite, SiteSectionKey } from './types';

const LINKS: Partial<Record<SiteSectionKey, string>> = { packages: 'Paquetes', photos: 'Fotos', works: 'Trabajos', reviews: 'Comentarios', faq: 'Preguntas' };
const TITLE = 'text-2xl font-black tracking-tight text-brand-ink @3xl:text-3xl';
const WRAP = 'mx-auto max-w-6xl px-5';

const sized = (url: string, size: number) => `${url}${url.includes('?') ? '&' : '?'}size=${size}`;
const initialsOf = (name: string) => name.split(/\s+/).filter(Boolean).slice(0, 2).map((word) => word[0]).join('').toUpperCase();

type Props = {
  info: PublicInfo;
  site: PublicSite;
  slug: string;
  booking: ReactNode;
  app?: ReactNode;
  footer?: ReactNode;
  preview?: boolean;
  onOffer?: (service: string | null) => void;
};

function Hours({ info }: { info: PublicInfo }) {
  const branches = info.branches ?? [];
  return (
    <div className="space-y-6">
      <h2 className={TITLE}>Horario y ubicación</h2>
      {branches.map((branch) => (
        <div key={branch.id} className="space-y-3" data-site-branch={branch.id}>
          {branches.length > 1 && <h3 className="font-bold text-ink">{branch.name}</h3>}
          {Object.values(branch.hours ?? {}).some((slots) => slots.length > 0) && (
            <dl className="divide-y divide-slate-200 text-sm">
              {WEEK_ORDER.map((day) => (
                <div key={day} className="flex justify-between gap-4 py-2"><dt className="text-ink-soft">{WEEKDAYS[day]}</dt><dd className="text-right font-bold text-ink">{hoursText(branch.hours?.[String(day)] ?? [])}</dd></div>
              ))}
            </dl>
          )}
          {branch.address && <p className="flex items-start gap-2 text-sm text-ink"><MapPin size={16} className="mt-0.5 shrink-0 text-brand-accent" /> {branch.address}</p>}
          <div className="flex flex-wrap gap-2">
            {branch.map_url && <a href={branch.map_url} target="_blank" rel="noopener noreferrer" className="rounded-xl border border-slate-300 bg-white px-3.5 py-2 text-sm font-bold text-brand-ink hover:border-brand-accent">Cómo llegar</a>}
            {(branch.phone ?? info.contact?.phone) && <a href={telOf((branch.phone ?? info.contact?.phone)!)} className="inline-flex items-center gap-1.5 rounded-xl border border-slate-300 bg-white px-3.5 py-2 text-sm font-bold text-brand-ink hover:border-brand-accent"><Phone size={14} /> Llamar</a>}
          </div>
        </div>
      ))}
    </div>
  );
}

export default function SiteView({ info, site, slug, booking, app, footer, preview = false, onOffer }: Props) {
  const sections = site.sections ?? [];
  const beside = sections.slice(0, sections.findIndex((key) => key !== 'about' && key !== 'team') < 0 ? sections.length : sections.findIndex((key) => key !== 'about' && key !== 'team'));
  const rest = sections.slice(beside.length);
  const faqLast = rest[rest.length - 1] === 'faq';
  const middle = faqLast ? rest.slice(0, -1) : rest;
  const reviews = site.reviews ?? null;
  const whatsapp = info.page.socials.whatsapp;
  const state = (info.branches ?? []).find((b) => b.state?.open)?.state ?? (info.branches ?? []).find((b) => b.state)?.state ?? null;
  const socials = (Object.entries(info.page.socials) as [keyof typeof SOCIAL_ICONS, string | null][]).filter(([key, value]) => value && key !== 'whatsapp');

  const about = site.about && (
    <div className="space-y-3" data-site-section="about">
      <h2 className={TITLE}>Sobre nosotros</h2>
      <p className="whitespace-pre-line break-words text-base text-ink">{site.about}</p>
    </div>
  );

  const team = (
    <div className="space-y-3" data-site-section="team">
      <h2 className={beside.includes('about') ? 'text-lg font-black text-brand-ink' : TITLE}>Quiénes te atienden</h2>
      <ul className="grid grid-cols-1 gap-3 @xl:grid-cols-2">
        {(site.team ?? []).map((person) => (
          <li key={person.id} className="flex items-center gap-3 rounded-2xl bg-white p-3.5 text-sm">
            {person.photo ? <img src={person.photo} alt="" loading="lazy" className="h-12 w-12 shrink-0 rounded-full object-cover" /> : <span aria-hidden="true" className="grid h-12 w-12 shrink-0 place-items-center rounded-full bg-brand text-sm font-bold text-white">{initialsOf(person.name)}</span>}
            <span className="min-w-0"><b className="block text-ink">{person.name}</b>{(person.role || person.bio) && <span className="line-clamp-2 text-ink-soft">{person.role || person.bio}</span>}</span>
          </li>
        ))}
      </ul>
    </div>
  );

  const faq = (
    <div className="space-y-4" data-site-section="faq">
      <h2 className={TITLE} id="faq">Preguntas frecuentes</h2>
      <div className="border-t border-slate-200">
        {(site.faq ?? []).map((item, index) => (
          <details key={index} className="group border-b border-slate-200">
            <summary className="flex cursor-pointer list-none items-center justify-between gap-3 py-3.5 text-base font-bold text-ink">{item.q}<ChevronDown size={18} className="shrink-0 transition-transform group-open:rotate-180" aria-hidden="true" /></summary>
            <p className="whitespace-pre-line break-words pb-4 text-sm text-ink-soft">{item.a}</p>
          </details>
        ))}
      </div>
    </div>
  );

  const content: Partial<Record<SiteSectionKey, ReactNode>> = {
    about,
    team,
    faq,
    photos: (
      <div className="space-y-5" data-site-section="photos">
        <h2 className={TITLE}>Fotos</h2>
        <ul className="grid grid-cols-2 gap-3 @3xl:grid-cols-4">
          {(site.photos ?? []).map((photo, index) => (
            <li key={photo.id}>
              <figure>
                <a href={photo.url} target="_blank" rel="noopener noreferrer" className="block aspect-[4/3] overflow-hidden rounded-2xl bg-slate-200" aria-label={`Ver más grande: ${photo.caption ?? `foto ${index + 1}`}`}>
                  <img src={photo.small} alt={photo.caption ?? `Foto ${index + 1} de ${info.page.title}`} loading="lazy" decoding="async" className="h-full w-full object-cover" />
                </a>
                {photo.caption && <figcaption className="mt-1.5 text-sm text-ink-soft">{photo.caption}</figcaption>}
              </figure>
            </li>
          ))}
        </ul>
      </div>
    ),
    works: (
      <div className="space-y-5" data-site-section="works">
        <h2 className={TITLE}>Nuestros trabajos</h2>
        <ul className="grid grid-cols-1 gap-4 @xl:grid-cols-2 @3xl:grid-cols-3">
          {(site.works ?? []).map((work) => (
            <li key={work.id} className="overflow-hidden rounded-2xl border border-slate-200 bg-white" data-site-work={work.id}>
              <div className={`grid gap-0.5 ${work.before ? 'grid-cols-2' : 'grid-cols-1'}`}>
                {([['Antes', work.before], ['Después', work.after]] as const).filter(([, url]) => url).map(([label, url]) => (
                  <figure key={label} className="relative aspect-square bg-slate-200">
                    <img src={sized(url!, 640)} alt={`${label}${work.service ? `: ${work.service}` : ''}`} loading="lazy" decoding="async" className="h-full w-full object-cover" />
                    {work.before && <figcaption className="absolute bottom-2 left-2 rounded-md bg-white px-2 py-0.5 text-xs font-bold text-ink">{label}</figcaption>}
                  </figure>
                ))}
              </div>
              <div className="p-3.5 text-sm">
                {(work.caption || work.service) && <p className="break-words font-bold text-ink">{work.caption ?? work.service}</p>}
                <p className="text-ink-soft">{work.caption && work.service ? `${work.service} · ` : ''}{work.professional}</p>
              </div>
            </li>
          ))}
        </ul>
      </div>
    ),
    packages: (
      <div className="space-y-5" data-site-section="packages">
        <h2 className={TITLE}>Paquetes</h2>
        <SitePackages packages={site.packages} slug={slug} signup={info.portal_signup} demo={info.demo ?? false} preview={preview} />
      </div>
    ),
    reviews: <div data-site-section="reviews"><SiteReviewsBlock key={reviews?.items[0]?.id ?? 'none'} reviews={reviews} company={info.page.title} slug={slug} canAsk={site.can_ask_review ?? false} captchaKey={info.captcha_site_key ?? null} preview={preview} /></div>,
  };

  return (
    <div className="@container" data-site-view>
      <header className={`${preview ? '' : 'sticky top-0'} z-30 border-b border-slate-200 bg-white`}>
        <div className={`${WRAP} flex items-center gap-3 py-2.5`}>
          {info.brand.logo ? <img src={info.brand.logo} alt="" className="h-10 w-10 shrink-0 rounded-xl object-contain" /> : <span aria-hidden="true" className="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-brand text-sm font-bold text-white">{info.initials}</span>}
          <span className="min-w-0 flex-1 truncate font-bold text-ink">{info.page.title}</span>
          <nav aria-label="Secciones" className="hidden items-center gap-5 text-sm @3xl:flex">
            {sections.filter((key) => LINKS[key]).map((key) => <a key={key} href={`#${key}`} className="text-ink-soft hover:text-brand-ink">{LINKS[key]}</a>)}
            <a href="#ubicacion" className="text-ink-soft hover:text-brand-ink">Ubicación</a>
          </nav>
          {info.open && <a href="#reservar" className="shrink-0 rounded-xl bg-cta px-4 py-2 text-sm font-bold text-cta-on hover:bg-cta-hover">Reservar</a>}
        </div>
      </header>

      <main>
        <section className="bg-brand text-white" data-site-hero>
          <div className={`grid ${info.page.cover_url ? '@3xl:grid-cols-2' : ''}`}>
            {info.page.cover_url && (
              <div className="aspect-[16/10] bg-slate-200 @3xl:order-2 @3xl:aspect-auto @3xl:min-h-[28rem]">
                <img src={sized(info.page.cover_url, 1600)} srcSet={`${sized(info.page.cover_url, 640)} 640w, ${sized(info.page.cover_url, 1600)} 1600w`} sizes="(min-width: 768px) 50vw, 100vw" alt={`${info.page.title} por dentro`} fetchPriority="high" className="h-full w-full object-cover" />
              </div>
            )}
            <div className="flex flex-col justify-center gap-4 px-5 py-10 @3xl:py-16 @3xl:pl-[max(1.25rem,calc((100cqw-69.5rem)/2))] @3xl:pr-10">
              <h1 className="text-4xl font-black leading-tight tracking-tight @3xl:text-5xl">{info.page.title}</h1>
              {info.page.description && <p className="max-w-prose whitespace-pre-line text-base">{info.page.description}</p>}
              {reviews?.average != null && <a href="#reviews" className="inline-flex w-fit items-center gap-2 text-sm"><SiteStars value={reviews.average} className="text-white" size={16} /> {reviews.average.toFixed(1)}, {reviews.comments} {reviews.comments === 1 ? 'comentario' : 'comentarios'}</a>}
              {state && <p className="flex items-center gap-2 text-sm" data-site-state><span aria-hidden="true" className={`h-2 w-2 rounded-full ${state.open ? 'bg-emerald-400' : 'bg-slate-300'}`} /> {state.text}</p>}
              <div className="flex flex-wrap gap-2.5">
                {info.open && <a href="#reservar" className="rounded-xl bg-cta px-5 py-3 text-sm font-bold text-cta-on hover:bg-cta-hover">Reservar cita</a>}
                {whatsapp && <a href={socialLink('whatsapp', whatsapp)} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-2 rounded-xl bg-white px-5 py-3 text-sm font-bold text-brand-ink"><MessageCircle size={16} /> Escribir por WhatsApp</a>}
              </div>
            </div>
          </div>
        </section>

        {site.offer && (
          <section className="bg-cta text-cta-on" data-site-offer>
            <div className={`${WRAP} flex flex-wrap items-center justify-between gap-4 py-5`}>
              <div><h2 className="text-xl font-bold">{site.offer.title}</h2>{site.offer.text && <p className="text-sm">{site.offer.text}</p>}</div>
              {info.open && <a href="#reservar" onClick={() => onOffer?.(site.offer?.service_id ?? null)} className="rounded-xl bg-brand px-5 py-3 text-sm font-bold text-white hover:bg-brand-hover">Aprovechar</a>}
            </div>
          </section>
        )}

        <section className="bg-brand-tint">
          <div className={`${WRAP} grid gap-8 py-10 @3xl:py-14 ${beside.length ? '@3xl:grid-cols-2' : ''}`}>
            {beside.length > 0 && <div className="space-y-6">{beside.map((key) => <Fragment key={key}>{content[key]}</Fragment>)}</div>}
            <div id="reservar" className={`min-w-0 scroll-mt-20 ${beside.length ? '' : 'mx-auto w-full max-w-2xl'}`}>{booking}</div>
          </div>
        </section>

        {middle.map((key, index) => (
          <section key={key} id={key} className={`scroll-mt-16 ${index % 2 ? 'bg-brand-tint' : 'bg-white'}`}>
            <div className={`${WRAP} py-10 @3xl:py-14`}>{content[key]}</div>
          </section>
        ))}
        {!sections.includes('reviews') && site.can_ask_review && (
          <section id="reviews" className="bg-white"><div className={`${WRAP} py-10`}>{content.reviews}</div></section>
        )}

        {site.gift_cards && (
          <section id="regalar" className="scroll-mt-16 bg-cta text-cta-on" data-site-gift-cards>
            <div className={`${WRAP} flex flex-wrap items-center justify-between gap-4 py-8`}>
              <div><h2 className="text-xl font-bold">Regala una gift card</h2><p className="text-sm">Elige el monto y le llega por correo el día que quieras.</p></div>
              {preview ? <span className="rounded-xl bg-brand px-5 py-3 text-sm font-bold text-white">Regalar</span> : <a href={giftCardLink(slug, info.portal_signup)} className="rounded-xl bg-brand px-5 py-3 text-sm font-bold text-white hover:bg-brand-hover">Regalar</a>}
            </div>
          </section>
        )}

        <section id="ubicacion" className={`scroll-mt-16 ${middle.length % 2 ? 'bg-brand-tint' : 'bg-white'}`}>
          <div className={`${WRAP} grid gap-10 py-10 @3xl:py-14 ${faqLast ? '@3xl:grid-cols-2' : 'max-w-3xl'}`}>
            <Hours info={info} />
            {faqLast && faq}
          </div>
        </section>
      </main>

      {app}

      <footer className="border-t border-slate-200 bg-white">
        <div className={`${WRAP} space-y-4 py-6`}>
          {(socials.length > 0 || info.blog) && (
            <div className="flex flex-wrap justify-center gap-2">
              {socials.map(([key, value]) => { const Icon = SOCIAL_ICONS[key]; return <a key={key} href={socialLink(key, value!)} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1.5 rounded-full border border-slate-200 px-3 py-1.5 text-xs font-bold text-brand-ink hover:border-brand-accent"><Icon size={14} /> {SOCIAL_NAMES[key]}</a>; })}
              {info.blog && <a href={`/reservar/${slug}/blog`} className="rounded-full border border-slate-200 px-3 py-1.5 text-xs font-bold text-brand-ink hover:border-brand-accent">Blog</a>}
            </div>
          )}
          {footer}
        </div>
      </footer>
    </div>
  );
}
