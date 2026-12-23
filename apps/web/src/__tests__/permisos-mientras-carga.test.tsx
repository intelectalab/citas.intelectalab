import { render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import Can, { LOADING_ACCESS } from '@/app/components/common/Can';

const auth = { user: null as object | null, loading: true, can: () => false };

vi.mock('@/hooks/useAuth', () => ({ useAuth: () => auth }));

const boton = () => render(<Can permission="customers.create" what="registrar clientes"><button type="button">Nuevo cliente</button></Can>);

describe('candado mientras carga la cuenta', () => {
  beforeEach(() => { auth.user = null; auth.loading = true; });

  it('no dice que falta permiso cuando aún no se sabe', () => {
    boton();

    expect(screen.getByText(LOADING_ACCESS)).toBeTruthy();
    expect(screen.queryByText(/no tiene permiso/)).toBeNull();
  });

  it('dice que falta permiso cuando ya cargó y no lo tiene', () => {
    auth.user = {};
    auth.loading = false;
    boton();

    expect(screen.getByText(/no tiene permiso para registrar clientes/)).toBeTruthy();
  });
});
