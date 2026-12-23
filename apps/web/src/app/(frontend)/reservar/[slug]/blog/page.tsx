import type { Metadata } from 'next';
import Link from 'next/link';
import { notFound } from 'next/navigation';
import { ArrowLeft } from 'lucide-react';
import { CompanyBlogShell, CompanyPostCards, companyBlogList } from '@/features/booking/components/CompanyBlog';
import { siteOfSlug } from '@/features/web/api';

export const revalidate = 60;

export async function generateMetadata({ params }: { params: Promise<{ slug: string }> }): Promise<Metadata> {
  const { slug } = await params;
  const [data, site] = await Promise.all([companyBlogList(slug), siteOfSlug(slug)]);
  if (!data) return { title: 'Blog no encontrado', robots: { index: false } };
  const url = `${site?.canonical_url ?? `/reservar/${slug}`}/blog`;
  const title = `Blog de ${data.company.name}`;
  const description = `Consejos y novedades de ${data.company.name}.`;

  return { title: { absolute: title }, description, alternates: { canonical: url }, openGraph: { title, description, url } };
}

export default async function Page({ params }: { params: Promise<{ slug: string }> }) {
  const { slug } = await params;
  const data = await companyBlogList(slug);
  if (!data) notFound();
  const { company, items } = data;

  return (
    <CompanyBlogShell company={company}>
      <section className="max-w-3xl mx-auto px-4 sm:px-6 py-8 sm:py-12 space-y-6">
        <Link href={`/reservar/${company.slug}`} className="inline-flex items-center gap-1.5 text-sm font-bold text-brand-link hover:text-brand-ink"><ArrowLeft size={16} /> {company.name}</Link>
        <div className="space-y-1">
          <h1 className="text-3xl sm:text-4xl font-black text-brand-ink tracking-tight">Blog</h1>
          <p className="text-slate-600 text-sm">Consejos y novedades de {company.name}.</p>
        </div>
        {items.length
          ? <CompanyPostCards company={company} posts={items} />
          : <p className="text-sm text-slate-500 bg-white border border-slate-200 rounded-2xl p-6" data-blog-empty>Pronto publicaremos artículos.</p>}
      </section>
    </CompanyBlogShell>
  );
}
