import type { Metadata } from 'next';
import Link from 'next/link';
import { ClosingBand, PostCards, PostCover, postLine } from '@/features/web/components/Sections';
import { webGet } from '@/features/web/api';
import { clip } from '@/features/web/web';
import { getSite } from '@/features/web/site';

import type { SitioSchemas } from '@/types/panel';
import { shareImages } from '@/lib/brand';
export const revalidate = 60;

type Payload = SitioSchemas['BlogPostsPage'];

export async function generateMetadata({ searchParams }: { searchParams: Promise<{ rubro?: string }> }): Promise<Metadata> {
  const { site } = await getSite();
  const { rubro } = await searchParams;
  const title = 'Blog: ideas para hacer crecer tu negocio';
  const description = clip(`Consejos prácticos de agenda, clientes, ventas y marketing para negocios de servicios, del equipo de ${site.product_name}.`);

  return { title, description, alternates: { canonical: '/blog' }, robots: rubro ? { index: false, follow: true } : undefined, openGraph: { title, description, url: '/blog', images: shareImages(site.product_name) } };
}

export default async function BlogPage({ searchParams }: { searchParams: Promise<{ rubro?: string }> }) {
  const { rubro } = await searchParams;
  const { site, business_types, images } = await getSite();
  const data = await webGet<Payload>(`/web/posts${rubro ? `?rubro=${encodeURIComponent(rubro)}` : ''}`);
  const posts = data?.items ?? [];
  const withPosts = new Set(data?.with_posts ?? []);
  const types = (data?.business_types ?? business_types).filter((type) => withPosts.has(type.slug));
  const [first, ...rest] = posts;
  const chip = (on: boolean) => `inline-flex min-h-11 items-center rounded-lg border px-4 text-[15px] font-semibold ${on ? 'border-brand bg-brand text-white' : 'border-slate-500 bg-white text-brand-ink hover:bg-slate-50'}`;

  return (
    <>
      <section className="max-w-6xl mx-auto px-4 sm:px-6 py-12 sm:py-20 space-y-8">
        <div className="max-w-3xl space-y-3">
          <h1 className="text-4xl sm:text-6xl font-semibold leading-[1.05] text-brand-ink tracking-tight">Blog</h1>
          <p className="text-lg text-ink-soft">Ideas prácticas para llenar tu agenda, cuidar a tus clientes y ordenar tu caja.</p>
        </div>
        {types.length > 0 && (
          <nav className="flex flex-wrap gap-2" aria-label="Filtrar por rubro">
            <Link href="/blog" aria-current={rubro ? undefined : 'page'} className={chip(!rubro)}>Todos</Link>
            {types.map((type) => <Link key={type.slug} href={`/blog?rubro=${type.slug}`} aria-current={rubro === type.slug ? 'page' : undefined} className={chip(rubro === type.slug)}>{type.short_name}</Link>)}
          </nav>
        )}
        {first ? (
          <div className="space-y-12">
            <Link href={`/blog/${first.slug}`} className="group grid grid-cols-1 lg:grid-cols-[1.35fr_1fr] gap-6 lg:gap-10 items-center" data-post-latest>
              <PostCover post={first} images={images} sizes="(min-width: 1024px) 40rem, 100vw" className="w-full aspect-[16/9] rounded-3xl" priority />
              <span className="space-y-3"><span className="block text-ink-muted">{postLine(first)}</span><span className="block text-3xl sm:text-4xl font-semibold leading-tight tracking-tight text-brand-ink text-balance group-hover:underline underline-offset-4">{first.title}</span>{first.excerpt && <span className="block text-lg text-ink-soft">{first.excerpt}</span>}</span>
            </Link>
            {rest.length > 0 && <PostCards posts={rest} images={images} />}
          </div>
        ) : <p className="text-lg text-ink-soft" data-blog-empty>Pronto publicaremos artículos{rubro ? ' para este rubro' : ''}.</p>}
        <a href="/blog/rss.xml" className="inline-block text-ink-soft underline underline-offset-4 hover:text-brand-ink">Seguir el blog por RSS</a>
      </section>
      <ClosingBand title="Pruébalo con tu negocio" allowSignup={site.allow_signup} second={{ href: '/demostracion', label: 'Pedir una demostración' }} />
    </>
  );
}
