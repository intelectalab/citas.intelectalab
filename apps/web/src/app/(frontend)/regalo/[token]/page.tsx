import type { Metadata } from 'next';
import GiftCardPage from '@/features/gift-cards/GiftCardPage';

export const metadata: Metadata = { title: 'Tu gift card', robots: { index: false, follow: false }, referrer: 'no-referrer' };

export default async function Page({ params }: { params: Promise<{ token: string }> }) {
  const { token } = await params;

  return <GiftCardPage token={token} />;
}
