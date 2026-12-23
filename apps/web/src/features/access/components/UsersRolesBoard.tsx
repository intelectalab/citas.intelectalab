'use client';

import { momentOf } from '@/features/sales/sales';
import Badge from '@/app/components/common/Badge';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { AlertTriangle, ArrowRightLeft, Copy, Eye, KeyRound, Pencil, ShieldCheck, SlidersHorizontal, Trash2, UserCheck, UserX, Users } from 'lucide-react';
import { DataTable, type Column, type ExportColumn, type FilterConfig, type MetricCardItem } from '@/app/components/ui/table/DataTable';
import styles from '@/app/components/ui/table/DataTable.module.css';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { ProfessionalLink, UserLink } from '@/app/components/common/PersonLink';
import { api } from '@/lib/axios';
import { apiError } from '@/features/appointments/appointments';
import FormUser, { type NewCredentials } from './FormUser';
import FormRole from './FormRole';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import Select from '@/app/components/common/Select';
import { labelClass } from '@/app/components/ui/forms/styles';
import CredentialsNote from './CredentialsNote';
import { entersPanel, initialsOf, scopeTitle, type BranchOption, type PlanUsage, type RoleOption, type RoleRow, type StaffUser } from '../access';
import type { AccesosSchemas } from '@/types/panel';

const iconButton = 'p-1.5 text-slate-500 rounded-lg transition-colors';

export default function UsersRolesBoard() {
  const router = useRouter();
  const [tab, setTab] = useState<'users' | 'roles'>('users');
  const [users, setUsers] = useState<StaffUser[] | null>(null);
  const [roles, setRoles] = useState<RoleRow[]>([]);
  const [roleOptions, setRoleOptions] = useState<RoleOption[]>([]);
  const [branches, setBranches] = useState<BranchOption[]>([]);
  const [usage, setUsage] = useState<PlanUsage | null>(null);
  const [blocked, setBlocked] = useState('');
  const [myBranch, setMyBranch] = useState<BranchOption | null>(null);
  const [can, setCan] = useState({ create: false, edit: false, delete: false });
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const [searchTerm, setSearchTerm] = useState('');
  const [filters, setFilters] = useState<Record<string, string>>({ role: '', status: '', changed: '', nobranch: '' });
  const [roleSearch, setRoleSearch] = useState('');
  const [roleFilters, setRoleFilters] = useState<Record<string, string>>({ kind: '' });

  const [userFormOpen, setUserFormOpen] = useState(false);
  const [editingUser, setEditingUser] = useState<StaffUser | null>(null);
  const [roleFormOpen, setRoleFormOpen] = useState(false);
  const [copyingRole, setCopyingRole] = useState<{ id: string; name: string } | null>(null);
  const [credentials, setCredentials] = useState<(NewCredentials & { title: string }) | null>(null);
  const [resetting, setResetting] = useState<StaffUser | null>(null);
  const [deletingRole, setDeletingRole] = useState<RoleRow | null>(null);
  const [busy, setBusy] = useState(false);
  const [moving, setMoving] = useState<{ rows: StaffUser[]; clear: () => void } | null>(null);
  const [moveTo, setMoveTo] = useState('');
  const [moveError, setMoveError] = useState('');

  const moveBranch = async () => {
    if (!moving || !moveTo) return;
    try {
      setBusy(true);
      setMoveError('');
      const res = await api.post<AccesosSchemas['BranchMove']>('/access/users/move-branch', { user_ids: moving.rows.map((u) => u.id), branch_id: moveTo });
      moving.clear();
      setMoving(null);
      setNotice(res.data.message);
      load();
    } catch (err) {
      setMoveError(apiError(err, 'No se pudo cambiar la sede.'));
    } finally {
      setBusy(false);
    }
  };

  const load = useCallback(() => {
    api.get<AccesosSchemas['AccessUsers']>('/access/users')
      .then((res) => {
        setUsers(res.data.users);
        setRoleOptions(res.data.roles);
        setBranches(res.data.branches);
        setUsage(res.data.usage);
        setBlocked(res.data.blocked ?? '');
        setMyBranch(res.data.my_branch ?? null);
        setCan((current) => ({ ...current, create: res.data.can.create, edit: res.data.can.edit }));
        setError('');
      })
      .catch((err) => { setUsers([]); setError(apiError(err, 'No se pudieron cargar los usuarios.')); });

    api.get<AccesosSchemas['AccessRoles']>('/access/roles')
      .then((res) => { setRoles(res.data.roles); setCan((current) => ({ ...current, delete: res.data.can.delete })); })
      .catch(() => setRoles([]));
  }, []);

  useEffect(() => { load(); }, [load]);

  const all = users ?? [];
  const term = searchTerm.trim().toLowerCase();
  const changedOf = (user: StaffUser) => (user.granted ?? 0) + (user.revoked ?? 0);
  const lacksBranch = (user: StaffUser) => user.role?.scope === 'branch' && !user.branch;

  const userRows = all.filter((user) =>
    (!filters.role || user.role?.id === filters.role) &&
    (!filters.status || (filters.status === 'active' ? entersPanel(user) : !entersPanel(user))) &&
    (!filters.changed || changedOf(user) > 0) &&
    (!filters.nobranch || lacksBranch(user)) &&
    (!term || `${user.name} ${user.email}`.toLowerCase().includes(term)),
  );

  const roleTerm = roleSearch.trim().toLowerCase();
  const roleRows = roles.filter((role) =>
    (!roleFilters.kind || (roleFilters.kind === 'system' ? role.is_system : !role.is_system)) &&
    (!roleTerm || `${role.name} ${role.description ?? ''}`.toLowerCase().includes(roleTerm)),
  );

  const setFilter = (id: string, value: string) => setFilters((current) => ({ ...current, [id]: value }));
  const toggleFilter = (id: string, value: string) => setFilters((current) => ({ ...current, [id]: current[id] === value ? '' : value }));

  const openUser = (user: StaffUser | null) => { setError(''); setNotice(''); setEditingUser(user); setUserFormOpen(true); };

  const onUserSaved = (created?: NewCredentials) => {
    load();
    if (created) setCredentials({ ...created, title: 'Usuario creado' });
    else setNotice('Los cambios se guardaron.');
  };

  const resetPassword = async () => {
    if (!resetting) return;

    try {
      setBusy(true);
      setError('');
      const res = await api.post<AccesosSchemas['TemporaryPassword']>(`/access/users/${resetting.id}/password`);
      setCredentials({ email: res.data.email, password: res.data.temporary_password, title: `Contraseña nueva para ${resetting.name}` });
    } catch (err) {
      setError(apiError(err, 'No se pudo cambiar la contraseña.'));
    } finally {
      setBusy(false);
      setResetting(null);
    }
  };

  const removeRole = async () => {
    if (!deletingRole) return;

    try {
      setBusy(true);
      setError('');
      await api.delete(`/access/roles/${deletingRole.id}`);
      setNotice(`El rol ${deletingRole.name} se eliminó.`);
      load();
    } catch (err) {
      setError(apiError(err, 'No se pudo eliminar el rol.'));
    } finally {
      setBusy(false);
      setDeletingRole(null);
    }
  };

  const tabs = [
    { id: 'users', label: 'Usuarios', count: all.length },
    { id: 'roles', label: 'Roles', count: roles.length },
  ];

  const limitReached = Boolean(blocked);

  const userCards: MetricCardItem[] = [
    ...(usage && usage.limit !== null ? [{
      title: `Cuentas de ${usage.limit} del plan, sin el dueño${limitReached ? ': tope alcanzado' : ''}`,
      value: usage.used,
      icon: <Users size={18} />,
      iconColorClass: limitReached ? 'text-amber-500' : 'text-slate-500',
      borderColorClass: limitReached ? 'border-amber-300' : 'hover:border-slate-300',
    }] : []),
    {
      title: 'Activos',
      value: all.filter(entersPanel).length,
      icon: <UserCheck size={18} />,
      iconColorClass: 'text-emerald-500',
      borderColorClass: filters.status === 'active' ? 'border-emerald-500 ring-2 ring-emerald-500/20' : 'hover:border-emerald-300',
      onClick: () => toggleFilter('status', 'active'),
    },
    {
      title: 'Con permisos cambiados',
      value: all.filter((u) => changedOf(u) > 0).length,
      icon: <SlidersHorizontal size={18} />,
      iconColorClass: 'text-brand-accent',
      borderColorClass: filters.changed ? 'border-brand-accent ring-2 ring-brand-accent/20' : 'hover:border-slate-300',
      onClick: () => toggleFilter('changed', '1'),
    },
    ...(all.some(lacksBranch) ? [{
      title: 'Falta su sede',
      value: all.filter(lacksBranch).length,
      icon: <AlertTriangle size={18} />,
      iconColorClass: 'text-amber-500',
      borderColorClass: filters.nobranch ? 'border-amber-500 ring-2 ring-amber-500/20' : 'border-amber-300',
      onClick: () => toggleFilter('nobranch', '1'),
    }] : []),
    {
      title: 'Desactivados',
      value: all.filter((u) => !entersPanel(u)).length,
      icon: <UserX size={18} />,
      iconColorClass: 'text-rose-500',
      borderColorClass: filters.status === 'inactive' ? 'border-rose-500 ring-2 ring-rose-500/20' : 'hover:border-rose-300',
      onClick: () => toggleFilter('status', 'inactive'),
    },
  ];

  const userFilters: FilterConfig[] = [
    { id: 'role', label: 'Rol', type: 'select', options: roleOptions.map((role) => ({ label: role.name, value: role.id })) },
    { id: 'status', label: 'Estado', type: 'select', options: [{ label: 'Activo', value: 'active' }, { label: 'Desactivado', value: 'inactive' }] },
  ];

  const userExportColumns: ExportColumn<StaffUser>[] = [
    { header: 'Nombre', value: (u) => u.name },
    { header: 'Correo', value: (u) => u.email },
    { header: 'Teléfono', value: (u) => u.phone },
    { header: 'Rol', value: (u) => u.role?.name ?? 'Sin rol' },
    { header: 'Dueño', value: (u) => (u.is_owner ? 'Sí' : 'No') },
    { header: 'Atiende citas', value: (u) => (u.professional_id ? 'Sí' : 'No') },
    { header: 'Permisos agregados', type: 'number', value: (u) => u.granted ?? 0 },
    { header: 'Permisos quitados', type: 'number', value: (u) => u.revoked ?? 0 },
    { header: 'Sede', value: (u) => (lacksBranch(u) ? 'Falta su sede' : u.branch?.name ?? 'Sin sede fija') },
    { header: 'Estado', value: (u) => (entersPanel(u) ? 'Activo' : 'Desactivado') },
    { header: 'Último ingreso', type: 'datetime', value: (u) => u.last_login_at },
    { header: 'Registrado', type: 'date', value: (u) => u.created_at },
  ];

  const userColumns: Column<StaffUser>[] = [
    {
      header: 'Persona',
      cell: (user) => (
        <div key={`name-${user.id}`} className={styles.customerCell}>
          <div className={styles.avatar}>{initialsOf(user.name)}</div>
          <div>
            <span className="flex items-center gap-1.5 flex-wrap">
              <UserLink id={user.id} className={styles.customerName}>{user.name}</UserLink>
              {user.is_owner && <span className="px-1.5 py-0.5 text-[10px] font-bold rounded-md bg-brand-soft/25 text-brand-ink">Dueño</span>}
              {user.is_self && <span className="px-1.5 py-0.5 text-[10px] font-bold rounded-md bg-slate-100 text-slate-600">Tú</span>}
            </span>
            <span className="block text-xs text-slate-500 font-mono">{user.email}</span>
          </div>
        </div>
      ),
    },
    {
      header: 'Rol',
      cell: (user) => (
        <div key={`role-${user.id}`}>
          <span className="block text-sm font-semibold text-slate-800">{user.role?.name ?? 'Sin rol'}</span>
          {changedOf(user) > 0 ? (
            <span className="block text-xs text-slate-500" data-changed={user.email}>
              {[user.granted ? `${user.granted} agregado${user.granted === 1 ? '' : 's'}` : '', user.revoked ? `${user.revoked} quitado${user.revoked === 1 ? '' : 's'}` : ''].filter(Boolean).join(' · ')}
            </span>
          ) : user.professional_id ? (
            <ProfessionalLink id={user.professional_id} className="block text-xs text-slate-500">Atiende citas</ProfessionalLink>
          ) : null}
        </div>
      ),
    },
    {
      header: 'Sede',
      cell: (user) => lacksBranch(user)
        ? <span key={`branch-${user.id}`} data-lacks-branch={user.email} title="Su rol trabaja solo con su sede: asígnasela con el lápiz para que vea su agenda, su caja y sus ventas." className="px-2.5 py-1 text-xs rounded-full font-semibold bg-amber-50 text-amber-700 whitespace-nowrap">Falta su sede</span>
        : <span key={`branch-${user.id}`} className="text-sm text-slate-700">{user.branch?.name ?? <span className="text-slate-500">Sin sede fija</span>}</span>,
    },
    {
      header: 'Estado',
      cell: (user) => (
        <div key={`status-${user.id}`}>
          <Badge data-status={user.status} tone={entersPanel(user) ? 'bg-emerald-50 text-emerald-600' : 'bg-rose-50 text-rose-600'}>
            {entersPanel(user) ? 'Activo' : 'Desactivado'}
          </Badge>
          {user.professional_inactive && user.status === 'active' && <span data-professional-inactive className="block mt-1 text-[11px] text-slate-500">Su registro para atender está desactivado</span>}
          <span className="block mt-1 text-[11px] text-slate-500" data-last-login>{user.last_login_at ? `Entró ${momentOf(user.last_login_at)}` : 'Todavía no entra'}</span>
          {(user.security?.mfa_active || user.security?.locked_minutes) && (
            <span className="flex flex-wrap gap-1 mt-1">
              {user.security?.mfa_active && <span data-user-2fa className="px-1.5 py-0.5 text-[10px] rounded font-bold bg-emerald-50 text-emerald-700">Código al entrar</span>}
              {user.security?.locked_minutes && <span data-user-locked className="px-1.5 py-0.5 text-[10px] rounded font-bold bg-rose-50 text-rose-700">Bloqueada</span>}
            </span>
          )}
        </div>
      ),
    },
    {
      header: 'Acciones',
      cell: (user) => (
        <div key={`actions-${user.id}`} className="flex items-center gap-1">
          <Link href={`/users/${user.id}`} data-open={user.email} title={`Ver a qué puede acceder ${user.name}`} className={`${iconButton} hover:text-indigo-600 hover:bg-indigo-50`}>
            <Eye size={16} />
          </Link>
          {can.edit && (
            <button data-edit={user.email} title={`Editar a ${user.name}`} onClick={() => openUser(user)} className={`${iconButton} hover:text-blue-600 hover:bg-blue-50`}>
              <Pencil size={16} />
            </button>
          )}
          {can.edit && !user.is_owner && !user.is_self && (
            <button data-reset={user.email} title={`Darle una contraseña nueva a ${user.name}`} onClick={() => { setError(''); setNotice(''); setResetting(user); }} className={`${iconButton} hover:text-amber-600 hover:bg-amber-50`}>
              <KeyRound size={16} />
            </button>
          )}
        </div>
      ),
    },
  ];

  const roleExportColumns: ExportColumn<RoleRow>[] = [
    { header: 'Rol', value: (r) => r.name },
    { header: 'Descripción', value: (r) => r.description ?? '' },
    { header: 'Personas', type: 'number', value: (r) => r.users },
    { header: 'Qué puede', value: (r) => (r.locked ? 'Todo' : `${r.permissions} de ${r.total}`) },
    { header: 'Qué ve', value: (r) => scopeTitle(r.scope) },
    { header: 'Tipo', value: (r) => (r.is_system ? 'De fábrica' : 'Propio') },
    { header: 'Registrado', type: 'date', value: (r) => r.created_at },
  ];

  const roleColumns: Column<RoleRow>[] = [
    {
      header: 'Rol',
      cell: (role) => (
        <div key={`role-${role.id}`} className="flex items-center gap-3">
          <span className="p-2 rounded-lg shrink-0 bg-brand-soft/20 text-brand-ink"><ShieldCheck size={16} /></span>
          <div>
            <Link href={`/users/roles/${role.id}`} data-role-link={role.slug} className={`${styles.customerName} hover:text-brand-accent hover:underline underline-offset-2`}>{role.name}</Link>
            <span className="block text-xs text-slate-500">{role.description || 'Sin descripción'}</span>
          </div>
        </div>
      ),
    },
    {
      header: 'Personas',
      cell: (role) => <span key={`users-${role.id}`} className="text-sm text-slate-700 tabular-nums">{role.users}</span>,
    },
    {
      header: 'Qué puede',
      cell: (role) => (
        <div key={`perms-${role.id}`} className="min-w-32">
          <span className="block text-sm font-semibold text-slate-800 tabular-nums">{role.locked ? 'Todo' : `${role.permissions} de ${role.total}`}</span>
          <span className="block h-1.5 mt-1 rounded-full bg-slate-100 overflow-hidden">
            <span className="block h-full rounded-full bg-brand-accent" style={{ width: `${role.total ? Math.round((role.permissions / role.total) * 100) : 0}%` }} />
          </span>
        </div>
      ),
    },
    {
      header: 'Qué ve',
      cell: (role) => <span key={`scope-${role.id}`} data-role-scope={role.scope} className="text-sm text-slate-700 whitespace-nowrap">{scopeTitle(role.scope)}</span>,
    },
    {
      header: 'Tipo',
      cell: (role) => (
        <Badge key={`kind-${role.id}`} tone={role.is_system ? 'bg-slate-100 text-slate-600' : 'bg-sky-50 text-sky-700'} nowrap>
          {role.is_system ? 'De fábrica' : 'Propio'}
        </Badge>
      ),
    },
    {
      header: 'Acciones',
      cell: (role) => (
        <div key={`actions-${role.id}`} className="flex items-center gap-1">
          <Link href={`/users/roles/${role.id}`} title={`Ver los permisos de ${role.name}`} className={`${iconButton} hover:text-indigo-600 hover:bg-indigo-50`}>
            <Eye size={16} />
          </Link>
          {can.create && (
            <button data-copy-role={role.name} title={`Copiar ${role.name} para crear un rol propio`} onClick={() => { setError(''); setNotice(''); setCopyingRole({ id: role.id, name: role.name }); }} className={`${iconButton} hover:text-brand-accent hover:bg-slate-50`}>
              <Copy size={16} />
            </button>
          )}
          {can.delete && !role.is_system && (
            <button data-delete-role={role.name} title={`Eliminar ${role.name}`} onClick={() => { setError(''); setNotice(''); setDeletingRole(role); }} className={`${iconButton} hover:text-red-600 hover:bg-red-50`}>
              <Trash2 size={16} />
            </button>
          )}
        </div>
      ),
    },
  ];

  const roleCards: MetricCardItem[] = [
    {
      title: 'Roles',
      value: roles.length,
      icon: <ShieldCheck size={18} />,
      iconColorClass: 'text-brand-accent',
      borderColorClass: !roleFilters.kind ? 'border-brand-accent ring-2 ring-brand-accent/20' : 'hover:border-slate-300',
      onClick: () => setRoleFilters({ kind: '' }),
    },
    {
      title: 'De fábrica',
      value: roles.filter((r) => r.is_system).length,
      icon: <ShieldCheck size={18} />,
      iconColorClass: 'text-slate-500',
      borderColorClass: roleFilters.kind === 'system' ? 'border-slate-500 ring-2 ring-slate-500/20' : 'hover:border-slate-300',
      onClick: () => setRoleFilters((current) => ({ kind: current.kind === 'system' ? '' : 'system' })),
    },
    {
      title: 'Propios de tu empresa',
      value: roles.filter((r) => !r.is_system).length,
      icon: <ShieldCheck size={18} />,
      iconColorClass: 'text-sky-600',
      borderColorClass: roleFilters.kind === 'custom' ? 'border-sky-500 ring-2 ring-sky-500/20' : 'hover:border-sky-300',
      onClick: () => setRoleFilters((current) => ({ kind: current.kind === 'custom' ? '' : 'custom' })),
    },
  ];

  return (
    <div className="space-y-6 mb-8">
      <ErrorAlert message={error} />
      <SuccessAlert message={notice} />

      {tab === 'users' ? (
        <DataTable<StaffUser>
          title="Usuarios y roles"
          primaryActionLabel="Nuevo usuario"
          onPrimaryAction={can.create ? () => { if (!limitReached) openUser(null); } : undefined}
          primaryActionBlocked={can.create && limitReached ? blocked : undefined}
          tabs={tabs}
          activeTab={tab}
          onTabChange={(id) => setTab(id as 'users' | 'roles')}
          searchTerm={searchTerm}
          onSearchChange={setSearchTerm}
          filterConfigs={userFilters}
          filterValues={filters}
          onFilterChange={setFilter}
          extraFilterCount={(filters.changed ? 1 : 0) + (filters.nobranch ? 1 : 0)}
          onClearFilters={() => setFilters((current) => ({ ...current, changed: '', nobranch: '' }))}
          dateFilters={[{ id: 'created_at', label: 'Fecha de registro', value: (u) => u.created_at }]}
          sortOptions={[
            { id: 'name', label: 'Nombre', value: (u) => u.name },
            { id: 'role', label: 'Rol', value: (u) => u.role?.name },
            { id: 'branch', label: 'Sede', value: (u) => u.branch?.name },
            { id: 'changed', label: 'Permisos cambiados', type: 'number', value: (u) => changedOf(u) },
            { id: 'last_login', label: 'Último ingreso', type: 'date', value: (u) => u.last_login_at },
            { id: 'created_at', label: 'Fecha de registro', type: 'date', value: (u) => u.created_at },
          ]}
          columns={userColumns}
          selectionActions={can.edit && !myBranch && branches.length > 1 ? (selected, clear) => (
            <button
              type="button"
              data-bulk-move-branch
              onClick={() => { setMoveTo(''); setMoveError(''); setMoving({ rows: selected, clear }); }}
              className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold rounded-lg border border-slate-200 text-slate-700 hover:bg-slate-50 transition-colors"
            >
              <ArrowRightLeft size={14} /> Pasar a otra sede
            </button>
          ) : undefined}
          exportTitle="Usuarios"
          exportScreen="users"
          exportColumns={userExportColumns}
          data={userRows}
          getItemKey={(u) => u.id}
          entityLabel={userRows.length === 1 ? 'usuario' : 'usuarios'}
          metricCards={userCards}
        />
      ) : (
        <DataTable<RoleRow>
          title="Usuarios y roles"
          primaryActionLabel="Nuevo rol"
          onPrimaryAction={can.create ? () => { setError(''); setNotice(''); setRoleFormOpen(true); } : undefined}
          tabs={tabs}
          activeTab={tab}
          onTabChange={(id) => setTab(id as 'users' | 'roles')}
          searchTerm={roleSearch}
          onSearchChange={setRoleSearch}
          filterConfigs={[{ id: 'kind', label: 'Tipo', type: 'select', options: [{ label: 'De fábrica', value: 'system' }, { label: 'Propio', value: 'custom' }] }]}
          filterValues={roleFilters}
          onFilterChange={(id, value) => setRoleFilters((current) => ({ ...current, [id]: value }))}
          sortOptions={[
            { id: 'name', label: 'Nombre', value: (r) => r.name },
            { id: 'users', label: 'Personas', type: 'number', value: (r) => r.users },
            { id: 'permissions', label: 'Cuánto puede', type: 'number', value: (r) => r.permissions },
          ]}
          columns={roleColumns}
          exportTitle="Roles"
          exportScreen="roles"
          exportColumns={roleExportColumns}
          data={roleRows}
          getItemKey={(r) => r.id}
          entityLabel={roleRows.length === 1 ? 'rol' : 'roles'}
          metricCards={roleCards}
        />
      )}

      <p className="text-sm text-slate-500 px-1">
        {tab === 'users' && myBranch && <span className="block mb-1 font-semibold text-slate-600" data-my-branch>Ves al personal de tu sede, {myBranch.name}. Lo que registres queda en esa sede.</span>}
        {tab === 'users'
          ? 'Cada persona tiene un rol, y el rol decide qué puede hacer. Toca su nombre para ver, pantalla por pantalla, a qué puede acceder, y para apagarle o encenderle algo solo a ella. Quienes atienden citas se registran desde la pantalla de profesionales.'
          : 'Toca un rol para ver lo que permite. Los de fábrica no se cambian; para ajustar uno, cópialo y cambia la copia: el cambio rige al instante para todas las personas que la tienen.'}
      </p>

      <FormUser
        isOpen={userFormOpen}
        onClose={() => setUserFormOpen(false)}
        initialData={editingUser}
        roles={roleOptions}
        branches={branches}
        onSaved={onUserSaved}
        onRolesChanged={load}
      />

      <FormDrawer
        isOpen={moving !== null}
        onClose={() => setMoving(null)}
        title="Pasar a otra sede"
        subtitle={moving ? (moving.rows.length === 1 ? moving.rows[0].name : `${moving.rows.length} personas`) : ''}
        icon={<ArrowRightLeft size={18} />}
      >
        <div className="space-y-4" data-move-branch>
          <p className="text-sm text-slate-600">{moving?.rows.map((u) => u.name).join(', ')}</p>
          <div>
            <span className={labelClass}>Nueva sede</span>
            <Select ariaLabel="Nueva sede" clearable={false} placeholder="Elige la sede" value={moveTo} onChange={(e) => setMoveTo(String(e.target.value))} options={branches.map((b) => ({ value: b.id, label: b.name }))} />
          </div>
          <p className="text-xs text-slate-500">Desde ahora verán la agenda, la caja y las ventas de esa sede. Si alguien tiene una caja abierta, primero debe cerrar su turno.</p>
          <ErrorAlert message={moveError} />
          <button type="button" data-move-branch-go disabled={busy || !moveTo} onClick={moveBranch} className="w-full px-4 py-2.5 bg-brand text-white text-sm font-bold rounded-xl hover:bg-brand-hover disabled:opacity-50">
            Cambiar la sede
          </button>
        </div>
      </FormDrawer>

      <FormRole
        isOpen={roleFormOpen}
        onClose={() => setRoleFormOpen(false)}
        initialData={null}
        roles={roleOptions}
        onSaved={(id) => router.push(`/users/roles/${id}`)}
      />

      <FormRole
        isOpen={copyingRole !== null}
        onClose={() => setCopyingRole(null)}
        initialData={null}
        roles={roleOptions}
        copyFrom={copyingRole}
        onSaved={(id) => router.push(`/users/roles/${id}`)}
      />

      <AppModal
        isOpen={credentials !== null}
        type="alert"
        title={credentials?.title ?? ''}
        message={credentials ? <CredentialsNote email={credentials.email} password={credentials.password} invited={credentials.invited} /> : ''}
        confirmText="Entendido"
        maxWidth="max-w-xl"
        onConfirm={() => setCredentials(null)}
        onClose={() => setCredentials(null)}
      />

      <AppModal
        isOpen={resetting !== null}
        type="confirm"
        title={`¿Darle una contraseña nueva a ${resetting?.name ?? ''}?`}
        message="Su contraseña actual deja de servir y se cierra su sesión. Verás la contraseña nueva una sola vez, para entregársela."
        confirmText="Sí, cambiarla"
        cancelText="Cancelar"
        isLoading={busy}
        onConfirm={resetPassword}
        onClose={() => setResetting(null)}
      />

      <AppModal
        isOpen={deletingRole !== null}
        type="confirm"
        variant="danger"
        title={`¿Eliminar el rol ${deletingRole?.name ?? ''}?`}
        message="Solo se elimina si nadie lo tiene. Si alguien lo usa, primero cámbiale el rol."
        confirmText="Sí, eliminar"
        cancelText="Cancelar"
        isLoading={busy}
        onConfirm={removeRole}
        onClose={() => setDeletingRole(null)}
      />
    </div>
  );
}
