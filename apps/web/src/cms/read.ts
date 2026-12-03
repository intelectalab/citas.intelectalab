import 'server-only';
import { cache } from 'react';
import type { Payload } from 'payload';
import type { SiteData, SiteFaq, SiteTestimonial, WebBusinessType, WebPost } from '@/features/web/web';

type Doc = Record<string, any>;

let failedAt = 0;

export const cmsPayload = cache(async (): Promise<Payload | null> => {
  if (!process.env.CMS_DATABASE_URL || Date.now() - failedAt < 30_000) return null;
  try {
    const [{ getPayload }, { default: config }] = await Promise.all([import('payload'), import('@payload-config')]);
    return await getPayload({ config });
  } catch (error) {
    failedAt = Date.now();
    console.error('Gestor de contenidos no disponible; el sitio usa el contenido de la consola.', error);
    return null;
  }
});

export const cmsLanding = cache(async (): Promise<Doc | null> => {
  const payload = await cmsPayload();
  if (!payload) return null;
  try {
    const doc = await payload.findGlobal({ slug: 'landing-home', depth: 1 });
    return doc?.seededAt ? (doc as Doc) : null;
  } catch {
    return null;
  }
});

const mediaUrl = (media: unknown, size?: 'card' | 'social'): string | null => {
  if (!media || typeof media !== 'object') return null;
  const item = media as Doc;
  return (size && item.sizes?.[size]?.url) || item.url || null;
};

const text = (value: unknown): string | null => (typeof value === 'string' && value.trim() ? value.trim() : null);

const pairs = (rows: unknown, keys: string[]): Record<string, string | null>[] =>
  (Array.isArray(rows) ? rows : []).map((row: Doc) => Object.fromEntries(keys.map((key) => [key, text(row?.[key])])));

const testimonialsOf = (landing: Doc): SiteTestimonial[] =>
  (Array.isArray(landing.testimonials) ? landing.testimonials : []).map((row: Doc) => ({
    text: row.text,
    name: row.name,
    business: text(row.business),
    rubro: typeof row.rubro === 'object' && row.rubro ? row.rubro.rubro ?? null : null,
    result: text(row.result),
  }));

export async function cmsTestimonials(rubro: string): Promise<SiteTestimonial[] | null> {
  const landing = await cmsLanding();
  return landing ? testimonialsOf(landing).filter((item) => item.rubro === rubro) : null;
}

export async function withCms(data: SiteData): Promise<SiteData> {
  const landing = await cmsLanding();
  if (!landing) return data;
  const site = data.site;
  const base = site.content;
  const video = landing.video ?? {};
  const partners = landing.partners ?? {};
  const posts = await cmsPosts({ limit: 3, types: data.business_types });

  return {
    ...data,
    posts: posts ?? data.posts,
    site: {
      ...site,
      seo_title: text(landing.meta?.title),
      seo_description: text(landing.meta?.description),
      faq: pairs(landing.faq, ['q', 'a']).filter((row) => row.q && row.a) as unknown as SiteFaq[],
      texts: {
        rubros_title: text(landing.rubrosTitle) ?? site.texts.rubros_title,
        rubros_text: text(landing.rubrosText) ?? '',
        pricing_title: text(landing.pricingTitle) ?? site.texts.pricing_title,
        pricing_text: text(landing.pricingText) ?? '',
        cta_title: text(landing.ctaTitle) ?? site.texts.cta_title,
        cta_text: text(landing.ctaText) ?? '',
      },
      landing: {
        tag: text(landing.tag),
        title: text(landing.title) ?? undefined,
        highlight: text(landing.highlight),
        description: text(landing.description),
        primary_button: text(landing.primaryButton) ?? undefined,
        secondary_button: text(landing.secondaryButton) ?? undefined,
        plans_title: text(landing.plansTitle) ?? undefined,
        plans_text: text(landing.plansText),
        image_url: mediaUrl(landing.image),
        cards: (Array.isArray(landing.cards) ? landing.cards : []).map((card: Doc) => ({ icon: card.icon, title: card.title, text: text(card.text) })),
      },
      content: {
        promo: base?.promo ?? null,
        popup: base?.popup ?? null,
        demo: base?.demo ?? true,
        hero_video: text(landing.heroVideo),
        video: text(video.url) ? { url: video.url, title: text(video.title), chapters: pairs(video.chapters, ['time', 'label']) as { time: string; label: string }[] } : null,
        trust_badges: pairs(landing.trustBadges, ['label', 'detail']) as { label: string; detail: string | null }[],
        results: pairs(landing.results, ['value', 'label']) as { value: string; label: string }[],
        testimonials: testimonialsOf(landing),
        partners: partners.enabled && text(partners.title) ? { title: partners.title, text: text(partners.text), conditions: text(partners.conditions) } : null,
      },
    },
  };
}

function lexicalText(node: unknown): string {
  if (!node || typeof node !== 'object') return '';
  const item = node as Doc;
  return `${typeof item.text === 'string' ? item.text : ''} ${(Array.isArray(item.children) ? item.children : []).map(lexicalText).join(' ')}`;
}

async function lexicalHtml(content: unknown): Promise<string> {
  if (!content || typeof content !== 'object') return '';
  const { convertLexicalToHTML } = await import('@payloadcms/richtext-lexical/html');
  return convertLexicalToHTML({ data: content as never, disableContainer: true });
}

async function presentPost(doc: Doc, types: WebBusinessType[], withBody: boolean): Promise<WebPost> {
  const rubro = typeof doc.rubro === 'object' && doc.rubro ? (doc.rubro.rubro as string) : null;
  const words = lexicalText(doc.content?.root).split(/\s+/).filter(Boolean).length;
  return {
    id: String(doc.id),
    slug: doc.slug,
    title: doc.title,
    excerpt: text(doc.excerpt),
    business_type: rubro,
    business_type_name: rubro ? types.find((type) => type.slug === rubro)?.name ?? doc.rubro.name ?? null : null,
    seo_title: text(doc.meta?.title),
    seo_description: text(doc.meta?.description),
    cover_url: mediaUrl(doc.cover, 'social') ?? mediaUrl(doc.meta?.image, 'social'),
    status: doc._status === 'published' ? 'published' : 'draft',
    published_at: doc.publishedAt ?? null,
    updated_at: doc.updatedAt,
    author: text(doc.author),
    reading_minutes: Math.max(1, Math.ceil(words / 200)),
    body: withBody ? await lexicalHtml(doc.content) : null,
    keyword: text(doc.keyword),
    views: Number(doc.views ?? 0),
  };
}

const publishedWhere = (extra: Doc = {}) => ({ and: [{ _status: { equals: 'published' } }, { publishedAt: { less_than_equal: new Date().toISOString() } }, extra] });

export async function cmsPosts({ limit = 60, rubro, types = [] }: { limit?: number; rubro?: string | null; types?: WebBusinessType[] }): Promise<WebPost[] | null> {
  const payload = await cmsPayload();
  if (!payload || !(await cmsLanding())) return null;
  try {
    const result = await payload.find({ collection: 'posts', where: publishedWhere(rubro ? { 'rubro.rubro': { equals: rubro } } : {}), sort: '-publishedAt', limit, depth: 1 });
    return Promise.all(result.docs.map((doc) => presentPost(doc as Doc, types, false)));
  } catch {
    return null;
  }
}

export async function cmsPost(slug: string, types: WebBusinessType[] = []): Promise<{ post: WebPost; related: WebPost[] } | 'missing' | null> {
  const payload = await cmsPayload();
  if (!payload || !(await cmsLanding())) return null;
  try {
    const result = await payload.find({ collection: 'posts', where: publishedWhere({ slug: { equals: slug } }), limit: 1, depth: 1 });
    const doc = result.docs[0] as Doc | undefined;
    if (!doc) return 'missing';
    const post = await presentPost(doc, types, true);
    const related = ((await cmsPosts({ limit: 4, rubro: post.business_type, types })) ?? []).filter((item) => item.slug !== slug).slice(0, 3);
    return { post, related };
  } catch {
    return null;
  }
}

export async function cmsRubro(slug: string): Promise<{ content: WebBusinessType['content']; meta: { title: string | null; description: string | null; image: string | null } } | 'missing' | null> {
  const payload = await cmsPayload();
  if (!payload || !(await cmsLanding())) return null;
  try {
    const result = await payload.find({ collection: 'rubros-landing', where: { rubro: { equals: slug } }, limit: 1, depth: 1 });
    const doc = result.docs[0] as Doc | undefined;
    if (!doc) return 'missing';
    return {
      content: {
        h1: doc.h1,
        sub: doc.sub ?? '',
        pains: pairs(doc.pains, ['before', 'after']) as { before: string; after: string }[],
        feats: pairs(doc.feats, ['title', 'text']) as { title: string; text: string }[],
        plan: text(doc.plan),
        faq: pairs(doc.faq, ['q', 'a']) as unknown as SiteFaq[],
      },
      meta: { title: text(doc.meta?.title), description: text(doc.meta?.description), image: mediaUrl(doc.meta?.image, 'social') },
    };
  } catch {
    return null;
  }
}

export async function cmsSitemapPosts(): Promise<{ slug: string; title: string; excerpt: string | null; seo_description: string | null; published_at: string; updated_at: string }[] | null> {
  const posts = await cmsPosts({ limit: 500 });
  return posts ? posts.map((post) => ({ slug: post.slug, title: post.title, excerpt: post.excerpt, seo_description: post.seo_description, published_at: post.published_at ?? post.updated_at, updated_at: post.updated_at })) : null;
}

export async function cmsRobots(): Promise<{ blockAll: boolean; disallow: string[] } | null> {
  const payload = await cmsPayload();
  if (!payload) return null;
  try {
    const doc = (await payload.findGlobal({ slug: 'search-settings', depth: 0 })) as Doc;
    return { blockAll: Boolean(doc?.blockAll), disallow: (Array.isArray(doc?.disallow) ? doc.disallow : []).map((row: Doc) => String(row.path)).filter((path: string) => path.startsWith('/')) };
  } catch {
    return null;
  }
}
