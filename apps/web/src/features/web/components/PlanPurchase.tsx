'use client';

import { useEffect, useRef } from 'react';
import { api } from '@/lib/axios';
import type { FacturacionSchemas } from '@/types/panel';
import { PLAN_MEASURED, loadAnalytics, measure, readConsent } from '../measure';

export default function PlanPurchase() {
  const asked = useRef(false);

  useEffect(() => {
    if (asked.current || window.parent === window || readConsent() !== 'all') return;
    asked.current = true;
    api.post<FacturacionSchemas['PlanConversionPayload']>('/billing/conversion')
      .then(({ data: { conversion } }) => {
        try { sessionStorage.setItem(PLAN_MEASURED, '1'); } catch {}
        if (!conversion) return;
        const { analytics, ...detail } = conversion;
        loadAnalytics(analytics, false);
        measure('purchase', detail);
      })
      .catch(() => {});
  }, []);

  return null;
}
