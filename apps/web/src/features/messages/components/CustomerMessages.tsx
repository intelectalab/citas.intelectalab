'use client';

import Badge from '@/app/components/common/Badge';
import { LoadError } from '@/app/components/common/Alert';
import SectionTitle from '@/app/components/common/SectionTitle';
import { useCallback, useEffect, useState } from 'react';
import { Mail, PhoneCall, Plus } from 'lucide-react';
import CallLogDrawer from './CallLogDrawer';
import { api } from '@/lib/axios';
import Switch from '@/app/components/common/Switch';
import { PagedList } from '@/app/components/common/Pager';
import { apiError } from '@/features/appointments/appointments';
import { momentOf } from '@/features/sales/sales';
import type { PickedCustomer } from '@/features/customers/components/CustomerPicker';
import ComposePanel from './ComposePanel';
import { MessageDetail } from './MessagesBoard';
import { MESSAGE_BADGES, type Consents, type Message, type MessagesBoard } from '../messages';

const card = 'bg-white rounded-2xl border border-slate-200/80 shadow-xs';

interface CustomerMessagesProps {
  customer: PickedCustomer & { email?: string | null };
  consents: Consents | null;
  canView: boolean;
  canEditConsents: boolean;
  onConsentsChanged?: () => void;
}

export default function CustomerMessages({ customer, consents: initial, canView, canEditConsents, onConsentsChanged }: CustomerMessagesProps) {
  const [board, setBoard] = useState<MessagesBoard | null>(null);
  const [consents, setConsents] = useState<Consents | null>(initial);
  const [loadError, setLoadError] = useState('');
  const [composing, setComposing] = useState(false);
  const [calling, setCalling] = useState(false);
  const [editing, setEditing] = useState<Message | null>(null);
  const [detail, setDetail] = useState<Message | null>(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const load = useCallback(() => {
    if (!canView) return;
    api.get<MessagesBoard>('/messages', { params: { customer_id: customer.id } })
      .then((res) => { setBoard(res.data); setLoadError(''); })
      .catch((err) => setLoadError(apiError(err, 'No se pudieron cargar los mensajes.')));
  }, [canView, customer.id]);

  useEffect(() => { load(); }, [load]);
  useEffect(() => { setConsents(initial); }, [initial]);

  const toggle = (channel: 'email' | 'whatsapp' | 'marketing', granted: boolean) => {
    setError('');
    api.put(`/customers/${customer.id}/consents`, { [channel]: granted })
      .then((res) => { setConsents(res.data.consents); onConsentsChanged?.(); })
      .catch((err) => setError(apiError(err, 'No se pudo guardar.')));
  };

  const messages = board?.messages ?? [];

  return (
    <section className={`${card} overflow-hidden flex flex-col`} data-card="messages">
      <div className="px-6 pt-5 pb-3 flex items-start justify-between gap-3">
        <div>
          <SectionTitle><Mail className="w-4 h-4 text-brand-accent" /> Mensajes</SectionTitle>
          <p className="text-xs text-slate-500 font-medium mt-1">{customer.email ? `Correo: ${customer.email}` : 'No tiene correo registrado: agrégalo en su ficha para escribirle.'}</p>
        </div>
        {board?.can.create && (
          <div className="flex flex-wrap justify-end gap-1.5 shrink-0">
            <button type="button" data-action="log-call" onClick={() => { setCalling(true); setNotice(''); }} className="flex items-center gap-1.5 px-3 py-2 text-xs font-bold text-brand-ink bg-white border border-slate-200 rounded-lg hover:bg-slate-50">
              <PhoneCall size={14} className="text-brand-accent" /> Registrar llamada
            </button>
            <button type="button" data-action="new-message" onClick={() => { setEditing(null); setComposing(true); setNotice(''); }} className="flex items-center gap-1.5 px-3 py-2 text-xs font-bold bg-brand text-white rounded-lg hover:bg-brand-hover">
              <Plus size={14} /> Nuevo mensaje
            </button>
          </div>
        )}
      </div>

      {consents && (
        <div className="mx-6 mb-3 rounded-xl border border-slate-200 divide-y divide-slate-100" data-consents>
          {([['email', 'Acepta recibir promociones por correo'], ['marketing', 'Acepta recibir promociones por WhatsApp'], ['whatsapp', 'Acepta los avisos de sus citas por WhatsApp']] as ['email' | 'marketing' | 'whatsapp', string][]).map(([channel, label]) => (
            <div key={channel} className="flex items-center justify-between gap-3 px-4 py-2.5">
              <div className="min-w-0">
                <span className="block text-sm text-slate-700">{label}</span>
                {consents[channel].at && <span className="block text-[11px] text-slate-500">{consents[channel].granted ? 'Aceptó' : 'Lo retiró'} {momentOf(consents[channel].at!)}{consents[channel].source === 'portal' ? ' desde el portal' : ''}</span>}
              </div>
              <Switch checked={consents[channel].granted} onChange={(on) => toggle(channel, on)} label={label} disabled={!canEditConsents} />
            </div>
          ))}
          <p className="px-4 py-2 text-[11px] text-slate-500">Las promociones solo salen con su permiso. Marca uno solo si la persona lo autorizó; puede retirarlo cuando quiera.</p>
        </div>
      )}

      {error && <p role="alert" className="mx-6 mb-3 text-sm text-red-600 bg-red-50 border border-red-100 rounded-lg px-3 py-2">{error}</p>}
      {notice && <p data-notice className="mx-6 mb-3 text-sm text-emerald-700 bg-emerald-50 border border-emerald-100 rounded-lg px-3 py-2">{notice}</p>}

      {canView && (
        <div className="border-t border-slate-100 flex flex-col">
          <LoadError message={loadError} onRetry={load} className="mx-6 my-3" />
          {!board && !loadError && <p className="px-5 py-3 text-sm text-slate-500">Cargando…</p>}
          {board && <PagedList
            items={messages}
            empty="Aún no se le envió ningún mensaje."
            renderRow={(m) => (
              <li key={m.id}>
                <button type="button" data-customer-message={m.id} onClick={() => setDetail(m)} className="w-full flex items-center gap-3 px-6 py-2.5 text-left hover:bg-slate-50 transition-colors">
                  <div className="flex-1 min-w-0">
                    <span className="block text-sm font-semibold text-slate-800 truncate">{m.subject}</span>
                    <span className="block text-xs text-slate-500">{m.channel === 'call' ? 'Llamada' : m.channel === 'whatsapp' ? `WhatsApp · ${m.kind_label}` : m.kind_label} · {momentOf(m.status === 'scheduled' && m.scheduled_at ? m.scheduled_at : m.sent_at ?? m.created_at)}</span>
                  </div>
                  {m.channel !== 'call' && <Badge tone={MESSAGE_BADGES[m.status]} nowrap>{m.status_label}</Badge>}
                </button>
              </li>
            )}
          />}
        </div>
      )}

      <MessageDetail message={detail} can={board?.can ?? null} onClose={() => setDetail(null)} onChanged={(m, text) => { setDetail(m); setNotice(text); load(); }} onEdit={(m) => { setDetail(null); setEditing(m); setComposing(true); }} />

      <CallLogDrawer isOpen={calling} customer={customer} onClose={() => setCalling(false)} onSaved={() => { setNotice('Llamada registrada.'); load(); }} />

      <ComposePanel
        isOpen={composing}
        onClose={() => { setComposing(false); setEditing(null); }}
        customer={editing ? null : customer}
        editing={editing}
        emailState={board?.email.state}
        onSaved={(m, text) => { setNotice(text); load(); }}
      />
    </section>
  );
}
