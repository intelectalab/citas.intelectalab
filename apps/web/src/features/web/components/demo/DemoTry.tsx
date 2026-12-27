'use client';

import { useState } from 'react';
import Link from 'next/link';
import type { WebBusinessType } from '../../web';
import { toneVars } from '../../rubros';
import RubroPhoto from '../RubroPhoto';
import type { SiteImageData } from '../SiteImage';

export default function DemoTry({ types, images, allowSignup }: { types: Pick<WebBusinessType, 'slug' | 'short_name' | 'tagline' | 'tones' | 'examples' | 'own_name'>[]; images?: Record<string, SiteImageData>; allowSignup: boolean }) {
  const [slug, setSlug] = useState(types[0]?.slug);
  const type = types.find((item) => item.slug === slug);
  if (!type) return null;

  return (
    <section style={toneVars(type)} className="bg-[var(--s)] py-16 sm:py-20" data-demo-try={slug}>
      <div className="max-w-6xl mx-auto px-4 sm:px-6 space-y-5">
        <div><h2 className="text-3xl sm:text-[2.4rem] leading-tight font-semibold tracking-tight text-brand-ink">¿No quieres esperar? Pruébalo ahora</h2><p className="mt-2 text-lg text-ink-soft">Elige tu rubro y mira con qué empieza tu cuenta.</p></div>
        <div role="group" aria-label="Rubro" className="flex flex-wrap gap-2">{types.map((item) => <button key={item.slug} type="button" aria-pressed={item.slug === slug} onClick={() => setSlug(item.slug)} className={`min-h-11 rounded-lg border px-3.5 text-[15px] font-semibold cursor-pointer ${item.slug === slug ? 'border-[var(--d)] bg-[var(--d)] text-[var(--dt)]' : 'border-slate-500 bg-white text-ink'}`}>{item.short_name}</button>)}</div>
        <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
          <div className="grid grid-cols-1 sm:grid-cols-[14rem_1fr] overflow-hidden rounded-3xl bg-white"><div className="h-52 sm:h-full sm:min-h-56 bg-[var(--d)]"><RubroPhoto image={images?.[`rubro:${slug}`]} sizes="(min-width: 640px) 224px, 100vw" /></div><div className="self-center p-6 space-y-2"><h3 className="text-2xl font-semibold text-ink">Mira qué trae</h3><p className="text-ink-soft">{type.tagline ?? 'Servicios, ficha y reglas ya cargados.'}</p><Link href={`/rubros/${type.slug}`} className="inline-block font-semibold text-ink underline underline-offset-4">Ver {type.short_name}</Link></div></div>
          <div className="rounded-3xl bg-[var(--d)] p-6 sm:p-8 text-[var(--dt)] space-y-3"><h3 className="text-2xl font-semibold">Ábrelo como dueño</h3>{(type.examples ?? []).length > 0 && <p>Tu cuenta empieza con servicios como {(type.examples ?? []).slice(0, 3).join(', ')}.</p>}{allowSignup ? <Link href={`/register?rubro=${type.slug}`} data-cta="demo-try" className="inline-flex min-h-12 items-center rounded-lg bg-[var(--a)] px-5 font-semibold text-[var(--at)]">Empieza gratis</Link> : <p>El registro está cerrado por ahora.</p>}</div>
        </div>
      </div>
    </section>
  );
}
