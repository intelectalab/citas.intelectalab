import type { CSSProperties } from 'react';
import Link from 'next/link';
import type { WebBusinessType } from '../web';
import { DEFAULT_BIG, WALL_ORDER, sortTypes, toneVars, wallSpans } from '../rubros';
import RubroPhoto from './RubroPhoto';
import type { SiteImageData } from './SiteImage';
import css from './site.module.css';

export default function RubroWall({ types, images, big }: { types: WebBusinessType[]; images?: Record<string, SiteImageData>; big?: string[] }) {
  const list = sortTypes(types, WALL_ORDER);
  const wanted = big ?? DEFAULT_BIG;
  const isBig = (slug: string) => wanted.includes(slug);
  const bigOnes = list.filter((type) => isBig(type.slug));
  const spans = wallSpans(list.length, bigOnes.length);
  const place = spans.wide === 2 && bigOnes.length > 2 ? list.indexOf(bigOnes[2]) : list.length;

  const call = (
    <li key="otro" className={css.call} style={{ '--wide': spans.wide, '--medium': spans.medium, '--small': spans.small } as CSSProperties}>
      <Link href="/demostracion" data-cta="wall" className="h-full rounded-xl bg-brand-tint text-brand-ink p-4 sm:p-5 flex flex-col justify-center gap-1.5 hover:underline underline-offset-4">
        <span className="text-lg sm:text-xl font-semibold leading-tight">¿No ves tu negocio?</span>
        <span className="text-sm sm:text-base leading-snug">Hay una plantilla general. Te la mostramos.</span>
      </Link>
    </li>
  );

  const cells = list.map((type) => (
    <li key={type.slug} className={isBig(type.slug) ? css.big : undefined} style={toneVars(type)}>
      <Link href={`/rubros/${type.slug}`} className={css.cell} data-rubro={type.slug}>
        <RubroPhoto image={images?.[`rubro:${type.slug}`]} sizes={isBig(type.slug) ? '(min-width: 1024px) 370px, (min-width: 640px) 50vw, 100vw' : '(min-width: 1024px) 180px, (min-width: 640px) 25vw, 50vw'} />
        <span className={css.strip}>{type.short_name}{isBig(type.slug) && type.tagline && <small>{type.tagline}</small>}</span>
      </Link>
    </li>
  ));
  cells.splice(place, 0, call);

  return <ul className={css.wall} data-rubro-wall>{cells}</ul>;
}
