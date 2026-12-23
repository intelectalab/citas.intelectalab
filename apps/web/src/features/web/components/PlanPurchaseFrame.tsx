'use client';

import { useEffect, useState } from 'react';
import { useAuth } from '@/hooks/useAuth';
import { PLAN_MEASURED, readConsent } from '../measure';

export default function PlanPurchaseFrame() {
  const { user } = useAuth();
  const [ready, setReady] = useState(false);
  const billing = user?.tenant?.billing;
  const manages = Boolean(billing?.can_pay) && !user?.impersonator;
  const state = billing?.state;

  useEffect(() => {
    let asked = false;
    try { asked = sessionStorage.getItem(PLAN_MEASURED) === '1'; } catch {}
    setReady(!asked && manages && state === 'active' && readConsent() === 'all');
  }, [manages, state]);

  return ready ? <iframe src="/medicion/plan" title="Medición" aria-hidden="true" tabIndex={-1} hidden referrerPolicy="no-referrer" data-plan-purchase /> : null;
}
