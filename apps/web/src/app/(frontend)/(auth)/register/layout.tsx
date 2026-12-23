import SiteMeasure from '@/features/web/components/SiteMeasure';
import { getSite } from '@/features/web/site';

export default async function RegisterLayout({ children }: { children: React.ReactNode }) {
  const { site } = await getSite();

  return (
    <>
      <SiteMeasure analytics={site.analytics} />
      {children}
    </>
  );
}
