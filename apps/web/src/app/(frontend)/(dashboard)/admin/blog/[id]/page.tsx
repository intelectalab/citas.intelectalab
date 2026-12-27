import BlogEditor from '@/features/web/admin/BlogEditor';

export default async function Page({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params;
  return <BlogEditor key={id} id={id === 'nuevo' ? null : id} />;
}
