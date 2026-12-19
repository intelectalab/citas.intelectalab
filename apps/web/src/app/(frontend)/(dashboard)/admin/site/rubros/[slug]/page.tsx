import RubroPageEditor from '@/features/web/admin/RubroPageEditor';

export default async function Page({ params }: { params: Promise<{ slug: string }> }) {
  const { slug } = await params;
  return <RubroPageEditor slug={slug} />;
}
