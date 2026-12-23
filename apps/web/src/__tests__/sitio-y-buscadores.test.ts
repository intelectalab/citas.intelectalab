import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const requestHeaders = vi.hoisted(() => ({ current: new Headers() }));
const store = vi.hoisted(() => new Map<string, unknown>());

vi.mock('next/headers', () => ({ headers: async () => requestHeaders.current }));
vi.mock('next/server', async (original) => ({ ...(await original<typeof import('next/server')>()), connection: async () => undefined }));
vi.mock('next/cache', () => ({
  unstable_cache: (run: () => Promise<unknown>, keys: string[]) => async () => {
    const key = keys.join('|');
    if (!store.has(key)) store.set(key, await run());
    return store.get(key);
  },
}));

import { NextRequest } from 'next/server';
import { ApiUnavailable, webFind, webGet } from '@/features/web/api';
import { EMPTY_SITE, isMainAddress, organization, socialLinks } from '@/features/web/web';
import { enterPanel, loadAnalytics, measure } from '@/features/web/measure';
import { hiddenFromSearch } from '@/lib/searchEngines';
import robots from '@/app/robots';
import { proxy } from '@/proxy';

const answer = (status: number, body: unknown = {}) => new Response(JSON.stringify(body), { status });
const sentIp = (call: unknown[]) => (call[1] as { headers: Record<string, string> }).headers['X-Visitor-Ip'];

beforeEach(() => {
  store.clear();
  requestHeaders.current = new Headers();
});

afterEach(() => {
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
  localStorage.clear();
  document.head.querySelectorAll('script').forEach((node) => node.remove());
  ['__ga4Loaded', '__pixelLoaded', 'gtag', 'fbq', '_fbq', 'dataLayer'].forEach((key) => { delete (window as unknown as Record<string, unknown>)[key]; });
});

describe('consultas a la API desde el servidor web', () => {
  it('pasa la dirección que agregó nginx y no la que escribió el visitante', async () => {
    requestHeaders.current = new Headers({ 'x-forwarded-for': '1.1.1.1, 198.51.100.7', 'x-visitor-ip': '9.9.9.9' });
    const fetcher = vi.fn(async (..._args: unknown[]) => answer(200, { ok: true }));
    vi.stubGlobal('fetch', fetcher);

    await webFind('/public/marketplace/listings/uno');
    await webFind('/web/site');

    expect(sentIp(fetcher.mock.calls[0])).toBe('198.51.100.7');
    expect(sentIp(fetcher.mock.calls[1])).toBeUndefined();
  });

  it('la copia guardada se comparte entre visitantes', async () => {
    const fetcher = vi.fn(async () => answer(200, { ok: true }));
    vi.stubGlobal('fetch', fetcher);
    requestHeaders.current = new Headers({ 'x-forwarded-for': '198.51.100.1' });
    await webFind('/public/marketplace/listings/dos');
    requestHeaders.current = new Headers({ 'x-forwarded-for': '198.51.100.2' });
    await webFind('/public/marketplace/listings/dos');

    expect(fetcher).toHaveBeenCalledTimes(1);
  });

  it('solo dice que no existe cuando la API lo dice; un límite o una caída es otra cosa', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => answer(404)));
    expect(await webFind('/public/marketplace/listings/nada')).toBeNull();

    for (const status of [429, 500, 502, 503]) {
      vi.stubGlobal('fetch', vi.fn(async () => answer(status)));
      await expect(webFind(`/public/marketplace/listings/f${status}`)).rejects.toBeInstanceOf(ApiUnavailable);
      expect(await webGet(`/public/marketplace/listings/f${status}`)).toBeNull();
    }

    vi.stubGlobal('fetch', vi.fn(async () => { throw new TypeError('sin red'); }));
    await expect(webFind('/public/marketplace/listings/caida')).rejects.toBeInstanceOf(ApiUnavailable);
  });
});

describe('subdominios de empresas', () => {
  const visit = (host: string) => proxy(new NextRequest(`https://${host}/`, { headers: { host } }));

  it('una falla temporal pide volver luego y no manda a «empresa no encontrada»', async () => {
    vi.stubEnv('TENANT_ROOT_DOMAIN', 'citaspro360.com');
    vi.stubGlobal('fetch', vi.fn(async () => answer(429)));
    const busy = await visit('falla.citaspro360.com');
    expect(busy.status).toBe(503);
    expect(busy.headers.get('retry-after')).toBe('30');

    vi.stubGlobal('fetch', vi.fn(async () => answer(404)));
    const missing = await visit('nadie.citaspro360.com');
    expect(missing.headers.get('x-middleware-rewrite')).toContain('/empresa-no-encontrada');
  });
});

describe('ocultar un ambiente de pruebas', () => {
  const open = () => proxy(new NextRequest('https://citaspro360.com/', { headers: { host: 'localhost' } }));

  it('nace apagado y no mira APP_ENV', async () => {
    vi.stubEnv('APP_ENV', 'staging');
    vi.stubGlobal('fetch', vi.fn(async () => answer(500)));
    expect(hiddenFromSearch()).toBe(false);
    expect((await open()).headers.get('x-robots-tag')).toBeNull();
    const file = await robots();
    expect(JSON.stringify(file.rules)).toContain('/precios');
    expect(file.sitemap).toContain('/sitemap.xml');
  });

  it('encendido, cierra robots.txt y marca todas las páginas', async () => {
    vi.stubEnv('HIDE_FROM_SEARCH_ENGINES', 'true');
    expect(await robots()).toEqual({ rules: { userAgent: '*', disallow: '/' } });
    expect((await open()).headers.get('x-robots-tag')).toBe('noindex, nofollow');
  });
});

describe('datos de la organización', () => {
  it('publica solo lo que está lleno', () => {
    const bare = organization({ ...EMPTY_SITE, product_name: 'Otra marca' }, 'https://sitio.test');
    expect(Object.keys(bare)).toEqual(['@type', '@id', 'name', 'url']);

    const full = organization({ ...EMPTY_SITE, legal_name: 'Intelecta Lab SAC', legal_address: 'Av. Larco 123', socials: ['https://x.com/citas'] }, 'https://sitio.test');
    expect(full).toMatchObject({
      name: 'Intelecta Lab SAC', alternateName: 'CitasPro360', logo: 'https://sitio.test/marca/citaspro360.png',
      address: { '@type': 'PostalAddress', streetAddress: 'Av. Larco 123', addressCountry: 'PE' }, sameAs: ['https://x.com/citas'],
    });
  });

  it('reconoce si la dirección principal es la propia', () => {
    expect(isMainAddress({ canonical: null }, 'https://sitio.test')).toBe(true);
    expect(isMainAddress({ canonical: 'https://sitio.test/' }, 'https://sitio.test')).toBe(true);
    expect(isMainAddress({ canonical: 'https://otro.test' }, 'https://sitio.test')).toBe(false);
  });
});

describe('medición del sitio', () => {
  const w = () => window as unknown as { dataLayer?: ArrayLike<unknown>[]; fbq?: { queue: unknown[][] } };
  const events = () => (w().dataLayer ?? []).map((row) => Array.from(row)).filter((row) => row[0] === 'event');

  it('sin aceptar cookies no carga nada ni envía nada', async () => {
    loadAnalytics({ ga4_id: 'G-AAAA1111', meta_pixel_id: '123456' });
    await measure('start_signup', { plan: 'pro' });
    localStorage.setItem('cookie_consent', 'necessary');
    loadAnalytics({ ga4_id: 'G-AAAA1111', meta_pixel_id: '123456' });
    await measure('start_signup', { plan: 'pro' });
    expect(document.querySelectorAll('script[data-analytics]')).toHaveLength(0);
    expect(w().dataLayer).toBeUndefined();
  });

  it('con permiso envía el evento a la cuenta de la plataforma y descarta cualquier dato que no esté en la lista', () => {
    localStorage.setItem('cookie_consent', 'all');
    loadAnalytics({ ga4_id: 'G-AAAA1111', meta_pixel_id: '123456' });
    void measure('chat_lead', { plan: 'pro', business_type: 'dental', name: 'Rosa', phone: '987654321' } as never);

    const [, name, data] = events()[0] as [string, string, Record<string, unknown>];
    expect(name).toBe('chat_lead');
    expect(data).toMatchObject({ plan: 'pro', business_type: 'dental', send_to: 'G-AAAA1111' });
    expect(JSON.stringify([events(), w().fbq?.queue])).not.toMatch(/Rosa|987654321/);
    expect(w().fbq?.queue).toContainEqual(['trackSingle', '123456', 'Lead', { content_name: 'pro' }]);
    expect(w().fbq?.queue).toContainEqual(['set', 'autoConfig', false, '123456']);
  });

  it('la compra lleva su número de operación, el monto y el plan', () => {
    localStorage.setItem('cookie_consent', 'all');
    loadAnalytics({ ga4_id: 'G-AAAA1111', meta_pixel_id: null }, false);
    void measure('purchase', { transaction_id: 'p-1', value: 299, currency: 'PEN', plan: 'profesional', billing_cycle: 'monthly' });
    expect((events()[0] as unknown[])[2]).toMatchObject({ transaction_id: 'p-1', value: 299, currency: 'PEN', items: [{ item_id: 'profesional', price: 299, quantity: 1 }] });
  });

  it('sin medición cargada, entrar al panel no recarga la página', () => {
    const push = vi.fn();
    enterPanel('/home', push);
    expect(push).toHaveBeenCalledWith('/home');
  });
});

describe('Redes al pie del sitio', () => {
  it('muestra el nombre de cada red llena y nada más', () => {
    expect(socialLinks({ socials: [] })).toEqual([]);
    expect(socialLinks({ socials: ['https://www.facebook.com/citas', 'https://x.com/citas', 'https://pe.linkedin.com/company/citas', 'https://notx.com/citas', 'mal escrito'] })).toEqual([
      { name: 'Facebook', url: 'https://www.facebook.com/citas' },
      { name: 'X', url: 'https://x.com/citas' },
      { name: 'LinkedIn', url: 'https://pe.linkedin.com/company/citas' },
    ]);
  });
});
