'use client';

import { useEffect } from 'react';
import { loadAnalytics, type SiteAnalytics } from '../measure';

export default function SiteMeasure({ analytics }: { analytics: SiteAnalytics }) {
  const { ga4_id, meta_pixel_id } = analytics;

  useEffect(() => {
    loadAnalytics({ ga4_id, meta_pixel_id });
  }, [ga4_id, meta_pixel_id]);

  return null;
}
