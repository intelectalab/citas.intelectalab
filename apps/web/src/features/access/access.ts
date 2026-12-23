import type { AccesosSchemas } from '@/types/panel';
export type Scope = AccesosSchemas['Scope'];

export type RoleOption = AccesosSchemas['RoleOption'];

export type RoleRow = AccesosSchemas['RoleRow'];

export type BranchOption = AccesosSchemas['BranchOption'];

export type StaffUser = AccesosSchemas['StaffUser'];

export const entersPanel = (user: Pick<StaffUser, 'status' | 'professional_inactive'>) => user.status === 'active' && !user.professional_inactive;

export type AccountSecurityInfo = AccesosSchemas['AccountSecurityInfo'];

export type GridAction = AccesosSchemas['GridAction'];

export type GridModule = AccesosSchemas['GridModule'];

export type AdminOnlyScreen = AccesosSchemas['AdminOnlyScreen'];

export const titleOf = (module: GridModule) => ((module.screens ?? []).length > 0 ? (module.screens ?? []).join(' y ') : module.label);

export type AccessChange = AccesosSchemas['AccessChange'];

export const entersModule = (module: GridModule) => {
  const view = module.actions.find((a) => a.action === 'view');
  return view ? view.on || module.actions.some((a) => a.action === 'own' && a.on) : module.actions.some((a) => a.on && !a.special);
};

export const levelOf = (module: GridModule): string => {
  const regular = module.actions.filter((a) => !a.special && a.action !== 'view');
  const on = regular.filter((a) => a.on);
  if (regular.length === 0) return '';
  if (on.length === 0) return 'solo mira';
  if (on.length === regular.length) return 'todo';
  return on.map((a) => (a.short ?? a.label).toLowerCase()).join(', ');
};

export const specialsOf = (grid: GridModule[]) => grid.flatMap((m) => m.actions.filter((a) => a.special).map((a) => ({ module: m, action: a })));

export type PlanUsage = AccesosSchemas['PlanUsage'];

export const ACTION_ORDER = ['view', 'create', 'edit', 'delete'];
export const ACTION_LABELS: Record<string, string> = { view: 'Ver', create: 'Crear', edit: 'Editar', delete: 'Eliminar' };

export const SCOPE_OPTIONS: { id: Scope; title: string; hint: string }[] = [
  { id: 'tenant', title: 'Toda la empresa', hint: 'Ve y trabaja con todas las sedes.' },
  { id: 'branch', title: 'Solo su sede', hint: 'La agenda, las citas, la caja, las ventas, las salas y el equipo de la sede de cada persona. Clientes, servicios y cupones siguen siendo de toda la empresa.' },
  { id: 'own', title: 'Solo lo suyo', hint: 'Sus propias citas, fichas y controles. Es para quien atiende.' },
];

export const scopeTitle = (scope?: Scope) => SCOPE_OPTIONS.find((o) => o.id === scope)?.title ?? 'Toda la empresa';

export const NO_BRANCH_NOTE = 'Trabaja solo con su sede, pero no tiene una asignada: no verá agenda, caja ni ventas hasta que se la asignes.';

export const initialsOf = (name: string) =>
  name.split(/\s+/).filter(Boolean).slice(0, 2).map((part) => part[0]).join('').toUpperCase();

export const countOn = (grid: GridModule[]) => grid.reduce((sum, m) => sum + m.actions.filter((a) => a.on).length, 0);
export const countAll = (grid: GridModule[]) => grid.reduce((sum, m) => sum + m.actions.length, 0);
export const countOverride = (grid: GridModule[], value: boolean) =>
  grid.reduce((sum, m) => sum + m.actions.filter((a) => a.override === value).length, 0);
