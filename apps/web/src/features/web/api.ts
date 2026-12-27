import 'server-only';
import { cache } from 'react';
import { unstable_cache } from 'next/cache';
import { headers } from 'next/headers';
import { API_URL } from './web';
import type { SiteHost } from './tenantHost';
import type { PlatformConfig } from '@/hooks/usePlatform';

const SERVER_API = process.env.API_INTERNAL_URL || API_URL;

export class ApiUnavailable extends Error {
  constructor(path: string, status: number) {
    super(`La API no respondió ${path} (${status || 'sin conexión'})`);
    this.name = 'ApiUnavailable';
  }
}

export function orNull(error: unknown): null {
  if (error instanceof ApiUnavailable) return null;
  throw error;
}

const TEMPORARY = new Set([401, 403, 408, 425, 429]);
const NO_VISITOR = new Set(['/public/sites/sitemap', '/public/marketplace/sitemap', '/public/marketplace/status']);

async function visitorIp(): Promise<string> {
  const chain = (await headers()).get('x-forwarded-for') ?? '';
  return (chain.split(',').pop() ?? '').trim().replace(/^::ffff:/i, '');
}

async function request<T>(path: string, ip: string): Promise<T | null> {
  let res: Response;
  try {
    res = await fetch(`${SERVER_API}${path}`, { headers: { Accept: 'application/json', ...(ip ? { 'X-Visitor-Ip': ip } : {}) }, cache: 'no-store', signal: AbortSignal.timeout(15_000) });
  } catch {
    throw new ApiUnavailable(path, 0);
  }
  if (res.ok) return (await res.json()) as T;
  if (res.status >= 500 || TEMPORARY.has(res.status)) throw new ApiUnavailable(path, res.status);
  return null;
}

const read = cache(async (path: string): Promise<unknown> => {
  const ip = path.startsWith('/public/') && !NO_VISITOR.has(path.split('?')[0]) ? await visitorIp() : '';
  return unstable_cache(() => request<unknown>(path, ip), ['sitio', SERVER_API, path], { revalidate: 60 })();
});

export async function webFind<T>(path: string): Promise<T | null> {
  return (await read(path)) as T | null;
}

export async function webGet<T>(path: string): Promise<T | null> {
  return webFind<T>(path).catch(orNull);
}

export async function webFresh<T>(path: string): Promise<T | null> {
  return request<T>(path, '');
}

export const webLive = cache(async (path: string): Promise<unknown> => request<unknown>(path, await visitorIp()));

const PLATFORM_WAIT = 1500;

export const platformConfig = cache(async (): Promise<PlatformConfig | null> => {
  let timer: ReturnType<typeof setTimeout> | undefined;
  const late = new Promise<null>((resolve) => { timer = setTimeout(() => resolve(null), PLATFORM_WAIT); });
  return Promise.race([webGet<PlatformConfig>('/platform').catch(() => null), late]).finally(() => clearTimeout(timer));
});

export const siteOfSlug = (slug: string) => webGet<SiteHost>(`/public/sites?slug=${encodeURIComponent(slug)}`);
