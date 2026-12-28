import PlatformCollections from '@/features/platform/components/PlatformCollections';

export default async function PlatformCollectionsPage({ searchParams }: { searchParams: Promise<{ tab?: string }> }) {
  const { tab } = await searchParams;
  return <PlatformCollections initialTab={tab} />;
}
