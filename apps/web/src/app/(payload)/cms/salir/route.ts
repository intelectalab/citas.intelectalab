import { SESSION_COOKIE } from '@/cms/auth';

export const dynamic = 'force-dynamic';

export async function GET(request: Request) {
  return new Response(null, {
    status: 303,
    headers: { Location: new URL('/admin/site', request.url).toString(), 'Set-Cookie': `${SESSION_COOKIE}=; Path=/; HttpOnly; SameSite=Lax; Max-Age=0` },
  });
}
