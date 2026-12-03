import { describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import PlanAddons from '@/features/billing/components/PlanAddons';

vi.mock('@/lib/axios', () => ({
  api: { get: vi.fn(() => new Promise(() => undefined)), post: vi.fn(() => new Promise(() => undefined)), delete: vi.fn(() => new Promise(() => undefined)) },
}));

describe('Tu plan: complemento quitado porque el plan nuevo ya lo incluye', () => {
  it('avisa qué complemento se quitó, por qué y que ya no se cobra', () => {
    const { container } = render(
      <PlanAddons
        onDone={() => undefined}
        info={{ mine: [], available: [], billing_cycle: 'monthly', total: 0, dropped: [{ id: 'ia', name: 'Recepcionista con IA por WhatsApp', removed_on: '2026-12-02', plan: 'Empresarial' }] }}
      />,
    );

    const note = container.querySelector('[data-addon-dropped="ia"]');
    expect(note?.textContent).toContain('quitamos «Recepcionista con IA por WhatsApp» porque tu plan Empresarial ya lo incluye');
    expect(note?.textContent).toContain('ya no se cobra aparte');
    expect(screen.getByText('Complementos')).toBeTruthy();
  });

  it('sin complementos ni avisos no muestra nada', () => {
    const { container } = render(<PlanAddons onDone={() => undefined} info={{ mine: [], available: [], billing_cycle: 'monthly', total: 0 }} />);

    expect(container.querySelector('[data-plan-addons]')).toBeNull();
  });
});
