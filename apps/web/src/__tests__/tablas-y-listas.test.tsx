import { beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ComponentType } from 'react';

const { get, replace } = vi.hoisted(() => ({ get: vi.fn(), replace: vi.fn() }));

vi.mock('@/lib/axios', () => ({ api: { get, post: vi.fn(() => new Promise(() => undefined)), put: vi.fn(), delete: vi.fn() }, readBranchFocus: () => '' }));
vi.mock('next/navigation', () => {
  const router = { push: vi.fn(), replace };
  return { useRouter: () => router, usePathname: () => '/', useSearchParams: () => new URLSearchParams(), useParams: () => ({}) };
});
vi.mock('@/hooks/useAuth', () => {
  const auth = { user: { tenant: { id: 't', currency: { code: 'PEN' } }, is_saas_admin: false }, can: () => true, hasModule: () => true };
  return { useAuth: () => auth };
});

import DateField from '@/app/components/common/DateField';
import Select from '@/app/components/common/Select';
import AppointmentsTable from '@/features/appointments/components/AppointmentsTable';
import BlocksTable from '@/features/blocks/components/BlocksTable';
import HolidaysTable from '@/features/blocks/components/HolidaysTable';
import BranchesTable from '@/features/branches/components/BranchesTable';
import BusinessTypesTable from '@/features/business-types/components/BusinessTypesTable';
import ContactsTable from '@/features/contacts/components/ContactsTable';
import CustomersTable from '@/features/customers/components/CustomersTable';
import CustomerMessages from '@/features/messages/components/CustomerMessages';
import SaaSPlansTable from '@/features/plans/components/SaaSPlansTable';
import ProfessionalsTable from '@/features/professionals/components/ProfessionalsTable';
import RecordsTable from '@/features/records/components/RecordsTable';
import InvoicesPage from '@/features/sales/components/InvoicesPage';
import ServicesTable from '@/features/services/components/ServicesTable';
import SurveysPage from '@/features/surveys/components/SurveysPage';
import TenantsTable from '@/features/tenants/components/TenantsTable';

const TABLES: [string, string, ComponentType][] = [
  ['Citas', '/appointments', AppointmentsTable],
  ['Bloqueos', '/availability-blocks', BlocksTable],
  ['Feriados', '/holidays', (() => <HolidaysTable branches={[]} tabs={[]} activeTab="holidays" onTabChange={() => {}} onCount={() => {}} />) as ComponentType],
  ['Sedes', '/branches', BranchesTable],
  ['Rubros', '/admin/business-types', BusinessTypesTable],
  ['Contactos', '/tenant-contacts', ContactsTable],
  ['Planes', '/saas-plans', SaaSPlansTable],
  ['Profesionales', '/professionals', ProfessionalsTable],
  ['Fichas', '/care-records', RecordsTable],
  ['Servicios', '/services', ServicesTable],
  ['Empresas', '/tenants', TenantsTable],
  ['Clientes', '/customers', CustomersTable],
];

const pending = () => new Promise(() => {});
const page = (extra: object = {}) => ({ data: { data: [], total: 0, current_page: 1, per_page: 6, last_page: 1, counts: {}, ...extra } });

beforeEach(() => {
  get.mockReset();
  replace.mockReset();
  sessionStorage.clear();
  localStorage.clear();
  window.history.replaceState(null, '', '/');
});

describe('Una tabla que no pudo cargar', () => {
  it.each(TABLES)('%s: lo dice, no afirma que está vacía y deja reintentar', async (_name, url, Table) => {
    get.mockImplementation((asked: string) => (asked === url ? Promise.reject(new Error('sin red')) : pending()));
    render(<Table />);

    const alert = await screen.findByRole('alert');
    expect(alert.textContent).toMatch(/No se pud(o|ieron) cargar/);
    await act(() => new Promise((done) => setTimeout(done, 700)));
    expect(document.querySelector('[data-table-empty]')).toBeNull();
    expect(document.querySelector('[class*=tabCount]')).toBeNull();

    const before = get.mock.calls.filter(([asked]) => asked === url).length;
    await userEvent.click(screen.getByRole('button', { name: 'Reintentar' }));
    await waitFor(() => expect(get.mock.calls.filter(([asked]) => asked === url).length).toBeGreaterThan(before));
  });

  it('al reintentar con éxito el aviso desaparece', async () => {
    get.mockImplementation((asked: string) => (asked === '/tenant-contacts' ? Promise.reject(new Error('sin red')) : pending()));
    render(<ContactsTable />);
    await screen.findByRole('alert');

    get.mockResolvedValue({ data: [] });
    await userEvent.click(screen.getByRole('button', { name: 'Reintentar' }));
    await waitFor(() => expect(screen.queryByRole('alert')).toBeNull());
    await waitFor(() => expect(document.querySelector('[data-table-empty]')).not.toBeNull(), { timeout: 2000 });
  });
});

describe('Mensajes del cliente', () => {
  const customer = { id: 'c1', first_name: 'Ana', last_name: 'Ruiz' } as never;

  it('dice «Cargando…» mientras llega la lista', () => {
    get.mockImplementation(pending);
    render(<CustomerMessages customer={customer} consents={null} canView canEditConsents={false} />);
    expect(screen.getByText('Cargando…')).toBeTruthy();
    expect(screen.queryByText('Aún no se le envió ningún mensaje.')).toBeNull();
  });

  it('si falla, avisa y deja reintentar', async () => {
    get.mockRejectedValue(new Error('sin red'));
    render(<CustomerMessages customer={customer} consents={null} canView canEditConsents={false} />);
    expect((await screen.findByRole('alert')).textContent).toContain('No se pudieron cargar los mensajes.');
    expect(screen.getByRole('button', { name: 'Reintentar' })).toBeTruthy();
  });
});

describe('Listas largas', () => {
  it('Boletas y facturas pide al servidor la página y lo que se busca', async () => {
    const row = { id: 'i1', number: 'B001-00000001', doc_type: 'boleta', doc_type_label: 'Boleta', status: 'issued', sunat_status: 'accepted', total: 10, currency: 'PEN', issued_at: '2026-12-01T10:00:00Z' };
    get.mockResolvedValue(page({ data: [row], total: 800, last_page: 134, counts: { all: 800, attention: 7, accepted: 700, today: 0, rejected: 0, pending: 7, simulated: 0 } }));
    render(<InvoicesPage />);
    await screen.findByText('Página 1 de 134');
    expect(screen.getByText('Por enviar o rechazados (7)')).toBeTruthy();

    await userEvent.click(screen.getByRole('button', { name: 'Página siguiente' }));
    await waitFor(() => expect(get.mock.lastCall?.[1].params).toMatchObject({ page: 2, per_page: 6 }));

    fireEvent.change(screen.getByLabelText('Buscar comprobante'), { target: { value: 'ana' } });
    await waitFor(() => expect(get.mock.lastCall?.[1].params).toMatchObject({ page: 1, search: 'ana' }));
  });

  it('Fichas manda el periodo y el estado al servidor y muestra el total de verdad', async () => {
    get.mockResolvedValue(page({ total: 900, last_page: 150, counts: { all: 900, draft: 40, locked: 860 } }));
    render(<RecordsTable />);
    expect((await screen.findAllByText('900')).length).toBeGreaterThan(0);
    expect(get.mock.lastCall?.[1].params.from).toBeTruthy();

    await userEvent.click(screen.getByText('Borradores'));
    await waitFor(() => expect(get.mock.lastCall?.[1].params).toMatchObject({ status: 'draft', page: 1 }));
  });
});

describe('Encuestas', () => {
  it('un aviso antiguo con ?survey= abre esa encuesta', async () => {
    window.history.replaceState(null, '', '/surveys?survey=abc');
    get.mockImplementation(pending);
    render(<SurveysPage />);
    await waitFor(() => expect(replace).toHaveBeenCalledWith('/surveys/abc'));
  });

  it('se pueden exportar', async () => {
    window.history.replaceState(null, '', '/surveys');
    const summary = { nps: 0, average: 9, answered: 1, delivered: 1, response_rate: 100, pending: 0, google_invited: 0, google_clicked: 0, published: 0 };
    const board = { summary, periods: [{ value: '90', label: 'Últimos 90 días' }], config: { enabled: true, google_url: 'x' }, options: { branches: [], professionals: [], services: [] }, by_professional: [], by_service: [], by_branch: [], branch_locked: false, can_edit: false };
    get.mockImplementation((_url: string, config: { params: { only?: string } }) => Promise.resolve(config.params.only === 'board' ? { data: board } : page({ counts: { all: 0 } })));
    render(<SurveysPage />);
    expect(await screen.findByRole('button', { name: /Exportar/ })).toBeTruthy();
  });
});

describe('Grupos de clientes', () => {
  it('se eligen también desde «Filtro» y mueven la misma pestaña', async () => {
    get.mockImplementation((asked: string) => {
      if (asked === '/customers/segments') return Promise.resolve({ data: { total: 9, segments: [{ key: 'new', count: 4 }, { key: 'vip', count: 2 }] } });
      if (asked === '/customers') return Promise.resolve(page());
      return pending();
    });
    render(<CustomersTable />);
    await waitFor(() => expect(get.mock.calls.some(([asked]) => asked === '/customers')).toBe(true));
    await userEvent.click(screen.getByRole('button', { name: 'Filtro' }));
    await userEvent.click(await screen.findByLabelText('Grupo'));
    await userEvent.click(document.querySelector('[data-option="vip"]')!);
    await waitFor(() => expect(get.mock.calls.filter(([asked]) => asked === '/customers').at(-1)?.[1].params.segment).toBe('vip'));
  });
});

describe('Listas y fechas de los formularios', () => {
  it('una lista sin opciones no dice «Nada coincide»', async () => {
    render(<Select ariaLabel="Sala" value="" onChange={() => {}} options={[]} />);
    await userEvent.click(screen.getByLabelText('Sala'));
    expect(screen.getByText('No hay opciones para elegir')).toBeTruthy();
    expect(screen.queryByText(/Nada coincide/)).toBeNull();
  });

  it('la fecha fuera de tope se explica a la vista, también al salir del campo', async () => {
    render(<><DateField ariaLabel="Fecha" value="" min="2026-12-10" max="2026-12-20" onChange={() => {}} /><button type="button">Otro</button></>);
    const status = document.querySelector('[data-date-problem]')!;
    expect(status.className).toBe('sr-only');

    screen.getByRole('button', { name: 'Fecha' }).focus();
    await userEvent.keyboard('01/12/2026');
    await userEvent.click(screen.getByRole('button', { name: 'Otro' }));
    expect(status.textContent).toContain('no se puede elegir aquí: la primera fecha es el 10 dic 2026');
    expect(status.className).not.toContain('sr-only');

    screen.getByRole('button', { name: 'Fecha' }).focus();
    await userEvent.keyboard('25/12/2026{Enter}');
    expect(status.textContent).toContain('la última fecha es el 20 dic 2026');
  });
});
