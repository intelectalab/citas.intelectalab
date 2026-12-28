import TenantsTable from '@/features/tenants/components/TenantsTable';

export default async function TenantsPage({ searchParams }: { searchParams: Promise<{ ver?: string }> }) {
  const { ver } = await searchParams;
  return (
    <div className="h-[calc(100vh-7rem)]">
      <TenantsTable key={ver ?? 'all'} initialFilter={ver} />
    </div>
  );
}
