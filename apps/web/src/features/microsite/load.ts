import type { Metadata } from 'next';
import { webLive } from '@/features/web/api';
import type { BusinessApp, PublicSite } from './types';

const SLUG = /^[a-z0-9][a-z0-9-]{0,99}$/;

export async function businessSite(slug: string): Promise<PublicSite | null> {
  return SLUG.test(slug) ? ((await webLive(`/public/booking/${slug}/site`)) as PublicSite | null) : null;
}

export async function businessApp(slug: string): Promise<BusinessApp | null> {
  return SLUG.test(slug) ? ((await webLive(`/public/booking/${slug}/app`)) as BusinessApp | null) : null;
}

export function appMetadata(app: BusinessApp | null | undefined): Metadata {
  if (!app) return {};
  const base = `/marca/negocio/${app.slug}`;
  return {
    manifest: `${base}/manifest.json`,
    icons: { icon: `${base}/192.png`, apple: `${base}/192.png` },
    appleWebApp: { capable: true, title: app.short_name, statusBarStyle: 'default' },
  };
}
