import type { Access, CollectionAfterChangeHook, CollectionAfterDeleteHook, GlobalAfterChangeHook } from 'payload';

export const signedIn: Access = ({ req }) => Boolean(req.user);

export const anyone: Access = () => true;

export const publishedOrSignedIn: Access = ({ req }) => (req.user ? true : { _status: { equals: 'published' } });

async function refresh(paths: string[]) {
  try {
    const { revalidatePath } = await import('next/cache');
    for (const item of paths) revalidatePath(item);
  } catch {}
}

export const SITE_PATHS = ['/', '/precios', '/rubros', '/blog', '/blog/rss.xml', '/sitemap.xml', '/robots.txt'];

export function refreshAfterChange(extra: (doc: Record<string, unknown>) => string[] = () => []): CollectionAfterChangeHook {
  return async ({ doc, previousDoc }) => {
    await refresh([...SITE_PATHS, ...extra(doc), ...(previousDoc ? extra(previousDoc) : [])]);
    return doc;
  };
}

export function refreshAfterDelete(extra: (doc: Record<string, unknown>) => string[] = () => []): CollectionAfterDeleteHook {
  return async ({ doc }) => {
    await refresh([...SITE_PATHS, ...extra(doc)]);
    return doc;
  };
}

export const refreshGlobal: GlobalAfterChangeHook = async ({ doc }) => {
  await refresh([...SITE_PATHS, '/rubros/[slug]', '/blog/[slug]']);
  return doc;
};
