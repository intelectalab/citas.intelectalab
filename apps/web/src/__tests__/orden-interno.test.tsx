import { describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor, act, renderHook } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import DrawerFooter from '@/app/components/common/DrawerFooter';
import { allCard, CARD_TONES, filterCards, toggleCard } from '@/app/components/ui/table/filterCards';
import { useLoad } from '@/hooks/useLoad';

vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({}) }));

const { screenFor } = await import('@/app/components/layout/menu');

describe('Pie de los paneles laterales', () => {
  it('cancela, guarda y muestra el texto mientras guarda', async () => {
    const onCancel = vi.fn();
    const { rerender } = render(<form id="f"><DrawerFooter onCancel={onCancel} form="f" saving={false} submitLabel="Guardar cambios" /></form>);
    await userEvent.click(screen.getByRole('button', { name: 'Cancelar' }));
    expect(onCancel).toHaveBeenCalledOnce();
    expect(screen.getByRole('button', { name: 'Guardar cambios' }).getAttribute('type')).toBe('submit');
    rerender(<form id="f"><DrawerFooter onCancel={onCancel} form="f" saving submitLabel="Guardar cambios" /></form>);
    expect((screen.getByRole('button', { name: 'Guardando...' }) as HTMLButtonElement).disabled).toBe(true);
  });

  it('con acción propia el botón no envía el formulario', async () => {
    const onSubmit = vi.fn();
    render(<DrawerFooter look="modern" onCancel={() => undefined} onSubmit={onSubmit} submitData={{ 'data-submit': 'x' }} submitLabel="Aplicar" />);
    const button = screen.getByRole('button', { name: 'Aplicar' });
    expect(button.getAttribute('type')).toBe('button');
    expect(button.getAttribute('data-submit')).toBe('x');
    await userEvent.click(button);
    expect(onSubmit).toHaveBeenCalledOnce();
  });

  it('sin texto de guardar solo queda Cancelar', () => {
    render(<DrawerFooter onCancel={() => undefined} />);
    expect(screen.getAllByRole('button')).toHaveLength(1);
  });
});

describe('Tarjetas que filtran', () => {
  it('marca la elegida y al pulsarla otra vez se quita', () => {
    let active = 'a';
    const set = (update: (current: string) => string) => { active = update(active); };
    const cards = filterCards([{ id: 'a', title: 'A', icon: null, ...CARD_TONES.amber }, { id: 'b', title: 'B', icon: null, ...CARD_TONES.rose }], active, () => 3, toggleCard(set));
    expect(cards[0].borderColorClass).toBe(CARD_TONES.amber.active);
    expect(cards[1].borderColorClass).toBe(CARD_TONES.rose.hover);
    cards[0].onClick!();
    expect(active).toBe('');
    cards[1].onClick!();
    expect(active).toBe('b');
    expect(allCard({ title: 'Todas', value: 1, icon: null, selected: true, onClick: () => undefined }).borderColorClass).toContain('ring-slate-400/20');
  });
});

describe('Permiso de cada pantalla en una sola lista', () => {
  it('toma el permiso del menú y respeta los casos especiales', () => {
    expect(screenFor('/agenda')?.perm).toBe('agenda.view');
    expect(screenFor('/payments/vouchers')?.perm).toBe('payments.review');
    expect(screenFor('/payments')?.perm).toBe('payments.view');
    expect(screenFor('/messages/assistant')?.module).toBe('ai_assistant');
    expect(screenFor('/settings/respaldos')?.perm).toBe('backups.manage');
    expect(screenFor('/settings/webhooks')?.perm).toBe('integrations.view');
    expect(screenFor('/settings/reglas')?.perm).toBe('settings.view');
    expect(screenFor('/professionals')?.perm).toBe('professionals.view');
    expect(screenFor('/professionals/123')).toBeUndefined();
    expect(screenFor('/surveys')?.module).toBe('surveys');
    expect(screenFor('/agenda')?.module).toBe('agenda');
    expect(screenFor('/inventory/kardex')?.module).toBe('inventory');
    expect(screenFor('/inventory/kardex')?.perm).toBe('inventory.view');
    expect(screenFor('/home')).toBeUndefined();
  });
});

describe('Cargar datos, mostrar error y recargar', () => {
  it('guarda lo cargado, muestra el error con su texto y recarga', async () => {
    const fetch = vi.fn().mockResolvedValueOnce({ n: 1 }).mockRejectedValueOnce(new Error('x')).mockResolvedValueOnce({ n: 2 });
    const { result } = renderHook(() => useLoad<{ n: number }>(fetch, [], () => 'No se pudo cargar.'));
    await waitFor(() => expect(result.current.data).toEqual({ n: 1 }));
    expect(result.current.loading).toBe(false);
    await act(() => result.current.reload());
    expect(result.current.error).toBe('No se pudo cargar.');
    expect(result.current.data).toEqual({ n: 1 });
    await act(() => result.current.reload());
    expect(result.current.error).toBe('');
    expect(result.current.data).toEqual({ n: 2 });
  });
});
