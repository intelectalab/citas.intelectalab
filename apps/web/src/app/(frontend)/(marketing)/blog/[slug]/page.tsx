import type { Metadata } from 'next';
import { notFound } from 'next/navigation';
import PostView from '@/features/web/components/blog/PostView';
import { webFind } from '@/features/web/api';
import { jsonLd, siteUrl } from '@/features/web/web';
import { getSite } from '@/features/web/site';

import type { SitioSchemas } from '@/types/panel';
export const revalidate = 60;

type Payload = SitioSchemas['BlogPostPage'];

async function load(slug: string): Promise<Payload | null> {
  return webFind<Payload>(`/web/blog/${encodeURIComponent(slug)}`);
}

export async function generateMetadata({ params }: { params: Promise<{ slug: string }> }): Promise<Metadata> {
  const { slug } = await params;
  const data = await load(slug);
  if (!data) return { title: 'Artículo no encontrado', robots: { index: false } };
  const { post } = data;
  const title = post.seo_title || post.title;
  const description = post.seo_description || post.excerpt || undefined;

  return {
    title: { absolute: title },
    description,
    alternates: { canonical: `/blog/${post.slug}` },
    openGraph: { type: 'article', title, description, url: `/blog/${post.slug}`, publishedTime: post.published_at ?? undefined, modifiedTime: post.updated_at, images: post.cover_url ? [{ url: post.cover_url, width: 1200, height: 630 }] : undefined },
    twitter: { card: post.cover_url ? 'summary_large_image' : 'summary', title, description },
  };
}

export default async function PostPage({ params }: { params: Promise<{ slug: string }> }) {
  const { slug } = await params;
  const [data, { site, images }] = await Promise.all([load(slug), getSite()]);
  if (!data) notFound();

  const { post } = data;
  const url = await siteUrl(site);
  const schema = {
    '@context': 'https://schema.org',
    '@type': 'BlogPosting',
    headline: post.title,
    description: post.seo_description || post.excerpt,
    datePublished: post.published_at,
    dateModified: post.updated_at,
    image: post.cover_url ?? undefined,
    author: { '@type': post.author ? 'Person' : 'Organization', name: post.author || site.product_name },
    publisher: { '@type': 'Organization', name: site.legal_name || site.product_name },
    mainEntityOfPage: `${url}/blog/${post.slug}`,
    inLanguage: 'es-PE',
    ...(post.keyword ? { keywords: post.keyword } : {}),
    ...(post.business_type_name ? { articleSection: post.business_type_name } : {}),
    ...((post.views ?? 0) > 0 ? { interactionStatistic: { '@type': 'InteractionCounter', interactionType: 'https://schema.org/ReadAction', userInteractionCount: post.views } } : {}),
  };
  const breadcrumb = {
    '@context': 'https://schema.org',
    '@type': 'BreadcrumbList',
    itemListElement: [
      { '@type': 'ListItem', position: 1, name: 'Inicio', item: url },
      { '@type': 'ListItem', position: 2, name: 'Blog', item: `${url}/blog` },
      { '@type': 'ListItem', position: 3, name: post.title, item: `${url}/blog/${post.slug}` },
    ],
  };

  return (
    <>
      <script type="application/ld+json" dangerouslySetInnerHTML={jsonLd([schema, breadcrumb])} />
      <PostView data={data} site={site} images={images} />
    </>
  );
}
