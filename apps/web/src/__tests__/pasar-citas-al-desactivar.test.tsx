import { describe, expect, it } from 'vitest';
import { render } from '@testing-library/react';
import TransferPreviewNote, { type TransferPreview } from '@/features/professionals/components/TransferPreviewNote';

const cita = (code: string, reason?: string) => ({
  id: code, code, starts_at: '2026-12-18 08:00:00', customer: 'Adriana Reyes', service: 'Control', branch: 'Sede Central', ...(reason ? { reason } : {}),
});

describe('Pasar las citas al desactivar a alguien', () => {
  it('si ninguna se puede pasar, no lo pinta como logro ni dice que se pasarán', () => {
    const preview: TransferPreview = { to: { id: 'p2', display_name: 'Dr. Carlos Pérez' }, moved: [], blocked: [cita('C-0420', 'Dr. Carlos Pérez no atiende a esa hora') as TransferPreview['blocked'][number]] };
    const { container } = render(<TransferPreviewNote preview={preview} />);

    const titulo = container.querySelector('[data-transfer-headline]')!;
    expect(titulo.textContent).toBe('Ninguna cita se puede pasar a Dr. Carlos Pérez.');
    expect(titulo.className).not.toContain('emerald');
    expect(container.textContent).toContain('Al guardar, su registro se desactiva y sus citas siguen a su nombre.');
    expect(container.textContent).not.toContain('se pasan las citas');
  });

  it('si algunas se pueden pasar, lo dice en verde y lista las que no con su motivo', () => {
    const preview: TransferPreview = {
      to: { id: 'p2', display_name: 'Dr. Carlos Pérez' },
      moved: [cita('C-0421'), cita('C-0419')],
      blocked: [cita('C-0418', 'ese día no atiende en esta sede') as TransferPreview['blocked'][number]],
    };
    const { container } = render(<TransferPreviewNote preview={preview} />);

    expect(container.querySelector('[data-transfer-headline]')!.className).toContain('emerald');
    expect(container.textContent).toContain('Se pasan 2 citas a Dr. Carlos Pérez.');
    expect(container.querySelector('[data-transfer-blocked]')!.textContent).toContain('C-0418 · 18/12/2026 08:00 · Adriana Reyes: ese día no atiende en esta sede');
    expect(container.textContent).toContain('Al guardar, se pasan las citas y su registro se desactiva.');
  });
});
