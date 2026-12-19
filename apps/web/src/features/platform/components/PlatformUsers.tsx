'use client';

import { useCallback, useEffect, useState } from 'react';
import { Ban, KeyRound, Loader2, Mail, Pencil, Send, UserCog } from 'lucide-react';
import { api } from '@/lib/axios';
import Badge from '@/app/components/common/Badge';
import Select from '@/app/components/common/Select';
import Switch from '@/app/components/common/Switch';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { DataTable, type Column } from '@/app/components/ui/table/DataTable';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { apiError } from '@/features/appointments/appointments';
import CredentialsNote from '@/features/access/components/CredentialsNote';
import type { UsuariosPlataformaSchemas } from '@/types/panel';

type PlatformUser = UsuariosPlataformaSchemas['PlatformUser'];
type Payload = UsuariosPlataformaSchemas['PlatformUserList'];
type Role = UsuariosPlataformaSchemas['PlatformRole'];
type Invitation = UsuariosPlataformaSchemas['PlatformInvitation'];

const TABS = [
  { id: 'active', label: 'Activas' },
  { id: 'inactive', label: 'Desactivadas' },
  { id: 'invitations', label: 'Invitaciones' },
];

const INVITE_STATE: Record<Invitation['state'], { label: string; tone: string }> = {
  pending: { label: 'Pendiente', tone: 'bg-amber-50 text-amber-700' },
  expired: { label: 'Vencida', tone: 'bg-rose-50 text-rose-700' },
  cancelled: { label: 'Anulada', tone: 'bg-slate-100 text-slate-600' },
  accepted: { label: 'Aceptada', tone: 'bg-emerald-50 text-emerald-700' },
};

const ROLE_TONE: Record<Role, string> = {
  saas_admin: 'bg-brand-accent/15 text-brand-ink',
  saas_support: 'bg-sky-50 text-sky-700',
};

const EMPTY = { first_name: '', last_name: '', email: '', role: 'saas_support' as Role, active: true, send_invite: true };

const when = (iso: string) => new Date(iso).toLocaleString('es-PE', { timeZone: 'America/Lima', day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
const lastLogin = (iso: string | null) => (iso ? when(iso) : 'Nunca');
const day = (iso: string) => new Date(iso).toLocaleDateString('es-PE', { timeZone: 'America/Lima', day: 'numeric', month: 'short' });

export default function PlatformUsers() {
  const [data, setData] = useState<Payload | null>(null);
  const [tab, setTab] = useState('active');
  const [search, setSearch] = useState('');
  const [editing, setEditing] = useState<PlatformUser | null>(null);
  const [open, setOpen] = useState(false);
  const [form, setForm] = useState(EMPTY);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [formError, setFormError] = useState('');
  const [notice, setNotice] = useState('');
  const [resetting, setResetting] = useState<PlatformUser | null>(null);
  const [cancelling, setCancelling] = useState<Invitation | null>(null);
  const [credentials, setCredentials] = useState<{ email: string; password: string; title: string } | null>(null);

  const load = useCallback(() => {
    api.get<Payload>('/admin/platform-users').then((res) => { setData(res.data); setError(''); }).catch((err) => setError(apiError(err, 'No se pudieron cargar las cuentas de la plataforma.')));
  }, []);

  useEffect(() => { load(); }, [load]);

  const startNew = () => {
    setEditing(null);
    setForm({ ...EMPTY, send_invite: Boolean(data?.mail_ready) });
    setFormError('');
    setOpen(true);
  };

  const startEdit = (u: PlatformUser) => {
    setEditing(u);
    setForm({ first_name: u.first_name, last_name: u.last_name, email: u.email, role: u.role, active: u.status === 'active', send_invite: false });
    setFormError('');
    setOpen(true);
  };

  const save = async () => {
    try {
      setBusy(true);
      setFormError('');
      const base = { first_name: form.first_name, last_name: form.last_name, email: form.email, role: form.role };
      if (editing) {
        await api.put<UsuariosPlataformaSchemas['PlatformUserSaved']>(`/admin/platform-users/${editing.id}`, { ...base, status: form.active ? 'active' : 'inactive' });
        setNotice('Cuenta guardada.');
      } else {
        const res = await api.post<UsuariosPlataformaSchemas['PlatformUserCreated']>('/admin/platform-users', { ...base, send_invite: form.send_invite });
        if (res.data.temporary_password) setCredentials({ email: res.data.user.email, password: res.data.temporary_password, title: 'Cuenta creada' });
        setNotice(res.data.message);
      }
      setOpen(false);
      load();
    } catch (err) {
      setFormError(apiError(err, 'No se pudo guardar la cuenta.'));
    } finally {
      setBusy(false);
    }
  };

  const resetPassword = async () => {
    if (!resetting) return;
    try {
      setBusy(true);
      const res = await api.post<UsuariosPlataformaSchemas['PlatformUserPassword']>(`/admin/platform-users/${resetting.id}/password`);
      setCredentials({ email: res.data.email, password: res.data.temporary_password, title: `Contraseña nueva para ${resetting.name}` });
      setResetting(null);
      load();
    } catch (err) {
      setError(apiError(err, 'No se pudo cambiar la contraseña.'));
      setResetting(null);
    } finally {
      setBusy(false);
    }
  };

  const invite = async (id: string) => {
    try {
      const res = await api.post<UsuariosPlataformaSchemas['PlatformUserMessage']>(`/admin/platform-users/${id}/invite`);
      setNotice(res.data.message);
      setError('');
      load();
    } catch (err) {
      setError(apiError(err, 'No se pudo enviar la invitación.'));
    }
  };

  const cancelInvite = async () => {
    if (!cancelling) return;
    try {
      setBusy(true);
      const res = await api.delete<UsuariosPlataformaSchemas['PlatformUserMessage']>(`/admin/platform-users/${cancelling.user_id}/invite`);
      setNotice(res.data.message);
      setError('');
      load();
    } catch (err) {
      setError(apiError(err, 'No se pudo anular la invitación.'));
    } finally {
      setCancelling(null);
      setBusy(false);
    }
  };

  const users = data?.users ?? [];
  const term = search.trim().toLowerCase();
  const invitations = data?.invitations ?? [];
  const shownInvites = invitations.filter((i) => !term || `${i.name} ${i.email}`.toLowerCase().includes(term));
  const shown = users.filter((u) => u.status === tab).filter((u) => !term || `${u.name} ${u.email}`.toLowerCase().includes(term));

  const columns: Column<PlatformUser>[] = [
    {
      header: 'Persona',
      cell: (u) => (
        <span className="block">
          <span className="block font-semibold text-slate-800">{u.name}{u.is_me && <span className="ml-2 text-xs font-medium text-slate-500">(tú)</span>}</span>
          <span className="block text-xs text-slate-500">{u.email}</span>
        </span>
      ),
    },
    { header: 'Rol', cell: (u) => <Badge tone={ROLE_TONE[u.role]} bold>{u.role_label}</Badge> },
    { header: 'Último ingreso', cell: (u) => <span className="text-sm">{lastLogin(u.last_login_at)}{u.must_change_password && <span className="block text-xs text-amber-700">Debe crear su contraseña</span>}</span> },
    { header: 'Estado', cell: (u) => u.locked ? <Badge tone="bg-rose-50 text-rose-700" bold>Bloqueada</Badge> : u.status === 'active' && u.invite_state === 'pending' ? <span title={u.invite_expires_at ? `El enlace vence el ${day(u.invite_expires_at)}` : undefined}><Badge tone="bg-amber-50 text-amber-700" bold>Invitada</Badge></span> : u.status === 'active' && u.invite_state === 'expired' ? <Badge tone="bg-rose-50 text-rose-700" bold>Invitación vencida</Badge> : u.status === 'active' ? <Badge tone="bg-emerald-50 text-emerald-700" bold>Activa</Badge> : <Badge tone="bg-slate-100 text-slate-600" bold>Desactivada</Badge> },
    {
      header: 'Acciones',
      cell: (u) => (
        <span className="flex items-center gap-1">
          <button type="button" aria-label="Editar" title="Editar" onClick={() => startEdit(u)} className="p-2 rounded-lg text-slate-500 hover:text-brand-ink hover:bg-slate-100 cursor-pointer"><Pencil size={15} /></button>
          {!u.is_me && u.status === 'active' && (
            <button type="button" aria-label="Contraseña temporal" title="Darle una contraseña temporal" onClick={() => setResetting(u)} className="p-2 rounded-lg text-slate-500 hover:text-brand-ink hover:bg-slate-100 cursor-pointer"><KeyRound size={15} /></button>
          )}
          {!u.is_me && u.status === 'active' && data?.mail_ready && (
            <button type="button" aria-label="Enviar invitación" title="Enviarle un enlace para crear su contraseña" onClick={() => invite(u.id)} className="p-2 rounded-lg text-slate-500 hover:text-brand-ink hover:bg-slate-100 cursor-pointer"><Mail size={15} /></button>
          )}
        </span>
      ),
    },
  ];

  const inviteColumns: Column<Invitation>[] = [
    {
      header: 'Persona',
      cell: (i) => (
        <span className="block">
          <span className="block font-semibold text-slate-800">{i.name}</span>
          <span className="block text-xs text-slate-500">{i.email}</span>
        </span>
      ),
    },
    { header: 'Rol', cell: (i) => <Badge tone={ROLE_TONE[i.role]} bold>{i.role_label}</Badge> },
    { header: 'Enviada', cell: (i) => <span className="text-sm">{when(i.sent_at)}{i.sent_by && <span className="block text-xs text-slate-500">por {i.sent_by}</span>}</span> },
    {
      header: 'Estado',
      cell: (i) => (
        <span className="block">
          <Badge tone={INVITE_STATE[i.state].tone} bold>{INVITE_STATE[i.state].label}</Badge>
          <span className="block mt-1 text-xs text-slate-500">
            {i.state === 'pending' ? `Vence el ${day(i.expires_at)}` : i.state === 'expired' ? `Venció el ${day(i.expires_at)}` : i.closed_at ? `${i.state === 'accepted' ? 'Creó su contraseña' : 'Anulada'} el ${day(i.closed_at)}` : ''}
          </span>
        </span>
      ),
    },
    {
      header: 'Acciones',
      cell: (i) => (
        <span className="flex items-center gap-1">
          {i.state !== 'accepted' && i.account_active && data?.mail_ready && (
            <button type="button" aria-label="Reenviar invitación" title="Mandarle un enlace nuevo; el anterior deja de servir" onClick={() => invite(i.user_id)} className="p-2 rounded-lg text-slate-500 hover:text-brand-ink hover:bg-slate-100 cursor-pointer"><Send size={15} /></button>
          )}
          {i.state === 'pending' && (
            <button type="button" aria-label="Anular invitación" title="Anular: el enlace que recibió deja de servir" onClick={() => setCancelling(i)} className="p-2 rounded-lg text-slate-500 hover:text-rose-700 hover:bg-rose-50 cursor-pointer"><Ban size={15} /></button>
          )}
        </span>
      ),
    },
  ];

  const tabs = TABS.map((t) => ({ ...t, count: t.id === 'invitations' ? invitations.length : users.filter((u) => u.status === t.id).length }));

  const valid = form.first_name.trim() && form.last_name.trim() && form.email.trim();

  return (
    <div className="space-y-5 pb-10 font-sans" data-platform-users>
      <div>
        <h1 className="flex items-center gap-2.5 text-2xl font-black text-brand-ink tracking-tight"><UserCog className="w-6 h-6 text-brand-accent" /> Usuarios de la plataforma</h1>
        <p className="text-sm text-slate-500 font-medium">Las personas que entran a esta consola. El administrador ve y cambia todo; soporte atiende a las empresas y entra a su panel, pero no toca planes, cobros ni configuración.</p>
      </div>

      <SuccessAlert message={notice} />
      <ErrorAlert message={error} />

      {tab === 'invitations' ? (
        <DataTable<Invitation>
          title="Cuentas"
          primaryActionLabel={data ? 'Nueva cuenta' : undefined}
          onPrimaryAction={data ? startNew : undefined}
          tabs={tabs}
          activeTab={tab}
          onTabChange={setTab}
          searchTerm={search}
          onSearchChange={setSearch}
          columns={inviteColumns}
          data={shownInvites}
          getItemKey={(i) => i.user_id}
          entityLabel={shownInvites.length === 1 ? 'invitación' : 'invitaciones'}
        />
      ) : (
        <DataTable<PlatformUser>
          title="Cuentas"
          primaryActionLabel={data ? 'Nueva cuenta' : undefined}
          onPrimaryAction={data ? startNew : undefined}
          tabs={tabs}
          activeTab={tab}
          onTabChange={setTab}
          searchTerm={search}
          onSearchChange={setSearch}
          columns={columns}
          data={shown}
          getItemKey={(u) => u.id}
          entityLabel={shown.length === 1 ? 'cuenta' : 'cuentas'}
        />
      )}

      <FormDrawer isOpen={open} onClose={() => setOpen(false)} title={editing ? `Editar a ${editing.name}` : 'Nueva cuenta de la plataforma'} subtitle={editing ? editing.email : 'Para alguien de tu equipo, no de una empresa'} icon={<UserCog size={18} />}>
        <div className="space-y-4" data-platform-user-form>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label className={labelClass} htmlFor="platform-user-first">Nombre</label>
              <input id="platform-user-first" maxLength={100} value={form.first_name} onChange={(e) => setForm({ ...form, first_name: e.target.value })} className={inputClass} />
            </div>
            <div>
              <label className={labelClass} htmlFor="platform-user-last">Apellido</label>
              <input id="platform-user-last" maxLength={100} value={form.last_name} onChange={(e) => setForm({ ...form, last_name: e.target.value })} className={inputClass} />
            </div>
          </div>
          <div>
            <label className={labelClass} htmlFor="platform-user-email">Correo</label>
            <input id="platform-user-email" type="email" maxLength={190} value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} className={inputClass} placeholder="nombre@tuempresa.com" />
          </div>
          <div>
            <label className={labelClass}>Rol</label>
            <Select ariaLabel="Rol" clearable={false} value={form.role} disabled={Boolean(editing?.is_me)} onChange={(e) => setForm({ ...form, role: String(e.target.value) as Role })} options={data?.roles ?? []} />
            <p className="mt-1 text-xs text-slate-500">{form.role === 'saas_admin' ? 'Ve y cambia todo en la consola, incluidas estas cuentas.' : 'Atiende pedidos de ayuda, ve la salud de las empresas y entra a su panel cuando la empresa lo permite.'}</p>
          </div>
          {editing && !editing.is_me && (
            <div className="flex items-start justify-between gap-3 rounded-2xl border border-slate-200 p-4">
              <div>
                <p className="text-sm font-bold text-brand-ink">Cuenta activa</p>
                <p className="text-xs text-slate-500">Desactivada no puede entrar y se cierran sus sesiones abiertas. Puedes volver a activarla cuando quieras.</p>
              </div>
              <Switch label="Cuenta activa" checked={form.active} onChange={(value) => setForm({ ...form, active: value })} />
            </div>
          )}
          {!editing && data?.mail_ready && (
            <div className="flex items-start justify-between gap-3 rounded-2xl border border-slate-200 p-4">
              <div>
                <p className="text-sm font-bold text-brand-ink">Enviarle un enlace por correo</p>
                <p className="text-xs text-slate-500">Crea su propia contraseña con el enlace. Si lo apagas, te mostramos una contraseña temporal para que se la entregues.</p>
              </div>
              <Switch label="Enviarle un enlace por correo" checked={form.send_invite} onChange={(value) => setForm({ ...form, send_invite: value })} />
            </div>
          )}
          {!editing && !data?.mail_ready && (
            <p className="text-xs text-slate-600 bg-slate-100/80 border border-slate-200/60 p-3 rounded-xl font-medium">El correo de la plataforma no está funcionando: al crearla te mostramos una contraseña temporal para que se la entregues.</p>
          )}
          <ErrorAlert message={formError} />
          <button type="button" data-platform-user-save disabled={busy || !valid} onClick={save} className="w-full inline-flex items-center justify-center gap-2 px-4 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover disabled:opacity-50 cursor-pointer">
            {busy && <Loader2 size={16} className="animate-spin" />} {editing ? 'Guardar cambios' : 'Crear cuenta'}
          </button>
        </div>
      </FormDrawer>

      <AppModal
        isOpen={resetting !== null}
        type="confirm"
        title="¿Darle una contraseña temporal?"
        message={`${resetting?.name ?? ''} ya no podrá entrar con su contraseña actual y se cerrarán sus sesiones. Al entrar con la temporal, creará una nueva.`}
        confirmText="Dar contraseña temporal"
        cancelText="Cancelar"
        onConfirm={resetPassword}
        onClose={() => setResetting(null)}
        isLoading={busy}
      />

      <AppModal
        isOpen={cancelling !== null}
        type="confirm"
        title="¿Anular la invitación?"
        message={`El enlace que recibió ${cancelling?.name ?? ''} ya no servirá. La cuenta sigue creada: puedes reenviarle otra invitación o darle una contraseña temporal.`}
        confirmText="Anular invitación"
        cancelText="Cancelar"
        onConfirm={cancelInvite}
        onClose={() => setCancelling(null)}
        isLoading={busy}
      />

      <AppModal
        isOpen={credentials !== null}
        type="alert"
        title={credentials?.title ?? ''}
        message={credentials ? <CredentialsNote email={credentials.email} password={credentials.password} /> : ''}
        confirmText="Entendido"
        maxWidth="max-w-xl"
        onConfirm={() => setCredentials(null)}
        onClose={() => setCredentials(null)}
      />
    </div>
  );
}
