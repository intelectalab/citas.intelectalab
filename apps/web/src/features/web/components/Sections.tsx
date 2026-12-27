import Link from 'next/link';
import SiteImage, { type SiteImageData } from './SiteImage';
import RubroPhoto from './RubroPhoto';
import { shortDate, type SiteFaq, type SitePayload, type WebPost } from '../web';

export function Faq({ items, lines = false }: { items: SiteFaq[]; lines?: boolean }) {
  return (
    <div className={lines ? 'divide-y divide-slate-300 border-b border-slate-300' : 'space-y-2.5'} data-faq>
      {items.map((item, index) => (
        <details key={item.q} open={lines && index === 0} className={`group ${lines ? '' : 'rounded-2xl border border-slate-200 bg-white px-5'}`}>
          <summary className="flex min-h-14 cursor-pointer list-none items-center justify-between gap-4 py-3 text-lg font-semibold text-brand-ink [&::-webkit-details-marker]:hidden">
            {item.q}
            <span className="shrink-0 text-2xl font-normal leading-none before:content-['+'] group-open:before:content-['−']" aria-hidden="true" />
          </summary>
          <p className="max-w-[65ch] pb-5 leading-relaxed text-ink-soft">{item.a}</p>
        </details>
      ))}
    </div>
  );
}

export function PostCover({ post, images, sizes, className, priority = false }: { post: WebPost; images?: Record<string, SiteImageData>; sizes: string; className: string; priority?: boolean }) {
  if (post.cover_url) return <SiteImage image={{ url: post.cover_url }} sizes={sizes} className={className} priority={priority} />;
  const image = post.business_type ? images?.[`rubro:${post.business_type}`] : null;
  if (image?.url) return <RubroPhoto image={image} sizes={sizes} className={`${className} bg-brand-tint`} priority={priority} inPost />;
  return <span className={`block bg-brand-tint ${className}`} aria-hidden="true" />;
}

export const postLine = (post: WebPost) => [post.business_type_name, shortDate(post.published_at)].filter(Boolean).join(', ');

export function PostCards({ posts, images }: { posts: WebPost[]; images?: Record<string, SiteImageData> }) {
  return (
    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-x-6 gap-y-10" data-post-cards>
      {posts.map((post) => (
        <Link key={post.id} href={`/blog/${post.slug}`} className="group block space-y-3">
          <PostCover post={post} images={images} sizes="(min-width: 1024px) 22rem, 100vw" className="w-full aspect-[8/5] rounded-2xl" />
          <span className="block text-[15px] text-ink-muted">{postLine(post)}</span>
          <span className="block text-xl font-semibold leading-snug text-brand-ink group-hover:underline underline-offset-4">{post.title}</span>
          {post.excerpt && <span className="block text-ink-soft line-clamp-3">{post.excerpt}</span>}
        </Link>
      ))}
    </div>
  );
}

export function SignupBand({ site, rubro }: { site: SitePayload; rubro?: string }) {
  return (
    <div className="w-full self-start rounded-3xl bg-brand p-6 sm:p-10 text-white space-y-4" data-signup-band>
      <h2 className="text-3xl sm:text-4xl font-semibold tracking-tight">{site.texts.cta_title}</h2>
      {site.texts.cta_text && <p className="text-lg">{site.texts.cta_text}</p>}
      {site.allow_signup
        ? <Link href={rubro ? `/register?rubro=${rubro}` : '/register'} data-cta="band" className="inline-flex min-h-12 items-center rounded-lg bg-white px-6 font-semibold text-brand-ink hover:bg-slate-100">Crear mi cuenta gratis</Link>
        : <p className="font-semibold">El registro está cerrado por ahora{site.email ? `: escríbenos a ${site.email}` : ''}.</p>}
    </div>
  );
}

export function ClosingBand({ title, text, allowSignup, rubro, second }: { title: string; text?: string | null; allowSignup: boolean; rubro?: string; second: { href: string; label: string } }) {
  return (
    <section className="bg-brand-hover text-white" data-closing-band>
      <div className="max-w-6xl mx-auto px-4 sm:px-6 py-10 sm:py-12 flex flex-wrap items-center justify-between gap-5">
        <div className="space-y-1"><h2 className="text-2xl sm:text-3xl font-semibold tracking-tight">{title}</h2>{text && <p>{text}</p>}</div>
        <div className="flex flex-wrap gap-3">
          {allowSignup && <Link href={rubro ? `/register?rubro=${rubro}` : '/register'} data-cta="closing" className="inline-flex min-h-12 items-center rounded-lg bg-cta px-5 font-semibold text-cta-on hover:bg-cta-hover">Empieza gratis</Link>}
          <Link href={second.href} className="inline-flex min-h-12 items-center rounded-lg border border-white px-5 font-semibold hover:bg-black/20">{second.label}</Link>
        </div>
      </div>
    </section>
  );
}
