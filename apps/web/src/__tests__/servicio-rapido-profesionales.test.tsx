import { describe, expect, it, vi } from 'vitest';
import { render } from '@testing-library/react';
import QuickService from '@/features/services/components/QuickService';
import type { ServiciosSchemas } from '@/types/panel';

vi.mock('@/lib/axios', () => ({
  api: { get: vi.fn(() => new Promise(() => undefined)) },
}));

const saved = {
  id: 'srv-1', name: 'Limpieza facial', duration_minutes: 45, price: '80.00', professional_ids: ['pro-ana'],
} as ServiciosSchemas['SavedService'];

vi.mock('@/features/services/components/FormService', () => ({
  default: ({ onSubmitSuccess }: { onSubmitSuccess?: (service?: ServiciosSchemas['SavedService']) => void }) => {
    onSubmitSuccess?.(saved);
    return null;
  },
}));

describe('Servicio creado desde la agenda', () => {
  it('conserva quién lo hace para que la cita solo ofrezca a esas personas', () => {
    const onCreated = vi.fn();
    render(<QuickService isOpen onClose={() => undefined} onCreated={onCreated} />);

    expect(onCreated).toHaveBeenCalledWith({ id: 'srv-1', name: 'Limpieza facial', duration_minutes: 45, price: '80.00', professional_ids: ['pro-ana'] });
  });
});
