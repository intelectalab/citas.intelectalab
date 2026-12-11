import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import Can from '@/app/components/common/Can';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { DataTable } from '@/app/components/ui/table/DataTable';
import { isWritePermission, READ_ONLY_REASON } from '@/hooks/useReadOnly';

const state = { billing: null as null | { state: string; message: string | null } };

vi.mock('next/navigation', () => ({
  usePathname: () => '/customers',
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
  useSearchParams: () => new URLSearchParams(),
}));

vi.mock('@/hooks/useAuth', () => ({
  useAuth: () => ({
    can: () => true,
    hasModule: () => true,
    user: { id: 1, permissions: [], tenant: state.billing ? { id: 't', billing: state.billing } : { id: 't', billing: null } },
  }),
}));

const lock = (message: string | null = null) => { state.billing = { state: 'locked', message }; };

describe('Empresa en solo lectura', () => {
  beforeEach(() => { state.billing = { state: 'active', message: null }; });

  it('distingue lo que registra de lo que solo mira', () => {
    expect(isWritePermission('customers.create')).toBe(true);
    expect(isWritePermission('agenda.cancel')).toBe(true);
    expect(isWritePermission('customers.view')).toBe(false);
    expect(isWritePermission('reports.export')).toBe(false);
    expect(isWritePermission('billing.edit')).toBe(false);
  });

  it('con el plan al día los botones funcionan', async () => {
    const onClick = vi.fn();
    render(<Can permission="customers.create"><button type="button" onClick={onClick}>Nuevo cliente</button></Can>);
    await userEvent.click(screen.getByRole('button', { name: 'Nuevo cliente' }));
    expect(onClick).toHaveBeenCalled();
  });

  it('en solo lectura el botón que registra se apaga y explica por qué', async () => {
    lock('Tu empresa está en solo lectura porque el plan no está pagado.');
    const onClick = vi.fn();
    render(<Can permission="agenda.create"><button type="button" onClick={onClick}>Agendar</button></Can>);
    const button = screen.getByRole('button', { name: 'Agendar' });
    expect(button.getAttribute('aria-disabled')).toBe('true');
    await userEvent.click(button);
    expect(onClick).not.toHaveBeenCalled();
    expect(screen.getByRole('tooltip').textContent).toContain('el plan no está pagado');
  });

  it('en solo lectura lo que solo mira sigue disponible', async () => {
    lock();
    const onClick = vi.fn();
    render(<Can permission="reports.export"><button type="button" onClick={onClick}>Exportar</button></Can>);
    await userEvent.click(screen.getByRole('button', { name: 'Exportar' }));
    expect(onClick).toHaveBeenCalled();
  });

  it('el «Guardar» de un formulario lateral queda apagado con su motivo', async () => {
    lock();
    const onSubmit = vi.fn((event) => event.preventDefault());
    render(
      <FormDrawer isOpen onClose={() => {}} title="Nuevo cliente">
        <form onSubmit={onSubmit}>
          <input aria-label="Nombre" />
          <button type="submit">Guardar</button>
        </form>
      </FormDrawer>,
    );
    const save = screen.getByRole('button', { name: 'Guardar' });
    expect(save.getAttribute('aria-disabled')).toBe('true');
    const note = screen.getByRole('note');
    expect(note.textContent).toContain(READ_ONLY_REASON);
    expect(save.getAttribute('aria-describedby')).toBe(note.id);
    await userEvent.click(save);
    await userEvent.type(screen.getByLabelText('Nombre'), 'Ana{Enter}');
    expect(onSubmit).not.toHaveBeenCalled();
  });

  it('un formulario lateral sin botón de guardar no muestra el aviso', () => {
    lock();
    render(<FormDrawer isOpen onClose={() => {}} title="Detalle"><p>Solo para ver</p></FormDrawer>);
    expect(screen.queryByRole('note')).toBeNull();
  });

  it('con el plan al día el formulario guarda', async () => {
    const onSubmit = vi.fn((event) => event.preventDefault());
    render(
      <FormDrawer isOpen onClose={() => {}} title="Nuevo cliente">
        <form onSubmit={onSubmit}><button type="submit">Guardar</button></form>
      </FormDrawer>,
    );
    await userEvent.click(screen.getByRole('button', { name: 'Guardar' }));
    expect(onSubmit).toHaveBeenCalled();
    expect(screen.queryByRole('note')).toBeNull();
  });

  it('el «Nuevo» de las listas se apaga en solo lectura', async () => {
    lock();
    const onNew = vi.fn();
    render(<DataTable<{ id: number }> title="Clientes" primaryActionLabel="Nuevo cliente" onPrimaryAction={onNew} columns={[]} data={[]} getItemKey={(r) => r.id} />);
    const button = screen.getByRole('button', { name: 'Nuevo cliente' });
    expect(button.getAttribute('aria-disabled')).toBe('true');
    await userEvent.click(button);
    expect(onNew).not.toHaveBeenCalled();
    expect(screen.getByRole('tooltip').textContent).toContain('solo lectura');
  });

  it('una lista que se puede usar en solo lectura deja su «Nuevo» encendido', async () => {
    lock();
    const onNew = vi.fn();
    render(<DataTable<{ id: number }> title="Ayuda" primaryActionLabel="Nuevo pedido" onPrimaryAction={onNew} allowWhenReadOnly columns={[]} data={[]} getItemKey={(r) => r.id} />);
    await userEvent.click(screen.getByRole('button', { name: 'Nuevo pedido' }));
    expect(onNew).toHaveBeenCalled();
  });
});
