import Link from 'next/link';
import type { SiteContent, SiteTestimonial } from '../web';

const WRAP = 'max-w-6xl mx-auto px-4 sm:px-6';
const TITLE = 'text-3xl sm:text-[2.6rem] leading-[1.12] font-semibold tracking-tight text-brand-ink text-balance';

export function TrustBadges({ badges }: { badges: SiteContent['trust_badges'] }) {
  if (badges.length === 0) return null;

  return (
    <section className={`${WRAP} py-10`} aria-label="Sellos de confianza" data-trust-badges>
      <ul className="flex flex-wrap gap-x-10 gap-y-4 border-y border-slate-200 py-6">
        {badges.map((badge) => <li key={badge.label} className="leading-snug"><strong className="block font-semibold text-brand-ink">{badge.label}</strong>{badge.detail && <span className="text-ink-soft">{badge.detail}</span>}</li>)}
      </ul>
    </section>
  );
}

export function Results({ items }: { items: SiteContent['results'] }) {
  if (items.length === 0) return null;

  return (
    <section className="bg-brand-tint py-12 sm:py-16" data-results>
      <dl className={`${WRAP} grid grid-cols-2 lg:grid-cols-4 gap-8`}>
        {items.map((item) => <div key={item.label} className="flex flex-col-reverse justify-end gap-1"><dt className="text-ink-soft">{item.label}</dt><dd className="text-4xl sm:text-5xl font-semibold tracking-tight text-brand-ink tabular-nums">{item.value}</dd></div>)}
      </dl>
    </section>
  );
}

export function Testimonials({ items, title = 'Lo que dicen quienes ya lo usan' }: { items: SiteTestimonial[]; title?: string }) {
  if (items.length === 0) return null;
  const [first, ...rest] = items.slice(0, 5);
  const who = (item: SiteTestimonial) => <figcaption><b className="block font-semibold text-brand-ink">{item.name}</b>{item.business && <span className="text-ink-muted">{item.business}</span>}{item.result && <span className="block text-emerald-700 font-semibold">{item.result}</span>}</figcaption>;

  return (
    <section className={`${WRAP} py-16 sm:py-24 space-y-9`} data-testimonials>
      <h2 className={TITLE}>{title}</h2>
      <div className={`grid grid-cols-1 ${rest.length ? 'lg:grid-cols-2' : ''} gap-10 lg:gap-16`}>
        <figure className="space-y-5"><blockquote className="text-2xl sm:text-3xl font-medium leading-snug text-brand-ink">{first.text}</blockquote>{who(first)}</figure>
        {rest.length > 0 && <div className="divide-y divide-slate-300">{rest.map((item, index) => <figure key={`${item.name}-${index}`} className="space-y-3 py-6 first:pt-0"><blockquote className="leading-relaxed text-ink-soft">{item.text}</blockquote>{who(item)}</figure>)}</div>}
      </div>
    </section>
  );
}

export function Partners({ partners, allowContact }: { partners: SiteContent['partners']; allowContact: boolean }) {
  if (!partners) return null;

  return (
    <section className={`${WRAP} py-14`} id="partners" data-partners>
      <div className="grid grid-cols-1 lg:grid-cols-2 gap-6 border-t border-slate-300 pt-10">
        <h2 className={TITLE}>{partners.title}</h2>
        <div className="space-y-3 text-ink-soft">
          {partners.text && <p className="text-lg">{partners.text}</p>}
          {partners.conditions && <details><summary className="cursor-pointer font-semibold text-brand-ink">Ver condiciones</summary><p className="mt-2 whitespace-pre-line">{partners.conditions}</p></details>}
          {allowContact && <Link href="/demostracion" className="inline-block font-semibold text-brand-ink underline underline-offset-4">Quiero ser distribuidor</Link>}
        </div>
      </div>
    </section>
  );
}
