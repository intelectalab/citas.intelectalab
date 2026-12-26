import { beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

const apiGet = vi.fn();
const apiPost = vi.fn();
let allowed = true;

vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({ user: { tenant: { vocabulary: {}, rules: {} } }, can: () => allowed, hasModule: () => true }) }));
vi.mock('@/lib/axios', () => ({ api: { get: (...args: unknown[]) => apiGet(...args), post: (...args: unknown[]) => apiPost(...args), put: vi.fn(), delete: vi.fn() } }));
vi.mock('next/navigation', () => ({ useParams: () => ({ token: 'tok-1' }), useRouter: () => ({ push: vi.fn(), replace: vi.fn() }), usePathname: () => '/' }));

const { default: OffPeakPrices } = await import('@/features/offpeak/components/OffPeakPrices');
const { default: NextVisitCard } = await import('@/features/sales/components/NextVisitCard');
const { default: RestFields } = await import('@/features/services/components/RestFields');
const { default: OfferPrice } = await import('@/app/components/common/OfferPrice');
const { daysText } = await import('@/features/offpeak/offPeak');

const base = { items: [], suggestions: [], branches: [{ id: 'b1', name: 'Centro' }], services: [{ id: 's1', name: 'Corte' }], all_branches: true };

beforeEach(() => {
  allowed = true;
  apiGet.mockReset();
  apiPost.mockReset();
  apiPost.mockResolvedValue({ data: { id: 'x' } });
});

describe('Precio en horas vacías', () => {
  it('una sugerencia abre el formulario con el día y las horas puestos', async () => {
    apiGet.mockResolvedValue({ data: { ...base, suggestions: [{ weekday: 2, starts_local: '08:00', ends_local: '12:00', occupancy: 4 }] } });
    const user = userEvent.setup();
    render(<OffPeakPrices />);
    expect(await screen.findByText(/de 08:00 a 12:00\. Se ocupa el 4%\./)).toBeTruthy();
    expect(screen.getByText(/Todavía no tienes ninguno/)).toBeTruthy();
    await user.click(screen.getByRole('button', { name: /Poner descuento el martes/ }));
    expect((await screen.findByRole('button', { name: 'Martes' }))?.getAttribute('aria-pressed')).toBe('true');
    await user.type(screen.getByLabelText('Cuánto baja el precio (%) *'), '15');
    await user.click(screen.getByRole('button', { name: 'Crear descuento' }));
    await waitFor(() => expect(apiPost).toHaveBeenCalledWith('/off-peak-prices', expect.objectContaining({ weekdays: [2], starts_local: '08:00', ends_local: '12:00', percent: 15, branch_id: null, service_ids: null, active: true })));
  });

  it('sin citas suficientes no muestra el bloque de horas flojas', async () => {
    apiGet.mockResolvedValue({ data: base });
    render(<OffPeakPrices />);
    expect(await screen.findByText(/Todavía no tienes ninguno/)).toBeTruthy();
    expect(screen.queryByText(/horas más flojas/)).toBeNull();
  });

  it('escribe los días como se dicen', () => {
    expect(daysText([5, 2])).toBe('Martes y viernes');
    expect(daysText([0, 1, 2, 3, 4, 5, 6])).toBe('Todos los días');
  });

  it('tacha el precio normal solo si bajó', () => {
    const { container, rerender } = render(<OfferPrice price="40" listPrice="50" percent={20} />);
    expect((container.querySelector('s'))?.textContent).toContain('50.00');
    rerender(<OfferPrice price="50" listPrice={null} percent={null} />);
    expect(container.querySelector('s')).toBeNull();
  });
});

describe('Tiempo de reposo', () => {
  it('avisa si el reposo no cabe en el servicio', () => {
    const { rerender } = render(<RestFields start={30} minutes={30} duration={90} onChange={() => undefined} />);
    expect((screen.getByRole('status'))?.textContent).toContain('Trabajas 30 min, 30 min de reposo y trabajas 30 min más.');
    rerender(<RestFields start={60} minutes={30} duration={90} onChange={() => undefined} />);
    expect((screen.getByRole('status'))?.textContent).toContain('terminar antes de los 90 min');
  });

  it('apagarlo lo quita', () => {
    const onChange = vi.fn();
    render(<RestFields start={30} minutes={30} duration={90} onChange={onChange} />);
    fireEvent.click(screen.getByRole('switch', { name: 'Tiene tiempo de reposo' }));
    expect(onChange).toHaveBeenCalledWith({ rest_start_minutes: 0, rest_minutes: 0 });
  });
});

describe('¿Agendamos la próxima?', () => {
  const option = { starts_at: '2027-01-20T15:00:00+00:00', ends_at: '2027-01-20T15:30:00+00:00', starts_local: '2027-01-20T10:00', professional_id: 'p1', professional_name: 'Ana', branch_id: 'b1', price: '40.00', list_price: '50.00', off_peak_percent: 20 };
  const offer = { existing: null, service_id: 's1', service_name: 'Corte', customer_id: 'c1', customer_name: 'Rosa Núñez', customer_dependent_id: null, currency: 'PEN', options: [option] };

  it('agenda con un solo toque', async () => {
    apiGet.mockResolvedValue({ data: offer });
    render(<NextVisitCard saleId="v1" />);
    expect(await screen.findByText('¿Agendamos la próxima?')).toBeTruthy();
    await userEvent.click(screen.getByRole('button', { name: /10:00/ }));
    expect(apiPost).toHaveBeenCalledWith('/appointments', expect.objectContaining({ customer_id: 'c1', service_id: 's1', professional_id: 'p1', branch_id: 'b1', starts_at: '2027-01-20T10:00' }));
    expect(await screen.findByText(/Rosa Núñez vuelve el/)).toBeTruthy();
  });

  it('si ya tiene cita, muestra esa y no ofrece otra', async () => {
    apiGet.mockResolvedValue({ data: { existing: { id: 'a', code: 'A-1', starts_at: option.starts_at, starts_local: option.starts_local, service: 'Corte', professional: 'Ana' }, service_id: null, options: [] } });
    render(<NextVisitCard saleId="v1" />);
    expect(await screen.findByText(/Ya tiene su próxima cita/)).toBeTruthy();
    expect(screen.queryByRole('button')).toBeNull();
  });

  it('si la hora se ocupó, avisa y vuelve a pedir horas', async () => {
    apiGet.mockResolvedValue({ data: offer });
    apiPost.mockRejectedValue({ response: { status: 409, data: { message: 'Esa hora ya se ocupó.' } } });
    render(<NextVisitCard saleId="v1" />);
    await userEvent.click(await screen.findByRole('button', { name: /10:00/ }));
    expect(await screen.findByText(/Te mostramos otras horas/)).toBeTruthy();
    await waitFor(() => expect(apiGet).toHaveBeenCalledTimes(2));
  });

  it('sin permiso para agendar no pregunta ni consulta', () => {
    allowed = false;
    const { container } = render(<NextVisitCard saleId="v1" />);
    expect(container).toHaveProperty('childElementCount', 0);
    expect(apiGet).not.toHaveBeenCalled();
  });
});
