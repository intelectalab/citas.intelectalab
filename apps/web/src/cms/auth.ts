import { createHmac, timingSafeEqual } from 'crypto';
import type { AuthStrategy } from 'payload';

export const SESSION_COOKIE = 'cms_consola';
export const SESSION_HOURS = 4;

const encode = (value: string | Buffer) => Buffer.from(value).toString('base64url');

function signature(body: string, secret: string): string {
  return createHmac('sha256', secret).update(body).digest('base64url');
}

function sameText(a: string, b: string): boolean {
  const left = Buffer.from(a);
  const right = Buffer.from(b);
  return left.length === right.length && timingSafeEqual(left, right);
}

export function readSigned<T extends { exp: number }>(token: string | null | undefined, secret: string): T | null {
  if (!token || !secret) return null;
  const [body, mac] = token.split('.');
  if (!body || !mac || !sameText(signature(body, secret), mac)) return null;
  try {
    const data = JSON.parse(Buffer.from(body, 'base64url').toString('utf8')) as T;
    return typeof data.exp === 'number' && data.exp * 1000 > Date.now() ? data : null;
  } catch {
    return null;
  }
}

export function writeSigned(data: Record<string, unknown>, secret: string): string {
  const body = encode(JSON.stringify(data));
  return `${body}.${signature(body, secret)}`;
}

export interface ConsoleTicket {
  email: string;
  name?: string;
  exp: number;
}

export function readTicket(ticket: string | null | undefined): ConsoleTicket | null {
  const data = readSigned<ConsoleTicket>(ticket, process.env.CMS_SSO_SECRET || '');
  return data && typeof data.email === 'string' && data.email.includes('@') ? data : null;
}

export function sessionSecret(): string {
  return process.env.PAYLOAD_SECRET || 'solo-para-desarrollo-cambiar-en-servidor';
}

export function cookieValue(headers: Headers, name: string): string | null {
  const raw = headers.get('cookie') ?? '';
  for (const part of raw.split(';')) {
    const [key, ...rest] = part.trim().split('=');
    if (key === name) return decodeURIComponent(rest.join('='));
  }
  return null;
}

export const consoleStrategy: AuthStrategy = {
  name: 'consola',
  authenticate: async ({ headers, payload }) => {
    const session = readSigned<{ email: string; exp: number }>(cookieValue(headers, SESSION_COOKIE), sessionSecret());
    if (!session) return { user: null };
    const found = await payload.find({ collection: 'users', where: { email: { equals: session.email } }, limit: 1, depth: 0, overrideAccess: true });
    const user = found.docs[0];
    return { user: user ? { ...user, collection: 'users', _strategy: 'consola' } : null };
  },
};
