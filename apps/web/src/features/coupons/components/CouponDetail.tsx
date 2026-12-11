'use client';

import Link from 'next/link';
import { useEffect, useState } from 'react';
import { Send, TicketPercent, X } from 'lucide-react';
import FormDrawer from '@/app/components/ui/forms/FormDrawer';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import Select from '@/app/components/common/Select';
import CustomerPicker from '@/features/customers/components/CustomerPicker';
import { api } from '@/lib/axios';
import { apiError, formatDateTime } from '@/features/appointments/appointments';
import { money } from '@/features/sales/sales';
import { useAuth } from '@/hooks/useAuth';
import { useVocabulary } from '@/hooks/useVocabulary';
import type { CuponesSchemas } from '@/types/panel';

type Uses = CuponesSchemas['CouponUses'];
type Person = { id: string; name: string };

interface Props {
  couponId: string | null;
  onClose: () => void;
  onChanged: () => void;
}

const sectionTitle = 'text-[11px] font-bold text-slate-500 uppercase tracking-wider';

export default function CouponDetail({ couponId, onClose, onChanged }: Props) {
  const { can } = useAuth();
  const vocab = useVocabulary();
  const [info, setInfo] = useState<Uses | null>(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [people, setPeople] = useState<Person[]>([]);
  const [channel, setChannel] = useState<'email' | 'whatsapp'>('email');
  const [subject, setSubject] = useState('');
  const [body, setBody] = useState('');
  const [skipped, setSkipped] = useState<CuponesSchemas['CouponSendResult']['skipped']>([]);
  const [sending, setSending] = useState(false);

  const load = (id: string, resetTexts: boolean) => {
    api.get<Uses>(`/coupons/${id}/uses`)
      .then((res) => {
        setInfo(res.data);
        if (resetTexts) {
          setSubject(res.data.template.subject);
          setBody(res.data.template.body);
        }
      })
      .catch((err) => setError(apiError(err, 'No se pudo cargar el cupón.')));
  };

  useEffect(() => {
    setInfo(null);
    setError('');
    setNotice('');
    setPeople([]);
    setSkipped([]);
    setChannel('email');
    if (couponId) load(couponId, true);
  }, [couponId]);

  const coupon = info?.coupon;
  const canSend = can('coupons.edit') && coupon && (coupon.state === 'valid' || coupon.state === 'scheduled');

  const send = async () => {
    if (!couponId || people.length === 0) return;
    try {
      setSending(true);
      setError('');
      setNotice('');
      const res = await api.post<CuponesSchemas['CouponSendResult']>(`/coupons/${couponId}/send`, {
        customer_ids: people.map((p) => p.id),
        channel,
        subject: channel === 'email' ? subject : null,
        body,
      });
      setSkipped(res.data.skipped);
      if (res.data.sent > 0) {
        setNotice(res.data.sent === 1 ? 'Se envió el cupón a 1 persona.' : `Se envió el cupón a ${res.data.sent} personas.`);
        setPeople([]);
      } else {
        setError('No se envió a nadie. Mira el motivo de cada persona abajo.');
      }
      load(couponId, false);
      onChanged();
    } catch (err) {
      setError(apiError(err, 'No se pudo enviar el cupón.'));
    } finally {
      setSending(false);
    }
  };

  return (
    <FormDrawer
      isOpen={Boolean(couponId)}
      onClose={onClose}
      title={coupon ? `Cupón ${coupon.code}` : 'Cupón'}
      subtitle={coupon?.description ?? 'Quién lo usó y a quién se le envió'}
      icon={<TicketPercent size={20} />}
    >
      <div className="space-y-6 pb-4" data-coupon-detail>
        <ErrorAlert message={error} />
        <SuccessAlert message={notice} />

        {info && (
          <div className="grid grid-cols-3 gap-3" data-coupon-summary>
            <div className="rounded-xl border border-slate-200 p-3">
              <span className="block text-xs text-slate-500">Veces usado</span>
              <span className="block text-lg font-bold text-slate-800 tabular-nums">{info.uses.filter((u) => u.counts).length}</span>
            </div>
            <div className="rounded-xl border border-slate-200 p-3">
              <span className="block text-xs text-slate-500">Descontado</span>
              <span className="block text-lg font-bold text-slate-800 tabular-nums">{money(info.total_discount)}</span>
            </div>
            <div className="rounded-xl border border-slate-200 p-3">
              <span className="block text-xs text-slate-500">Enviado y usado</span>
              <span className="block text-lg font-bold text-slate-800 tabular-nums">{info.sent_and_used} de {new Set(info.sends.map((s) => s.customer?.id).filter(Boolean)).size}</span>
            </div>
          </div>
        )}

        {canSend && (
          <section className="space-y-3 p-4 bg-slate-50 border border-slate-200/80 rounded-xl" data-send-coupon>
            <span className={sectionTitle}>Enviar a {vocab.clients.toLowerCase()}</span>
            <CustomerPicker
              value={null}
              required={false}
              onChange={(picked) => {
                if (!picked || people.some((p) => p.id === picked.id)) return;
                setPeople((current) => [...current, { id: picked.id, name: `${picked.first_name} ${picked.last_name}`.trim() }]);
              }}
            />
            {people.length > 0 && (
              <div className="flex flex-wrap gap-1.5" data-recipients>
                {people.map((p) => (
                  <span key={p.id} className="inline-flex items-center gap-1 pl-2.5 pr-1 py-1 rounded-full bg-white border border-slate-200 text-xs font-semibold text-slate-700">
                    {p.name}
                    <button type="button" title={`Quitar a ${p.name}`} onClick={() => setPeople((current) => current.filter((x) => x.id !== p.id))} className="p-0.5 text-slate-500 hover:text-red-600 rounded-full">
                      <X size={12} />
                    </button>
                  </span>
                ))}
              </div>
            )}
            <Select
              label="Por dónde"
              value={channel}
              clearable={false}
              onChange={(e) => setChannel(String(e.target.value) === 'whatsapp' ? 'whatsapp' : 'email')}
              options={[{ value: 'email', label: 'Correo' }, { value: 'whatsapp', label: 'WhatsApp' }]}
            />
            {channel === 'email' && (
              <div>
                <label htmlFor="coupon-subject" className={labelClass}>Asunto</label>
                <input id="coupon-subject" maxLength={200} value={subject} onChange={(e) => setSubject(e.target.value)} className={inputClass} />
              </div>
            )}
            <div>
              <label htmlFor="coupon-body" className={labelClass}>Mensaje</label>
              <textarea id="coupon-body" rows={6} maxLength={5000} value={body} onChange={(e) => setBody(e.target.value)} className={inputClass} />
              <p className="mt-1 text-xs text-slate-500">Se cambian solos: [Nombre], [Código], [Descuento], [Vence] y [Empresa].</p>
            </div>
            <p className="text-xs text-slate-500">Solo les llega a quienes aceptaron recibir promociones por ese medio.</p>
            <div className="flex justify-end">
              <button type="button" data-send disabled={sending || people.length === 0 || !body.trim() || (channel === 'email' && !subject.trim())} onClick={send} className="inline-flex items-center gap-1.5 px-4 py-2 text-sm font-semibold text-white bg-brand hover:bg-brand-hover rounded-lg disabled:opacity-50">
                <Send size={15} /> {sending ? 'Enviando...' : people.length > 1 ? `Enviar a ${people.length}` : 'Enviar'}
              </button>
            </div>
            {skipped.length > 0 && (
              <ul className="text-xs text-slate-700 space-y-1" data-skipped>
                {skipped.map((s, i) => <li key={`${s.name}-${i}`}><strong>{s.name}:</strong> {s.reason}</li>)}
              </ul>
            )}
          </section>
        )}

        {info && (
          <section className="space-y-2" data-coupon-uses>
            <span className={sectionTitle}>Quién lo usó</span>
            {info.uses.length === 0 ? (
              <p className="text-sm text-slate-500">Nadie lo ha usado todavía.</p>
            ) : (
              <ul className="border border-slate-200 rounded-xl divide-y divide-slate-100">
                {info.uses.map((use) => (
                  <li key={use.sale_id} className="px-4 py-2.5 flex items-center gap-3">
                    <div className="flex-1 min-w-0">
                      {use.customer ? (
                        <Link href={`/customers/${use.customer.id}`} className="block text-sm font-semibold text-slate-800 hover:text-brand-accent truncate">{use.customer.name}</Link>
                      ) : <span className="block text-sm font-semibold text-slate-800">Sin {vocab.client.toLowerCase()}</span>}
                      <span className="block text-xs text-slate-500">{use.at ? formatDateTime(use.at) : ''} · {use.sale_code}{use.counts ? '' : ` · ${use.sale_status}`}</span>
                    </div>
                    <span className={`text-sm font-semibold tabular-nums ${use.counts ? 'text-slate-800' : 'text-slate-500 line-through'}`}>-{money(use.discount, use.currency)}</span>
                  </li>
                ))}
              </ul>
            )}
          </section>
        )}

        {info && info.sends.length > 0 && (
          <section className="space-y-2" data-coupon-sends>
            <span className={sectionTitle}>A quién se le envió</span>
            <ul className="border border-slate-200 rounded-xl divide-y divide-slate-100">
              {info.sends.map((sent) => (
                <li key={sent.id} className="px-4 py-2.5 flex items-center gap-3">
                  <div className="flex-1 min-w-0">
                    <span className="block text-sm font-semibold text-slate-800 truncate">{sent.customer?.name ?? '—'}</span>
                    <span className="block text-xs text-slate-500">{sent.at ? formatDateTime(sent.at) : ''} · {sent.channel === 'whatsapp' ? 'WhatsApp' : 'Correo'}{sent.error ? ` · ${sent.error}` : ''}</span>
                  </div>
                  <span className="text-xs font-semibold text-slate-600 whitespace-nowrap">{sent.status_label}</span>
                </li>
              ))}
            </ul>
          </section>
        )}
      </div>
    </FormDrawer>
  );
}
