import type { Metadata } from 'next';
import PublicBookingPage from '@/features/booking/components/PublicBookingPage';
import { siteOfSlug } from '@/features/web/api';

export async function generateMetadata({ params }: { params: Promise<{ slug: string }> }): Promise<Metadata> {
  const { slug } = await params;
  const site = await siteOfSlug(slug);
  if (!site) return { title: 'Reservar cita' };
  const title = `${site.name} · Reservar cita`;

  return { title: { absolute: title }, alternates: { canonical: site.canonical_url }, openGraph: { title, url: site.canonical_url, type: 'website' } };
}

export default async function Page({ params }: { params: Promise<{ slug: string }> }) {
  const { slug } = await params;

  return <PublicBookingPage slug={slug} />;
}
