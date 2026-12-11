'use client';

import { useEffect } from 'react';
import { api } from '@/lib/axios';

export default function CountPostView({ slug, post }: { slug: string; post: string }) {
  useEffect(() => {
    const key = `blog_view:${slug}:${post}`;
    if (sessionStorage.getItem(key)) return;
    sessionStorage.setItem(key, '1');
    api.post(`/public/booking/${slug}/blog/${post}/view`).catch(() => {});
  }, [slug, post]);

  return null;
}
