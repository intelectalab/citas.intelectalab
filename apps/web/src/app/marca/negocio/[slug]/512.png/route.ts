import { appIcon } from '@/features/microsite/appIcon';

export async function GET(_request: Request, { params }: { params: Promise<{ slug: string }> }) {
  return appIcon((await params).slug, 512);
}
