import type { CSSProperties } from 'react';
import Link from 'next/link';
import type { WebBusinessType } from '../web';
import { fillSpan, toneVars } from '../rubros';
import RubroPhoto from './RubroPhoto';
import type { SiteImageData } from './SiteImage';
import css from './site.module.css';

export default function RubroMosaic({ types, images, four = false, priority = false }: { types: WebBusinessType[]; images?: Record<string, SiteImageData>; four?: boolean; priority?: boolean }) {
  const count = types.length;
  const even = !four && count === 3;
  const vars = four || even ? {} : { '--last': 1 + (fillSpan(count + 3, 4) % 4), '--last-small': 1 + (fillSpan(count + 1, 2) % 2) };

  return (
    <ul className={`${css.mosaic} ${even ? css.even : ''} ${four ? css.four : ''}`} style={vars as CSSProperties} data-rubro-mosaic={count}>
      {types.map((type, index) => (
        <li key={type.slug} style={toneVars(type)}>
          <Link href={`/rubros/${type.slug}`} className={css.tile} data-rubro={type.slug}>
            <RubroPhoto image={images?.[`rubro:${type.slug}`]} sizes={index === 0 && !four ? '(min-width: 1024px) 560px, 100vw' : '(min-width: 1024px) 280px, 50vw'} priority={priority && index === 0} />
            <span className={css.sign}>
              <b>{type.short_name}</b>
              {type.tagline && <span>{type.tagline}</span>}
              {!four && (type.examples ?? []).length > 0 && <span className={css.more}><span>{(type.examples ?? []).slice(0, 3).map((name) => <i key={name}>{name}</i>)}</span></span>}
            </span>
          </Link>
        </li>
      ))}
    </ul>
  );
}
