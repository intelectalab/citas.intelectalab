'use client';

import { useEffect, useState } from 'react';
import { api } from '@/lib/axios';
import FormService from './FormService';
import type { ServiceCategoryRow } from '../services';

export interface CreatedService {
  id: string;
  name: string;
  duration_minutes: number;
  price: string;
  professional_ids: string[];
}

interface QuickServiceProps {
  isOpen: boolean;
  onClose: () => void;
  onCreated: (service: CreatedService) => void;
}

export default function QuickService({ isOpen, onClose, onCreated }: QuickServiceProps) {
  const [categories, setCategories] = useState<{ label: string; value: string }[]>([]);

  useEffect(() => {
    if (!isOpen) return;

    api.get<ServiceCategoryRow[]>('/service-categories')
      .then((res) => setCategories(res.data.map((category) => ({ value: category.id, label: category.name }))))
      .catch(() => setCategories([]));
  }, [isOpen]);

  return (
    <FormService
      isOpen={isOpen}
      onClose={onClose}
      categories={categories}
      onSubmitSuccess={(service) => {
        if (service?.id) {
          onCreated({
            id: service.id,
            name: service.name,
            duration_minutes: Number(service.duration_minutes),
            price: String(service.price ?? '0'),
            professional_ids: service.professional_ids,
          });
        }
      }}
    />
  );
}
