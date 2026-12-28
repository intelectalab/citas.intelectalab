import { API_URL } from '@/features/web/web';

const SIZES = ['192', '512'];

export async function GET(_request: Request, { params }: { params: Promise<{ size: string }> }) {
  const { size } = await params;
  if (!SIZES.includes(size)) return new Response(null, { status: 404 });

  try {
    const res = await fetch(`${process.env.API_INTERNAL_URL || API_URL}/site/app-icon/${size}`, { cache: 'no-store', signal: AbortSignal.timeout(8000) });
    if (res.ok && res.headers.get('content-type')?.startsWith('image/png')) {
      return new Response(await res.arrayBuffer(), { headers: { 'Content-Type': 'image/png', 'Cache-Control': 'public, max-age=300' } });
    }
  } catch {}

  return new Response(null, { status: 302, headers: { Location: `/marca/app-${size}.png`, 'Cache-Control': 'public, max-age=300' } });
}
