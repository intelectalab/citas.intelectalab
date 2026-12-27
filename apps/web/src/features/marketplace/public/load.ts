import type { resolveColors } from '@/lib/brand';
import { webFind, webGet } from '@/features/web/api';
import type { MarketFilters, MarketListing, MarketSearch, MarketSitemap, MarketStatus } from './market';

const EMPTY_STATUS: MarketStatus = { search_open: false, zone: 'Lima Moderna', reasons: [] };

export async function marketStatus(): Promise<MarketStatus> {
  return (await webGet<MarketStatus>('/public/marketplace/status')) ?? EMPTY_STATUS;
}

export async function marketListing(slug: string): Promise<MarketListing | { redirect: string } | null> {
  if (!/^[a-z0-9-]+$/.test(slug)) return null;
  return webFind<MarketListing | { redirect: string }>(`/public/marketplace/listings/${slug}`);
}

export type ListingIdentity = { code: string | null; initials: string | null; brand: (NonNullable<Parameters<typeof resolveColors>[0]> & { logo: string | null }) | null; privacy?: { html: string | null; updated_at: string | null } | null };

export async function listingIdentity(slug: string): Promise<ListingIdentity | null> {
  return webGet<ListingIdentity>(`/public/booking/${slug}`);
}

export async function findIdentity(slug: string): Promise<ListingIdentity | null> {
  return webFind<ListingIdentity>(`/public/booking/${slug}`);
}

export async function findStatus(): Promise<MarketStatus> {
  return (await webFind<MarketStatus>('/public/marketplace/status')) ?? EMPTY_STATUS;
}

export async function marketFilters(): Promise<MarketFilters | null> {
  return webFind<MarketFilters>('/public/marketplace/filters');
}

export async function marketSitemap(): Promise<MarketSitemap | null> {
  return webGet<MarketSitemap>('/public/marketplace/sitemap');
}

export type SearchQuery = { q?: string; group?: string; type?: string; district?: string; day?: number | null; lat?: number | null; lng?: number | null; page?: number };

export async function marketSearch(query: SearchQuery): Promise<MarketSearch | null> {
  const params = new URLSearchParams();
  if (query.q) params.set('q', query.q.slice(0, 80));
  if (query.group) params.set('group', query.group);
  if (query.type) params.set('type', query.type);
  if (query.district) params.set('district', query.district);
  if (query.day !== null && query.day !== undefined) params.set('day', String(query.day));
  if (query.lat !== null && query.lat !== undefined && query.lng !== null && query.lng !== undefined) {
    params.set('lat', String(query.lat));
    params.set('lng', String(query.lng));
  }
  if (query.page && query.page > 1) params.set('page', String(Math.min(100, query.page)));
  const text = params.toString();
  return webFind<MarketSearch>(`/public/marketplace/search${text ? `?${text}` : ''}`);
}
