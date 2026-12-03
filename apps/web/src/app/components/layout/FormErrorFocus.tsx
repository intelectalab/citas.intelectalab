'use client';

import { useEffect } from 'react';
import { installFormErrorFocus } from '@/lib/formErrorFocus';

export default function FormErrorFocus() {
  useEffect(() => {
    installFormErrorFocus();
  }, []);

  return null;
}
