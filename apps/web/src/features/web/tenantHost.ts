import type { CanalesSchemas } from '@/types/panel';

export type SiteHost = CanalesSchemas['SiteHost'];

const hostOfUrl = (value: string | undefined) => {
  try {
    return value ? new URL(value).hostname : '';
  } catch {
    return '';
  }
};

export function rootDomain(): string {
  return (process.env.TENANT_ROOT_DOMAIN || hostOfUrl(process.env.NEXT_PUBLIC_SITE_URL) || 'localhost').toLowerCase().replace(/^\.+|\.+$/g, '');
}

export function hostOf(value: string | null | undefined): string {
  return (value ?? '').split(',')[0].trim().toLowerCase().replace(/:\d+$/, '').replace(/\.$/, '');
}

export function isPlatformHost(host: string, root = rootDomain()): boolean {
  return host === '' || host === root || host === `www.${root}` || host === 'localhost' || /^[\d.]+$/.test(host) || host.startsWith('[');
}

export function isRootSubdomain(host: string, root = rootDomain()): boolean {
  return host.endsWith(`.${root}`);
}

export function tenantPath(pathname: string): string | null {
  if (pathname === '/' || pathname === '') return '';
  const blog = pathname.match(/^\/blog(\/[a-z0-9-]+)?\/?$/);
  return blog ? `/blog${blog[1] ?? ''}` : null;
}

export const MAIN_SITE_PATHS = /^\/(precios|rubros|buscar|negocio|legal|reservar|enlace)(\/|$)/;
