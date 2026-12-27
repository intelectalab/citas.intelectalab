import Link from 'next/link';
import type { SitioSchemas } from '@/types/panel';
import { sanitizeHtml } from '@/lib/richText';
import type { SitePayload } from '../../web';
import { toneVars } from '../../rubros';
import type { SiteImageData } from '../SiteImage';
import { ClosingBand, PostCards, PostCover, postLine } from '../Sections';

export default function PostView({ data, site, images }: { data: SitioSchemas['BlogPostPage']; site: SitePayload; images?: Record<string, SiteImageData> }) {
  const { post, related } = data;
  const type = data.business_type ?? null;

  return (
    <>
      <article className="max-w-[49rem] mx-auto px-4 sm:px-6 py-10 sm:py-14 space-y-7" data-blog-post={post.slug}>
        <header className="space-y-3">
          <Link href="/blog" className="inline-block font-semibold text-brand-accent underline underline-offset-4 hover:text-brand-ink">Volver al blog</Link>
          <h1 className="text-4xl sm:text-[3.2rem] font-semibold leading-[1.06] tracking-tight text-brand-ink text-balance break-words">{post.title}</h1>
          <p className="text-ink-muted">{[postLine(post), `${post.reading_minutes} min de lectura`, post.author].filter(Boolean).join(', ')}</p>
        </header>
        <PostCover post={post} images={images} sizes="(min-width: 768px) 49rem, 100vw" className="w-full aspect-[2/1] rounded-2xl" priority />
        <div className="max-w-[42rem] space-y-6">
          {post.excerpt && <p className="text-xl sm:text-[1.4rem] leading-relaxed text-brand-ink">{post.excerpt}</p>}
          <div className="rich-text text-lg text-ink [&_h2]:mt-8 [&_h2]:text-[1.6rem] [&_h2]:tracking-tight [&_h2]:text-brand-ink [&_h3]:text-brand-ink" dangerouslySetInnerHTML={{ __html: sanitizeHtml(post.body ?? '') }} />
          {type && (
            <aside style={toneVars(type)} className="flex flex-wrap items-center justify-between gap-4 rounded-2xl bg-[var(--d)] p-6 text-[var(--dt)]" data-post-rubro-invite={type.slug}>
              <p className="text-lg font-semibold">Mira cómo funciona para {type.own_name || type.short_name.toLowerCase()}</p>
              <Link href={`/rubros/${type.slug}`} data-cta="post" className="inline-flex min-h-12 items-center rounded-lg bg-[var(--a)] px-5 font-semibold text-[var(--at)]">Ver qué trae</Link>
            </aside>
          )}
        </div>
      </article>
      {related.length > 0 && (
        <section className="max-w-6xl mx-auto px-4 sm:px-6 py-12 sm:py-16 space-y-7">
          <h2 className="text-3xl sm:text-[2.4rem] font-semibold tracking-tight text-brand-ink">Sigue leyendo</h2>
          <PostCards posts={related.slice(0, 3)} images={images} />
        </section>
      )}
      <ClosingBand title="Pruébalo con tu negocio" allowSignup={site.allow_signup} rubro={post.business_type ?? undefined} second={{ href: '/demostracion', label: 'Pedir una demostración' }} />
    </>
  );
}
