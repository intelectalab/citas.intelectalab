import { beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';

const apiGet = vi.fn();
const apiPost = vi.fn();
const apiPut = vi.fn();

vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({ user: { tenant: { vocabulary: {} } }, can: () => true, hasModule: () => true }) }));
vi.mock('@/lib/axios', () => ({ api: { get: (...args: unknown[]) => apiGet(...args), post: (...args: unknown[]) => apiPost(...args), put: (...args: unknown[]) => apiPut(...args) } }));
vi.mock('next/navigation', () => ({ useParams: () => ({ id: 'c1' }), useRouter: () => ({ push: vi.fn(), replace: vi.fn() }), usePathname: () => '/' }));
vi.mock('@/features/customers/components/CustomerPicker', () => ({ default: () => null }));
vi.mock('@/features/portal/components/GuestFields', () => ({ default: () => null, emptyGuest: { email: '', marketing: false }, guestReady: () => true }));

const { default: FormClass } = await import('@/features/classes/components/FormClass');
const { default: ClassDetail } = await import('@/features/classes/components/ClassDetail');
const { default: PublicClasses } = await import('@/features/booking/components/PublicClasses');

const clase = {
  id: 'c1', version: 'v1', title: 'Yoga', status: 'scheduled', state: 'open', date: '2027-01-15', time: '18:00', end_time: '19:00', capacity: 5, taken: 2, free: 3, waitlist: 0,
  online_booking: true, notes: null, service: { id: 's1', name: 'Yoga' }, professional: { id: 'p1', display_name: 'Ana', color_code: null }, branch: { id: 'b1', name: 'Centro' }, room: null,
};
const options = {
  branches: [{ id: 'b1', name: 'Centro' }], rooms: [], professionals: [{ id: 'p1', display_name: 'Ana', branch_ids: ['b1'] }],
  services: [{ id: 's1', name: 'Yoga', capacity: 5, duration_minutes: 60, price: 30, professional_ids: [] }],
};

beforeEach(() => { apiGet.mockReset(); apiPost.mockReset(); apiPut.mockReset(); });

describe('cambiar una clase', () => {
  const abrir = (onSaved = vi.fn(), onReload = vi.fn().mockResolvedValue(undefined)) => {
    render(<FormClass isOpen onClose={vi.fn()} initialData={clase as never} options={options as never} onSaved={onSaved} onReload={onReload} />);
    return { onSaved, onReload };
  };
  const guardar = () => fireEvent.submit(document.querySelector('[data-class-form]') as HTMLFormElement);

  it('manda la versión que se abrió y dice a cuántos se avisó y a cuántos no les llegó', async () => {
    apiPut.mockResolvedValue({ data: { result: { promoted: 0, notified: 2, not_notified: 1 } } });
    const { onSaved } = abrir();
    guardar();

    await waitFor(() => expect(onSaved).toHaveBeenCalled());
    expect(apiPut.mock.calls[0][1]).toMatchObject({ version: 'v1', time: '18:00' });
    expect(onSaved.mock.calls[0][0]).toContain('Se avisó del cambio a 2 personas. A 1 no le llegó');
  });

  it('si otra persona la cambió, avisa y ofrece cargar los datos actuales', async () => {
    apiPut.mockRejectedValue({ response: { status: 409, data: { code: 'CLASS_CHANGED', message: 'Otra persona cambió esta clase mientras la editabas.' } } });
    const { onSaved, onReload } = abrir();
    guardar();

    expect(await screen.findByText(/Otra persona cambió esta clase/)).toBeTruthy();
    fireEvent.click(screen.getByText('Cargar los datos actuales'));
    await waitFor(() => expect(onReload).toHaveBeenCalled());
    expect(onSaved).not.toHaveBeenCalled();
  });

  it('la ficha muestra la hora nueva apenas se guarda, sin esperar otra consulta', async () => {
    const ficha = { ...clase, options, enrollments: [], price: 30, can: { create: true }, rules: { waitlist: true } };
    apiGet.mockResolvedValueOnce({ data: ficha }).mockReturnValue(new Promise(() => undefined));
    apiPut.mockResolvedValue({ data: { ...ficha, time: '20:00', end_time: '21:00', result: { promoted: 0, notified: 1, not_notified: 0 } } });
    render(<ClassDetail />);
    fireEvent.click(await screen.findByText('Cambiar clase'));
    await waitFor(() => expect(document.querySelector('[data-class-form]')).toBeTruthy());
    guardar();

    expect(await screen.findByText(/Se avisó del cambio a 1 persona\./)).toBeTruthy();
    expect(document.querySelector('[data-class-detail]')?.textContent).toContain('20:00');
  });
});

describe('inscripción pública a una clase', () => {
  it('con la verificación encendida no deja enviar hasta pasarla y manda la ficha', async () => {
    let pasar: (token: string) => void = () => undefined;
    (window as unknown as { turnstile: unknown }).turnstile = { render: (_: unknown, o: { callback: (t: string) => void }) => { pasar = o.callback; return 'w1'; }, reset: vi.fn(), remove: vi.fn() };
    apiGet.mockResolvedValue({ data: { classes: [clase] } });
    apiPost.mockResolvedValue({ data: { message: 'Listo' } });
    render(<PublicClasses slug="spa" documentTypes={[]} privacyHtml={null} dependentLabel="Dependiente" captchaSiteKey="0x4" />);

    fireEvent.click(await screen.findByText('Inscribirme'));
    const enviar = document.querySelector('[data-public-class-submit]') as HTMLButtonElement;
    await waitFor(() => expect(document.querySelector('[data-turnstile]')).toBeTruthy());
    expect(enviar.disabled).toBe(true);

    await waitFor(() => { pasar('humano'); expect(enviar.disabled).toBe(false); });
    fireEvent.click(enviar);
    await waitFor(() => expect(apiPost.mock.calls[0][1]).toMatchObject({ turnstile_token: 'humano' }));
  });
});
