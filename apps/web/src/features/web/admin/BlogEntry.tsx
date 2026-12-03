'use client';

import { useEffect, useState } from 'react';
import { Loader2, Newspaper } from 'lucide-react';
import { api } from '@/lib/axios';
import BlogAdminPage from './BlogAdminPage';
import CmsLink from './CmsLink';

export default function BlogEntry() {
  const [cms, setCms] = useState<boolean | null>(null);

  useEffect(() => {
    api.get('/admin/web/settings').then((res) => setCms(Boolean(res.data.cms_enabled))).catch(() => setCms(false));
  }, []);

  if (cms === null) return <Loader2 className="animate-spin text-slate-500" />;
  if (!cms) return <BlogAdminPage />;

  return (
    <div className="space-y-5 font-sans" data-blog-cms>
      <div>
        <h1 className="flex items-center gap-2.5 text-2xl font-black text-brand-ink tracking-tight"><Newspaper className="w-6 h-6 text-brand-accent" /> Blog</h1>
        <p className="text-sm text-slate-500 font-medium">Los artículos, borradores, portadas y categorías del blog del sitio.</p>
      </div>
      <CmsLink what="El blog" />
    </div>
  );
}
