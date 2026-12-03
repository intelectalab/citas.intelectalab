import type { Payload } from 'payload';

const API = process.env.API_INTERNAL_URL || process.env.NEXT_PUBLIC_API_URL || 'http://localhost:8000/api';

type Row = Record<string, unknown>;

interface ExportData {
  landing: Row & { testimonials?: (Row & { rubro?: string | null })[] };
  landing_image: string | null;
  rubros: (Row & { rubro: string; name: string })[];
  posts: (Row & { slug: string; title: string; body_html: string; cover: string | null; rubro: string | null; status: string })[];
}

let running = false;

async function fetchJson<T>(path: string): Promise<T | null> {
  const res = await fetch(`${API}${path}`, { headers: { Accept: 'application/json', 'X-Cms-Key': process.env.CMS_SSO_SECRET || '' }, cache: 'no-store' });
  return res.ok ? ((await res.json()) as T) : null;
}

async function upload(payload: Payload, path: string | null, alt: string): Promise<number | string | null> {
  if (!path) return null;
  try {
    const res = await fetch(`${API}${path}`, { cache: 'no-store' });
    if (!res.ok) return null;
    const mimetype = (res.headers.get('content-type') ?? 'image/jpeg').split(';')[0];
    const data = Buffer.from(await res.arrayBuffer());
    const ext = mimetype.split('/')[1]?.replace('svg+xml', 'svg') ?? 'jpg';
    const doc = await payload.create({ collection: 'media', data: { alt }, file: { data, mimetype, name: `${alt.toLowerCase().replace(/[^a-z0-9]+/g, '-').slice(0, 50) || 'imagen'}.${ext}`, size: data.length }, overrideAccess: true });
    return doc.id;
  } catch {
    return null;
  }
}

async function htmlToLexical(payload: Payload, html: string) {
  if (!html.trim()) return null;
  const [{ convertHTMLToLexical, editorConfigFactory }, { JSDOM }] = await Promise.all([import('@payloadcms/richtext-lexical'), import('jsdom')]);
  return convertHTMLToLexical({ editorConfig: await editorConfigFactory.default({ config: payload.config }), html, JSDOM });
}

export async function seedFromConsole(payload: Payload): Promise<boolean> {
  const current = await payload.findGlobal({ slug: 'landing-home', depth: 0, overrideAccess: true });
  if (current?.seededAt) return false;

  const data = await fetchJson<ExportData>('/web/cms-export');
  if (!data) return false;

  const rubroIds = new Map<string, number | string>();
  for (const rubro of data.rubros) {
    const found = await payload.find({ collection: 'rubros-landing', where: { rubro: { equals: rubro.rubro } }, limit: 1, depth: 0, overrideAccess: true });
    const doc = found.docs[0] ?? (await payload.create({ collection: 'rubros-landing', data: rubro as never, overrideAccess: true }));
    rubroIds.set(rubro.rubro, doc.id);
  }

  for (const post of data.posts) {
    const found = await payload.find({ collection: 'posts', where: { slug: { equals: post.slug } }, limit: 1, depth: 0, draft: true, overrideAccess: true });
    if (found.docs[0]) continue;
    const published = post.status === 'published';
    await payload.create({
      collection: 'posts',
      draft: !published,
      overrideAccess: true,
      data: {
        title: post.title,
        slug: post.slug,
        excerpt: (post.excerpt as string | null) ?? null,
        content: (await htmlToLexical(payload, post.body_html)) as never,
        cover: (await upload(payload, post.cover, post.title)) as never,
        rubro: (post.rubro ? rubroIds.get(post.rubro) ?? null : null) as never,
        author: (post.author as string | null) ?? null,
        publishedAt: (post.published_at as string | null) ?? null,
        keyword: (post.keyword as string | null) ?? null,
        views: Number(post.views ?? 0),
        meta: post.meta as never,
        _status: published ? 'published' : 'draft',
      } as never,
    });
  }

  const landing = data.landing;
  await payload.updateGlobal({
    slug: 'landing-home',
    overrideAccess: true,
    data: {
      ...landing,
      image: (await upload(payload, data.landing_image, 'Portada del sitio')) as never,
      testimonials: (landing.testimonials ?? []).map((item) => ({ ...item, rubro: item.rubro ? rubroIds.get(String(item.rubro)) ?? null : null })),
      seededAt: new Date().toISOString(),
    } as never,
  });

  return true;
}

export async function seedOnInit(payload: Payload): Promise<void> {
  if (running || process.env.NEXT_PHASE === 'phase-production-build' || !process.env.CMS_SSO_SECRET) return;
  running = true;
  seedFromConsole(payload)
    .then((done) => done && payload.logger.info('Gestor de contenidos: se cargó el contenido actual del sitio.'))
    .catch((error) => payload.logger.error({ err: error, msg: 'Gestor de contenidos: no se pudo cargar el contenido actual; se reintentará al reiniciar.' }))
    .finally(() => { running = false; });
}
