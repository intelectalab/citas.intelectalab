import ConsoleReports from '@/features/platform/reports/ConsoleReports';

export default async function PlatformReportsPage({ searchParams }: { searchParams: Promise<{ tab?: string }> }) {
  const { tab } = await searchParams;
  return <ConsoleReports initialTab={tab} />;
}
