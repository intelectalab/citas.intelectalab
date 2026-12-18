import { NextResponse, type NextRequest } from 'next/server';
import { buildCsp, newNonce } from '@/lib/csp';
import { MAIN_SITE_PATHS, hostOf, isPlatformHost, isRootSubdomain, rootDomain, tenantPath, type SiteHost } from '@/features/web/tenantHost';

const API = process.env.API_INTERNAL_URL || process.env.NEXT_PUBLIC_API_URL || 'http://localhost:8000/api';
const TTL = 60_000;
const known = new Map<string, { site: SiteHost | null; at: number }>();

async function siteFor(host: string): Promise<SiteHost | null> {
  const hit = known.get(host);
  if (hit && Date.now() - hit.at < TTL) return hit.site;
  let site: SiteHost | null = null;
  try {
    const res = await fetch(`${API}/public/sites?host=${encodeURIComponent(host)}`, { headers: { Accept: 'application/json' }, signal: AbortSignal.timeout(3000) });
    site = res.ok ? ((await res.json()) as SiteHost) : null;
  } catch {
    return hit?.site ?? null;
  }
  if (known.size > 2000) known.clear();
  known.set(host, { site, at: Date.now() });
  return site;
}

function mainSite(request: NextRequest, root: string): URL {
  const fixed = process.env.NEXT_PUBLIC_SITE_URL;
  if (fixed) return new URL(request.nextUrl.pathname + request.nextUrl.search, fixed);
  const url = request.nextUrl.clone();
  url.hostname = root;
  return url;
}

async function route(request: NextRequest, init: { request: { headers: Headers } }) {
  const root = rootDomain();
  const host = hostOf(request.headers.get('x-forwarded-host') ?? request.headers.get('host'));
  if (isPlatformHost(host, root)) return NextResponse.next(init);

  const path = request.nextUrl.pathname;
  const target = tenantPath(path);
  const own = path.match(/^\/reservar\/([a-z0-9-]+)(\/blog(?:\/[a-z0-9-]+)?)?\/?$/);
  const subdomain = isRootSubdomain(host, root);

  if (target === null && !own) {
    return subdomain && MAIN_SITE_PATHS.test(path) ? NextResponse.redirect(mainSite(request, root), 308) : NextResponse.next(init);
  }

  const site = await siteFor(host);

  if (!site) {
    if (!subdomain) return NextResponse.next(init);
    return target === null ? NextResponse.redirect(mainSite(request, root), 308) : NextResponse.rewrite(new URL('/empresa-no-encontrada', request.url), init);
  }

  if (own) {
    if (own[1] !== site.slug) return NextResponse.redirect(mainSite(request, root), 308);
    const url = request.nextUrl.clone();
    url.pathname = own[2] ?? '/';
    return NextResponse.redirect(url, 308);
  }

  const url = request.nextUrl.clone();
  url.pathname = `/reservar/${site.slug}${target}`;
  return NextResponse.rewrite(url, init);
}

export async function proxy(request: NextRequest) {
  const nonce = newNonce();
  const csp = buildCsp(nonce);
  const headers = new Headers(request.headers);
  headers.set('x-nonce', nonce);
  headers.set('Content-Security-Policy', csp);
  const response = await route(request, { request: { headers } });
  response.headers.set('Content-Security-Policy', csp);
  return response;
}

export const config = {
  matcher: ['/((?!_next/|api/|favicon\\.ico|apple-icon\\.png|marca/|robots\\.txt|sitemap\\.xml|llms\\.txt|.*\\.[a-z0-9]{2,5}$).*)'],
};
