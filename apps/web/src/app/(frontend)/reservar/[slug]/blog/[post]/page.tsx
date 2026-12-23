import type { Metadata } from 'next';
import Link from 'next/link';
import { notFound } from 'next/navigation';
import { ArrowLeft, CalendarClock, Clock } from 'lucide-react';
import { CompanyBlogShell, CompanyPostCards, companyBlogPost } from '@/features/booking/components/CompanyBlog';
import CountPostView from '@/features/booking/components/CountPostView';
import { siteOfSlug } from '@/features/web/api';
import { jsonLd, shortDate } from '@/features/web/web';
import { sanitizeHtml } from '@/lib/richText';

export const revalidate = 60;

export async function generateMetadata({ params }: { params: Promise<{ slug: string; post: string }> }): Promise<Metadata> {
  const { slug, post: postSlug } = await params;
  const [data, site] = await Promise.all([companyBlogPost(slug, postSlug), siteOfSlug(slug)]);
  if (!data) return { title: 'Artículo no encontrado', robots: { index: false } };
  const { post, company } = data;
  const title = post.seo_title || `${post.title} · ${company.name}`;
  const description = post.seo_description || post.excerpt || undefined;
  const url = `${site?.canonical_url ?? `/reservar/${company.slug}`}/blog/${post.slug}`;

  return {
    title: { absolute: title },
    description,
    alternates: { canonical: url },
    openGraph: { type: 'article', title, description, url, publishedTime: post.published_at ?? undefined, modifiedTime: post.updated_at, images: post.cover_url ? [{ url: post.cover_url, width: 1200, height: 630 }] : undefined },
    twitter: { card: post.cover_url ? 'summary_large_image' : 'summary', title, description },
  };
}

export default async function Page({ params }: { params: Promise<{ slug: string; post: string }> }) {
  const { slug, post: postSlug } = await params;
  const data = await companyBlogPost(slug, postSlug);
  if (!data) notFound();
  const { company, post, related } = data;
  const schema = {
    '@context': 'https://schema.org',
    '@type': 'BlogPosting',
    headline: post.title,
    description: post.seo_description || post.excerpt,
    datePublished: post.published_at,
    dateModified: post.updated_at,
    image: post.cover_url ?? undefined,
    author: { '@type': post.author ? 'Person' : 'Organization', name: post.author || company.name },
    publisher: { '@type': 'Organization', name: company.name },
    inLanguage: 'es-PE',
    ...(post.keyword ? { keywords: post.keyword } : {}),
  };

  return (
    <CompanyBlogShell company={company}>
      <script type="application/ld+json" dangerouslySetInnerHTML={jsonLd(schema)} />
      <CountPostView slug={company.slug} post={post.slug} />
      <article className="max-w-3xl mx-auto px-4 sm:px-6 py-8 sm:py-12 space-y-6" data-company-blog-post={post.slug}>
        <Link href={`/reservar/${company.slug}/blog`} className="inline-flex items-center gap-1.5 text-sm font-bold text-brand-link hover:text-brand-ink"><ArrowLeft size={16} /> Blog</Link>
        <header className="space-y-3">
          <h1 className="text-3xl sm:text-4xl font-black text-brand-ink tracking-tight leading-tight break-words">{post.title}</h1>
          {post.excerpt && <p className="text-slate-600 text-base">{post.excerpt}</p>}
          <p className="text-xs text-slate-500 flex flex-wrap items-center gap-x-2"><span>{post.author || company.name}</span> · <span>{shortDate(post.published_at)}</span> · <span className="inline-flex items-center gap-1"><Clock size={12} /> {post.reading_minutes} min de lectura</span></p>
        </header>
        {post.cover_url && <img src={post.cover_url} alt="" className="w-full rounded-2xl border border-slate-200 aspect-[1200/630] object-cover" />}
        <div className="rich-text text-slate-700 text-base" dangerouslySetInnerHTML={{ __html: sanitizeHtml(post.body ?? '') }} />
        {company.booking_open && (
          <aside className="bg-white border border-slate-200 rounded-2xl p-5 flex flex-col sm:flex-row sm:items-center justify-between gap-3" data-post-book>
            <span className="font-bold text-brand-ink">¿Quieres que te atendamos? Reserva tu cita en línea.</span>
            <Link href={`/reservar/${company.slug}#reservar`} className="shrink-0 inline-flex items-center justify-center gap-1.5 bg-brand hover:bg-brand-hover text-white font-bold text-sm px-5 py-2.5 rounded-xl"><CalendarClock size={16} /> Reservar</Link>
          </aside>
        )}
      </article>
      {related.length > 0 && (
        <section className="max-w-3xl mx-auto px-4 sm:px-6 pb-14 space-y-4">
          <h2 className="text-xl font-black text-brand-ink tracking-tight">Sigue leyendo</h2>
          <CompanyPostCards company={company} posts={related} />
        </section>
      )}
    </CompanyBlogShell>
  );
}
