import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, renderHook, screen } from '@testing-library/react';

const persona: { user: Record<string, unknown> } = { user: {} };
const visita = { id: 'v', first_name: 'Visita', role_name: 'Visita', is_saas_admin: false, is_saas_support: false, is_tenant_admin: false, plan_slug: null, permissions: ['agenda.view', 'customers.view'], roles: [], tenant: { id: 't', name: 'Salón de ejemplo', modules: [] } };
let ruta = '/home';

vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({ user: persona.user, loading: false, isAuthenticated: true, hasModule: () => true, hasFeature: () => true, can: (perm: string) => (persona.user.permissions as string[]).includes(perm) }) }));
vi.mock('next/navigation', () => ({ usePathname: () => ruta, useRouter: () => ({ push: vi.fn(), replace: vi.fn() }) }));
vi.mock('@/features/dashboard/home/BusinessHome', () => ({ default: () => <p>Inicio del negocio</p> }));
vi.mock('@/features/platform/home/PlatformHome', () => ({ default: () => <p>Consola</p> }));
vi.mock('@/features/subscriptions/PlanSelection', () => ({ default: () => <p>Selecciona un plan</p> }));
vi.mock('@/app/components/common/AnnouncementsBar', () => ({ default: () => null }));

const { default: Home } = await import('@/features/home');
const { useMenu } = await import('@/app/components/layout/menu');
const { default: ScreenGate } = await import('@/app/components/layout/ScreenGate');

const enPrueba = { ...visita, demo: { expires_at: null, label: 'Negocio de ejemplo' } };

beforeEach(() => { ruta = '/home'; });

describe('panel de ejemplo sin plan', () => {
  it('abre el inicio y no pide elegir un plan', () => {
    persona.user = enPrueba;
    render(<Home />);
    expect(screen.getByText('Inicio del negocio')).toBeTruthy();
    expect(screen.queryByText('Selecciona un plan')).toBeNull();
  });

  it('una empresa de verdad sin plan lo sigue pidiendo', () => {
    persona.user = visita;
    render(<Home />);
    expect(screen.getByText('Selecciona un plan')).toBeTruthy();
  });

  it('muestra las pantallas que sí se pueden abrir', () => {
    persona.user = enPrueba;
    const menu = JSON.stringify(renderHook(() => useMenu()).result.current);
    expect(menu).toContain('/appointments');
    expect(menu).toContain('/customers');
    persona.user = visita;
    expect(JSON.stringify(renderHook(() => useMenu()).result.current)).not.toContain('/customers');
  });

  it('no manda a pedir permiso a una empresa que no existe', () => {
    persona.user = enPrueba;
    ruta = '/reports';
    render(<ScreenGate>Reportes</ScreenGate>);
    expect(screen.getByText('Esta pantalla no se abre en la prueba')).toBeTruthy();
    expect(screen.queryByText(/administra tu empresa/)).toBeNull();
  });
});
