import Link from 'next/link';
import { CalendarClock, Clock } from 'lucide-react';
import { previewStyle, resolveColors } from '@/lib/brand';
import { webFind } from '@/features/web/api';
import { shortDate } from '@/features/web/web';

export interface BlogCompany {
  name: string;
  slug: string;
  brand: { primary: string | null; accent: string | null; logo: string | null };
  initials: string | null;
  booking_open: boolean;
}

export interface CompanyPost {
  id: string;
  slug: string;
  title: string;
  excerpt: string | null;
  seo_title: string | null;
  seo_description: string | null;
  cover_url: string | null;
  published_at: string | null;
  updated_at: string;
  author: string | null;
  keyword: string | null;
  reading_minutes: number;
  body: string | null;
}

export const companyBlogList = (slug: string) => webFind<{ company: BlogCompany; items: CompanyPost[] }>(`/public/booking/${encodeURIComponent(slug)}/blog`);

export const companyBlogPost = (slug: string, post: string) => webFind<{ company: BlogCompany; post: CompanyPost; related: CompanyPost[] }>(`/public/booking/${encodeURIComponent(slug)}/blog/${encodeURIComponent(post)}`);

export function CompanyBlogShell({ company, children }: { company: BlogCompany; children: React.ReactNode }) {
  const style = previewStyle(resolveColors({ primary: company.brand.primary, accent: company.brand.accent }), false);

  return (
    <main className="theme-scope min-h-screen bg-[#F2F2F2] text-slate-800" style={style} data-company-blog={company.slug}>
      <header className="bg-white border-b border-slate-200/80">
        <div className="max-w-3xl mx-auto px-4 sm:px-6 py-3 flex items-center justify-between gap-3">
          <Link href={`/reservar/${company.slug}`} className="flex items-center gap-3 min-w-0">
            {company.brand.logo ? (
              <img src={company.brand.logo} alt="" className="w-10 h-10 rounded-xl object-contain bg-white border border-slate-100 shrink-0" />
            ) : (
              <span aria-hidden="true" className="w-10 h-10 rounded-xl bg-brand text-white flex items-center justify-center shrink-0 text-sm font-black">{company.initials || <CalendarClock size={18} />}</span>
            )}
            <span className="font-black text-brand-ink truncate">{company.name}</span>
          </Link>
          {company.booking_open && (
            <Link href={`/reservar/${company.slug}#reservar`} className="shrink-0 inline-flex items-center gap-1.5 px-3.5 py-2 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover">
              <CalendarClock size={15} /> Reservar
            </Link>
          )}
        </div>
      </header>
      {children}
    </main>
  );
}

export function CompanyPostCards({ company, posts }: { company: BlogCompany; posts: CompanyPost[] }) {
  return (
    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
      {posts.map((post) => (
        <Link key={post.id} href={`/reservar/${company.slug}/blog/${post.slug}`} data-company-post={post.slug} className="group bg-white rounded-2xl border border-slate-200 overflow-hidden hover:shadow-md transition-shadow flex flex-col">
          {post.cover_url && <img src={post.cover_url} alt="" className="w-full aspect-[1200/630] object-cover" />}
          <span className="p-4 space-y-1.5 flex-1">
            <span className="block font-bold text-brand-ink group-hover:text-brand-accent leading-snug">{post.title}</span>
            {post.excerpt && <span className="block text-sm text-slate-600 line-clamp-3">{post.excerpt}</span>}
            <span className="flex items-center gap-1.5 text-xs text-slate-500 pt-1">{shortDate(post.published_at)} · <Clock size={12} /> {post.reading_minutes} min</span>
          </span>
        </Link>
      ))}
    </div>
  );
}
