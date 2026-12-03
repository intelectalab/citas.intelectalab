import config from '@payload-config';
import { getPayload } from 'payload';
import { readTicket, SESSION_COOKIE, SESSION_HOURS, sessionSecret, writeSigned } from '@/cms/auth';

export const dynamic = 'force-dynamic';

function back(request: Request, path: string) {
  return Response.redirect(new URL(path, request.url), 303);
}

export async function GET(request: Request) {
  return back(request, '/admin/site');
}

export async function POST(request: Request) {
  const form = await request.formData().catch(() => null);
  const ticket = readTicket(String(form?.get('ticket') ?? ''));
  if (!ticket) return back(request, '/admin/site?cms=vencido');

  const email = ticket.email.trim().toLowerCase();
  const payload = await getPayload({ config });
  const found = await payload.find({ collection: 'users', where: { email: { equals: email } }, limit: 1, depth: 0, overrideAccess: true });
  if (found.docs[0]) {
    if (ticket.name && found.docs[0].name !== ticket.name) await payload.update({ collection: 'users', id: found.docs[0].id, data: { name: ticket.name }, overrideAccess: true });
  } else {
    await payload.create({ collection: 'users', data: { email, name: ticket.name ?? null }, overrideAccess: true });
  }

  const exp = Math.floor(Date.now() / 1000) + SESSION_HOURS * 3600;
  const secure = new URL(request.url).protocol === 'https:' || process.env.NODE_ENV === 'production';
  const cookie = `${SESSION_COOKIE}=${encodeURIComponent(writeSigned({ email, exp }, sessionSecret()))}; Path=/; HttpOnly; SameSite=Lax; Max-Age=${SESSION_HOURS * 3600}${secure ? '; Secure' : ''}`;

  return new Response(null, { status: 303, headers: { Location: new URL('/cms', request.url).toString(), 'Set-Cookie': cookie } });
}
