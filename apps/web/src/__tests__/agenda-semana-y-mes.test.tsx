import { describe, expect, it, vi } from 'vitest';
import { render } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { AgendaMonth, daysBetween, monthGrid, withLanes, type RangePayload } from '@/features/appointments/components/AgendaRange';
import type { Appointment } from '@/features/appointments/appointments';

const cita = (id: string, start: string, end: string, pro: string, status = 'confirmed'): Appointment => ({
  id, code: id, status, status_name: status, next_statuses: [], can_reschedule: true,
  starts_at: start, ends_at: end, occupied_until: end, duration_minutes: (Number(end.slice(11, 13)) - Number(start.slice(11, 13))) * 60,
  price: '0', source: 'backoffice', notes: null, reschedule_count: 0, override_reason: null, cancel_reason: null,
  customer: { id: `c-${id}`, code: 'CLI', name: `Cliente ${id}`, phone: null }, dependent: null,
  service: { id: 's', name: 'Servicio' }, professional: { id: pro, display_name: pro === 'p1' ? 'Carla' : 'Jorge' },
} as unknown as Appointment);

const datos = (appointments: Appointment[]): RangePayload => ({
  from: '2027-02-22', to: '2027-04-04', now: '2027-03-10T09:00',
  holidays: [{ date: '2027-03-17', name: 'Feriado de prueba', closed: true }],
  professionals: [
    { id: 'p1', display_name: 'Carla', color_code: null, schedules: [1, 2, 3, 4, 5].map((weekday) => ({ weekday, starts: '09:00', ends: '13:00' })) },
    { id: 'p2', display_name: 'Jorge', color_code: null, schedules: [1, 2, 3, 4, 5].map((weekday) => ({ weekday, starts: '09:00', ends: '13:00' })) },
  ],
  blocks: [],
  appointments,
});

describe('Agenda: semana en carriles', () => {
  it('reparte en carriles las citas que se cruzan y deja sola la que no choca', () => {
    const placed = withLanes([
      cita('a', '2027-03-10T09:00', '2027-03-10T10:00', 'p1'),
      cita('b', '2027-03-10T09:30', '2027-03-10T10:30', 'p2'),
      cita('c', '2027-03-10T11:00', '2027-03-10T12:00', 'p1'),
    ]);
    const of = (id: string) => placed.find((item) => item.appointment.id === id)!;

    expect(of('a')).toMatchObject({ lane: 0, lanes: 2 });
    expect(of('b')).toMatchObject({ lane: 1, lanes: 2 });
    expect(of('c')).toMatchObject({ lane: 0, lanes: 1 });
  });
});

describe('Agenda: mes', () => {
  const { start, end } = monthGrid('2027-03-10');
  const days = daysBetween(start, end);
  const citas = [
    cita('a', '2027-03-10T09:00', '2027-03-10T11:00', 'p1'),
    cita('b', '2027-03-10T09:00', '2027-03-10T11:00', 'p2'),
    cita('x', '2027-03-11T09:00', '2027-03-11T10:00', 'p1', 'cancelled'),
  ];

  it('muestra la ocupación del día y los feriados', () => {
    const { container } = render(<AgendaMonth data={datos(citas)} days={days} appointments={citas} professionalId="" colors={{}} isPhone={false} month="2027-03-01" onOpen={() => {}} onDay={() => {}} />);
    const dia = (date: string) => container.querySelector(`[data-month-day="${date}"]`)!;

    expect(dia('2027-03-10').querySelector('[data-occupancy]')!.getAttribute('data-occupancy')).toBe('50');
    expect(dia('2027-03-11').querySelector('[data-occupancy]')!.getAttribute('data-occupancy')).toBe('0');
    expect(dia('2027-03-17').textContent).toContain('Feriado de prueba');
    expect(dia('2027-03-17').querySelector('[data-occupancy]')).toBeNull();
  });

  it('al hacer clic en un día lleva a ese día', async () => {
    const onDay = vi.fn();
    const { container } = render(<AgendaMonth data={datos(citas)} days={days} appointments={citas} professionalId="" colors={{}} isPhone={false} month="2027-03-01" onOpen={() => {}} onDay={onDay} />);

    await userEvent.click(container.querySelector('[data-month-day="2027-03-12"]')!);

    expect(onDay).toHaveBeenCalledWith('2027-03-12');
  });

  it('con filtro por profesional, la ocupación se calcula solo con su horario', () => {
    const suyas = citas.filter((a) => a.professional?.id === 'p1');
    const { container } = render(<AgendaMonth data={datos(suyas)} days={days} appointments={suyas} professionalId="p1" colors={{}} isPhone={false} month="2027-03-01" onOpen={() => {}} onDay={() => {}} />);

    expect(container.querySelector('[data-month-day="2027-03-10"] [data-occupancy]')!.getAttribute('data-occupancy')).toBe('50');
    expect(container.querySelectorAll('[data-month-appointment]').length).toBe(1);

    const sinFiltro = render(<AgendaMonth data={datos(suyas)} days={days} appointments={suyas} professionalId="" colors={{}} isPhone={false} month="2027-03-01" onOpen={() => {}} onDay={() => {}} />);
    expect(sinFiltro.container.querySelector('[data-month-day="2027-03-10"] [data-occupancy]')!.getAttribute('data-occupancy')).toBe('25');
  });
});
