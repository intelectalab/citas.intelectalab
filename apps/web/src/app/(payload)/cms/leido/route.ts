import { cmsPayload } from '@/cms/read';

export const dynamic = 'force-dynamic';

const recent = new Map<string, number>();

export async function POST(request: Request) {
  const body = (await request.json().catch(() => null)) as { slug?: unknown } | null;
  const slug = typeof body?.slug === 'string' && /^[a-z0-9-]{1,90}$/.test(body.slug) ? body.slug : null;
  const who = `${request.headers.get('x-forwarded-for')?.split(',')[0]?.trim() ?? 'local'}|${slug}`;
  const now = Date.now();
  if (!slug || (recent.get(who) ?? 0) > now - 10 * 60_000) return new Response(null, { status: 204 });
  if (recent.size > 5000) recent.clear();
  recent.set(who, now);

  const payload = await cmsPayload();
  if (payload) {
    const found = await payload.find({ collection: 'posts', where: { and: [{ slug: { equals: slug } }, { _status: { equals: 'published' } }] }, limit: 1, depth: 0 }).catch(() => null);
    const post = found?.docs[0];
    if (post) await payload.db.updateOne({ collection: 'posts', id: post.id, data: { views: Number(post.views ?? 0) + 1 } }).catch(() => null);
  }

  return new Response(null, { status: 204 });
}
