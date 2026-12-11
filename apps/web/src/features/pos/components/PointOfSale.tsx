'use client';

import TaxRows from '@/features/sales/components/TaxRows';
import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { inputClass, labelClass } from '@/app/components/ui/forms/styles';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import Link from 'next/link';
import CustomerSummaryChip from './CustomerSummaryChip';
import DiscountApprovalDrawer from './DiscountApprovalDrawer';
import { BadgeCheck, Boxes, CalendarClock, CalendarPlus, Gift, Minus, Package, Plus, Receipt, Search, ShoppingCart, Sparkles, TicketPercent, Trash2, X } from 'lucide-react';
import SchedulePanel, { type ScheduleSource } from '@/features/packages/components/SchedulePanel';
import { sessionsLabel, type ScheduleDetails } from '@/features/packages/packages';
import { includedLeftText, shortDate } from '@/features/memberships/memberships';
import { api } from '@/lib/axios';
import type { VentasSchemas } from '@/types/panel';
import { useAuth } from '@/hooks/useAuth';
import { useVocabulary } from '@/hooks/useVocabulary';
import Select from '@/app/components/common/Select';
import { Pager, usePaged } from '@/app/components/common/Pager';
import { CustomerLink, ProfessionalLink } from '@/app/components/common/PersonLink';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import CustomerPicker, { type PickedCustomer } from '@/features/customers/components/CustomerPicker';
import { apiError } from '@/features/appointments/appointments';
import ChargePanel from '@/features/sales/components/ChargePanel';
import { cleanAmount, money, momentOf, nextVisitHint, type ChargeContext } from '@/features/sales/sales';
import { emptyCart, whenOf, type Cart, type CartItem, type CartPreview, type LoadedCart, type PendingAppointment, type PendingSale, type PosBoard } from '../pos';
import WalkInPanel, { type BookedWalkIn } from './WalkInPanel';

type Tab = 'pending' | 'services' | 'products' | 'packages' | 'memberships' | 'gift_cards' | 'custom';

type NextVisit = NonNullable<ChargeContext['next_visit']>;

const newLineId = () => (typeof crypto !== 'undefined' && 'randomUUID' in crypto
  ? crypto.randomUUID()
  : 'xxxxxxxx-xxxx-4xxx-8xxx-xxxxxxxxxxxx'.replace(/x/g, () => Math.floor(Math.random() * 16).toString(16)));

const nextVisitUrl = (visit: NextVisit) => `/agenda?${new URLSearchParams({
  nueva: '1',
  cliente: visit.customer_id,
  servicio: visit.service_id,
  sede: visit.branch_id,
  ...(visit.professional_id ? { profesional: visit.professional_id } : {}),
  ...(visit.dependent_id ? { dependiente: visit.dependent_id } : {}),
  ...(visit.suggested_date ? { fecha: visit.suggested_date } : {}),
}).toString()}`;

type PendingEntry = { kind: 'sale'; sale: PendingSale } | { kind: 'appointment'; appointment: PendingAppointment };

const STORAGE_KEY = 'pos-cart';

const tileClass = 'rounded-2xl border border-slate-200/80 bg-white p-4 flex flex-col gap-2 min-h-[8.5rem]';
const addButton = 'mt-auto self-start flex items-center gap-1.5 px-3 py-1.5 text-xs font-bold rounded-lg bg-brand text-white hover:bg-brand-hover transition-colors disabled:bg-slate-100 disabled:text-slate-400';
const stepButton = 'p-1 rounded-md border border-slate-200 text-slate-600 hover:bg-slate-50 disabled:opacity-40';

const cartOwner = (): string => {
  try {
    return String(JSON.parse(localStorage.getItem('user') ?? 'null')?.id ?? '');
  } catch {
    return '';
  }
};

const readStored = (): Cart | null => {
  try {
    const raw = sessionStorage.getItem(STORAGE_KEY);
    if (!raw) return null;
    const { owner, ...saved } = JSON.parse(raw);
    if (owner !== cartOwner()) {
      sessionStorage.removeItem(STORAGE_KEY);
      return null;
    }
    return { ...emptyCart(), ...saved };
  } catch {
    return null;
  }
};

const store = (cart: Cart) => {
  try {
    if (cart.items.length || cart.saleId) sessionStorage.setItem(STORAGE_KEY, JSON.stringify({ ...cart, owner: cartOwner() }));
    else sessionStorage.removeItem(STORAGE_KEY);
  } catch {
  }
};

const fullName = (customer: PickedCustomer | null) => (customer ? `${customer.first_name} ${customer.last_name}` : '');

const toLine = ({ type, id, quantity, professional_id, details, gift, no_membership, discount_percent, price, description }: CartItem) => ({
  type,
  id,
  quantity,
  professional_id: professional_id || null,
  ...(type === 'package' && details ? { details } : {}),
  ...(type === 'gift_card' && gift ? { details: gift } : {}),
  ...(no_membership ? { no_membership: true } : {}),
  ...(discount_percent && discount_percent > 0 ? { discount_percent } : {}),
  ...(price !== undefined && price !== null ? { price } : {}),
  ...(type === 'custom' ? { description } : {}),
});

const LINE_DISCOUNT_TYPES = ['service', 'product', 'appointment', 'custom'];

const PRICED_TYPES = ['service', 'product', 'appointment'];

export default function PointOfSale() {
  const { hasModule } = useAuth();
  const vocab = useVocabulary();
  const commissionsOn = hasModule('commissions');
  const [board, setBoard] = useState<PosBoard | null>(null);
  const [branchId, setBranchId] = useState<string>('');
  const [tab, setTab] = useState<Tab>('pending');
  const [query, setQuery] = useState('');
  const [cart, setCart] = useState<Cart>(emptyCart);
  const [preview, setPreview] = useState<CartPreview | null>(null);
  const [previewError, setPreviewError] = useState('');
  const [previewing, setPreviewing] = useState(false);
  const [couponInput, setCouponInput] = useState('');
  const [couponError, setCouponError] = useState('');
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [saving, setSaving] = useState(false);
  const [charging, setCharging] = useState<string | null>(null);
  const [charged, setCharged] = useState<ChargeContext | null>(null);
  const [walkInOpen, setWalkInOpen] = useState(false);
  const [pendingSwitch, setPendingSwitch] = useState<{ message: string; run: () => void } | null>(null);
  const [scheduleIndex, setScheduleIndex] = useState<number | null>(null);
  const [scheduleInitial, setScheduleInitial] = useState<ScheduleDetails | null>(null);
  const [giftForm, setGiftForm] = useState({ amount: '', name: '', email: '' });
  const [giftError, setGiftError] = useState('');
  const [customForm, setCustomForm] = useState({ description: '', price: '' });
  const [customError, setCustomError] = useState('');
  const [nextVisit, setNextVisit] = useState<NextVisit | null>(null);
  const [approval, setApproval] = useState<{ token: string; name: string } | null>(null);
  const [approvalOpen, setApprovalOpen] = useState(false);
  const [limitError, setLimitError] = useState('');
  const restored = useRef(false);
  const previewSeq = useRef(0);
  const wantedAppointment = useRef<string | null>(null);
  const wantedRenewal = useRef<string | null>(null);

  const load = useCallback((branch?: string) => {
    api.get<VentasSchemas['PosBoard']>('/pos', { params: branch ? { branch_id: branch } : {} })
      .then((res) => {
        const data: PosBoard = res.data;
        setBoard(data);
        setBranchId(data.branch_id ?? '');
        setError('');
      })
      .catch((err) => setError(apiError(err, 'No se pudo cargar el punto de venta.')));
  }, []);

  const loadSale = useCallback(async (saleId: string, onlyOpen = false) => {
    try {
      const res = await api.get<VentasSchemas['LoadedCart']>(`/pos/sales/${saleId}`);
      const data: LoadedCart = res.data;
      if (onlyOpen && ['paid', 'void', 'refunded'].includes(data.status)) {
        setCart(emptyCart());
        return;
      }
      setCart({
        saleId: data.sale_id,
        code: data.code,
        editBlocked: data.edit_blocked,
        customer: data.customer,
        coupon: data.coupon_code ?? '',
        discount: data.manual_discount ? String(data.manual_discount) : '',
        discountReason: data.discount_reason ?? '',
        tip: data.tip ? String(data.tip) : '',
        tipProfessional: data.tip_professional_id ?? '',
        items: data.items.map((item) => (item.type === 'gift_card'
          ? { ...item, label: 'Gift card', unit_price: Number(item.details?.amount ?? 0), details: null, gift: { amount: Number(item.details?.amount ?? 0), recipient_name: item.details?.recipient_name ?? null, recipient_email: item.details?.recipient_email ?? null } }
          : { ...item, label: item.description ?? '', description: item.description ?? undefined, price: item.price ?? null, unit_price: item.price ?? 0, details: item.details ?? null })),
      });
      setCouponInput('');
      setCouponError('');
      if (data.branch_id !== branchId) load(data.branch_id);
      setNotice('');
    } catch (err) {
      setError(apiError(err, 'No se pudo abrir la venta.'));
    }
  }, [branchId, load]);

  useEffect(() => {
    if (restored.current) return;
    restored.current = true;

    const query = typeof window !== 'undefined' ? new URLSearchParams(window.location.search) : null;
    const wanted = query?.get('venta') ?? null;
    const saved = readStored();

    if (query?.get('tab') === 'paquetes') {
      setTab('packages');
      if (!wanted) window.history.replaceState(null, '', '/pos');
    }

    if (query?.get('tab') === 'membresias') {
      setTab('memberships');
      wantedRenewal.current = query.get('renovar');
      if (!wanted) window.history.replaceState(null, '', '/pos');
    }

    if (query?.get('cita')) {
      wantedAppointment.current = query.get('cita');
      window.history.replaceState(null, '', '/pos');
    }

    if (wanted) {
      window.history.replaceState(null, '', '/pos');
      load();
      loadSale(wanted);
      return;
    }

    load(undefined);
    if (saved?.saleId) loadSale(saved.saleId, true).catch(() => setCart(emptyCart()));
    else if (saved) setCart(saved);
  }, [load, loadSale]);

  useEffect(() => { store(cart); }, [cart]);

  useEffect(() => {
    const id = wantedAppointment.current;
    if (!id || !board) return;
    wantedAppointment.current = null;
    const appointment = board.pending.appointments.find((a) => a.id === id);
    if (!appointment) {
      setNotice('Esa cita ya no está por cobrar en esta sede.');
      return;
    }
    const item: CartItem = { type: 'appointment', id: appointment.id, quantity: 1, label: appointment.service ?? 'Servicio', unit_price: appointment.price };
    setCart((current) => (current.items.some((i) => i.type === 'appointment' && i.id === id) ? current : { ...emptyCart(), items: [item] }));
  }, [board]);

  useEffect(() => {
    const id = wantedRenewal.current;
    if (!id || !board) return;
    wantedRenewal.current = null;
    api.get(`/memberships/${id}`)
      .then((res) => {
        const m = res.data;
        const plan = (board.memberships ?? []).find((p) => p.id === m.plan_id);
        if (!plan || !m.customer) {
          setNotice(`El plan ${m.name} ya no se vende: elige otro plan para ${m.customer?.name ?? 'el socio'}.`);
          return;
        }
        const customer = { id: m.customer.id, code: m.customer.code, first_name: m.customer.first_name, last_name: m.customer.last_name, phone: m.customer.phone ?? null };
        setCart({ ...emptyCart(), customer, items: [{ type: 'membership', id: plan.id, quantity: 1, label: plan.name, unit_price: plan.price }] });
        setNotice('');
      })
      .catch(() => setNotice('No se pudo cargar la membresía para renovarla.'));
  }, [board]);

  useEffect(() => {
    if (!branchId || cart.items.length === 0) {
      setPreview(null);
      setPreviewError('');
      return;
    }

    setPreviewing(true);
    const seq = ++previewSeq.current;
    const timer = setTimeout(() => {
      api.post<VentasSchemas['CartPreview']>('/pos/preview', {
        branch_id: branchId,
        sale_id: cart.saleId,
        customer_id: cart.customer?.id ?? null,
        coupon_code: cart.coupon || null,
        manual_discount: Number(cart.discount || 0) || null,
        tip: Number(cart.tip || 0) || null,
        tip_professional_id: cart.tipProfessional || null,
        discount_approval: approval?.token ?? null,
        items: cart.items.map(toLine),
      })
        .then((res) => {
          if (seq !== previewSeq.current) return;
          const data: CartPreview = res.data;
          setPreview(data);
          setPreviewError('');
          setLimitError('');
          if (!cart.customer && data.customer) setCart((current) => ({ ...current, customer: data.customer }));
        })
        .catch((err) => {
          if (seq !== previewSeq.current) return;
          const errors = err?.response?.data?.errors ?? {};
          if (errors.coupon_code && cart.coupon) {
            setCouponError(errors.coupon_code[0]);
            setCart((current) => ({ ...current, coupon: '' }));
            return;
          }
          setPreview(null);
          setLimitError(errors.manual_discount && /tope|autorizaci/i.test(String(errors.manual_discount[0])) ? String(errors.manual_discount[0]) : '');
          setPreviewError(apiError(err, 'No se pudo calcular el total.'));
        })
        .finally(() => { if (seq === previewSeq.current) setPreviewing(false); });
    }, 250);

    return () => clearTimeout(timer);
  }, [branchId, cart.items, cart.customer, cart.coupon, cart.saleId, cart.discount, cart.tip, cart.tipProfessional, approval]);

  const can = board?.can;
  const currency = board?.currency;
  const inCart = useMemo(() => new Set(cart.items.filter((i) => i.type === 'appointment').map((i) => i.id)), [cart.items]);
  const hasAppointment = inCart.size > 0;
  const branchName = board?.branches.find((b) => b.id === branchId)?.name ?? '';
  const term = query.trim().toLowerCase();

  const pendingEntries: PendingEntry[] = useMemo(() => [
    ...(board?.pending.sales ?? []).filter((s) => s.id !== cart.saleId).map((sale) => ({ kind: 'sale' as const, sale })),
    ...(board?.pending.appointments ?? []).map((appointment) => ({ kind: 'appointment' as const, appointment })),
  ].filter((entry) => !term || (entry.kind === 'sale'
    ? `${entry.sale.code} ${entry.sale.customer?.name ?? ''} ${entry.sale.detail}`
    : `${entry.appointment.code} ${entry.appointment.customer?.name ?? ''} ${entry.appointment.service ?? ''} ${entry.appointment.professional?.name ?? ''}`).toLowerCase().includes(term)),
  [board, cart.saleId, term]);

  const services = (board?.services ?? []).filter((s) => !term || `${s.name} ${s.category ?? ''}`.toLowerCase().includes(term));
  const products = (board?.products ?? []).filter((p) => !term || `${p.name} ${p.sku} ${p.barcode ?? ''} ${p.category ?? ''}`.toLowerCase().includes(term));
  const plans = (board?.packages ?? []).filter((p) => !term || `${p.name} ${p.items.map((i) => i.name).join(' ')}`.toLowerCase().includes(term));
  const membershipPlans = (board?.memberships ?? []).filter((p) => !term || `${p.name} ${p.benefits_text}`.toLowerCase().includes(term));

  const pendingPage = usePaged(pendingEntries);
  const servicePage = usePaged(services);
  const productPage = usePaged(products);
  const planPage = usePaged(plans);
  const membershipPage = usePaged(membershipPlans);

  const scheduleItem = scheduleIndex !== null ? cart.items[scheduleIndex] ?? null : null;
  const schedulePlan = scheduleItem ? (board?.packages ?? []).find((p) => p.id === scheduleItem.id) ?? null : null;
  const scheduleSource: ScheduleSource | null = useMemo(() => (schedulePlan ? {
    kind: 'plan',
    id: schedulePlan.id,
    name: schedulePlan.name,
    frequency: schedulePlan.frequency,
    custom_days: schedulePlan.custom_days,
    repeat_weeks: schedulePlan.repeat_weeks,
    professional_mode: schedulePlan.professional_mode,
  } : null), [schedulePlan]);

  const resetCart = (message = '') => {
    setCart(emptyCart());
    setPreview(null);
    setPreviewError('');
    setCouponInput('');
    setCouponError('');
    setNotice(message);
    setNextVisit(null);
    setApproval(null);
    setLimitError('');
  };

  const addGiftCard = () => {
    const amount = Number(giftForm.amount || 0);
    const email = giftForm.email.trim();
    if (amount < 10) {
      setGiftError(`La gift card se vende desde ${money(10, board?.currency)}.`);
      return;
    }
    if (email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
      setGiftError('Escribe un correo válido para quien la recibe, o déjalo vacío.');
      return;
    }
    const name = giftForm.name.trim();
    setGiftError('');
    setNotice('');
    setCart((current) => ({
      ...current,
      items: [...current.items, { type: 'gift_card', id: newLineId(), quantity: 1, label: name ? `Gift card para ${name}` : 'Gift card', unit_price: amount, gift: { amount, recipient_name: name || null, recipient_email: email || null } }],
    }));
    setGiftForm({ amount: '', name: '', email: '' });
  };

  const addCustom = () => {
    const description = customForm.description.trim();
    const price = Number(customForm.price || 0);
    if (!description) { setCustomError('Escribe qué estás cobrando.'); return; }
    if (!(price > 0)) { setCustomError('Escribe el precio.'); return; }
    setCustomError('');
    setCart((current) => ({ ...current, items: [...current.items, { type: 'custom', id: newLineId(), quantity: 1, label: description, description, unit_price: price, price }] }));
    setCustomForm({ description: '', price: '' });
  };

  const addItem = (item: CartItem, customer?: PickedCustomer | null) => {
    setNotice('');
    setCart((current) => {
      const existing = current.items.findIndex((i) => i.type === item.type && i.id === item.id && item.type !== 'service');
      if (existing >= 0 && item.type === 'appointment') return current;
      const items = existing >= 0
        ? current.items.map((i, index) => (index === existing ? { ...i, quantity: Math.min(999, i.quantity + 1) } : i))
        : [...current.items, item];
      return { ...current, items, customer: customer ?? current.customer };
    });
  };

  const scanProduct = () => {
    const code = query.trim().toUpperCase();
    if (!code || cart.editBlocked) return;
    const product = (board?.products ?? []).find((p) => (p.barcode ?? '').toUpperCase() === code || (p.sku ?? '').toUpperCase() === code);
    if (!product) return;
    addItem({ type: 'product', id: product.id, quantity: 1, label: product.name, unit_price: product.price });
    setQuery('');
  };

  const addAppointment = (appointment: PendingAppointment) => {
    const customer = appointment.customer;
    const item: CartItem = { type: 'appointment', id: appointment.id, quantity: 1, label: appointment.service ?? 'Servicio', unit_price: appointment.price };

    if (cart.items.length > 0 && cart.customer && customer && cart.customer.id !== customer.id) {
      setPendingSwitch({
        message: `El carrito es de ${fullName(cart.customer)}. Una venta es de un solo cliente: ¿vaciarlo para cobrarle a ${customer.name}?`,
        run: () => { resetCart(); setCart({ ...emptyCart(), items: [item] }); },
      });
      return;
    }

    setNotice('');
    setCart((current) => ({
      ...current,
      customer: current.items.length > 0 ? current.customer : null,
      items: [...current.items, item],
    }));
  };

  const addPackage = (planId: string) => {
    const plan = (board?.packages ?? []).find((p) => p.id === planId);
    if (!plan) return;
    const index = cart.items.length;
    setNotice('');
    setCart((current) => ({ ...current, items: [...current.items, { type: 'package', id: plan.id, quantity: 1, label: plan.name, unit_price: plan.price, details: null }] }));
    if (plan.booking_mode === 'scheduled') {
      if (cart.customer) { setScheduleInitial(null); setScheduleIndex(index); }
      else setNotice(`Elige al cliente y luego pulsa "Agendar sesiones" en el carrito: ${plan.name} se agenda al venderlo.`);
    }
  };

  const addMembership = (planId: string) => {
    const plan = (board?.memberships ?? []).find((p) => p.id === planId);
    if (!plan) return;
    if (cart.items.some((i) => i.type === 'membership')) {
      setNotice('Una venta lleva una sola membresía.');
      return;
    }
    setNotice(cart.customer ? '' : `Elige al cliente: ${plan.name} queda a su nombre.`);
    setCart((current) => ({ ...current, items: [...current.items, { type: 'membership', id: plan.id, quantity: 1, label: plan.name, unit_price: plan.price }] }));
  };

  const saveSchedule = (details: ScheduleDetails) => {
    if (scheduleIndex === null) return;
    changeItem(scheduleIndex, { details });
    setScheduleIndex(null);
    setNotice(`${sessionsLabel(details.slots.length)} con fecha. Las citas se crean al cobrar el paquete.`);
  };

  const openSale = (sale: PendingSale) => {
    if (cart.items.length > 0) {
      setPendingSwitch({
        message: `El carrito tiene cosas sin guardar. ¿Dejarlas de lado y abrir la venta ${sale.code}?`,
        run: () => loadSale(sale.id),
      });
      return;
    }
    loadSale(sale.id);
  };

  const changeItem = (index: number, changes: Partial<CartItem>) =>
    setCart((current) => ({ ...current, items: current.items.map((item, i) => (i === index ? { ...item, ...changes } : item)) }));

  const removeItem = (index: number) =>
    setCart((current) => {
      const items = current.items.filter((_, i) => i !== index);
      const keepCustomer = items.some((i) => i.type === 'appointment') || current.customer;
      return { ...current, items, customer: keepCustomer ? current.customer : null };
    });

  const applyCoupon = () => {
    if (!couponInput) return;
    setCouponError('');
    setCart((current) => ({ ...current, coupon: couponInput }));
    setCouponInput('');
  };

  const payload = () => ({
    branch_id: branchId,
    customer_id: cart.customer?.id ?? null,
    coupon_code: cart.coupon || null,
    manual_discount: Number(cart.discount || 0) || null,
    discount_reason: cart.discountReason.trim() || null,
    tip: Number(cart.tip || 0) || null,
    tip_professional_id: cart.tipProfessional || null,
    discount_approval: approval?.token ?? null,
    items: cart.items.map(toLine),
  });

  const save = async (): Promise<string | null> => {
    try {
      setSaving(true);
      setError('');
      const res = cart.saleId ? await api.put(`/pos/sales/${cart.saleId}`, payload()) : await api.post('/pos/sales', payload());
      const loaded: LoadedCart = res.data.cart;
      if (res.data.sale?.status === 'paid') {
        resetCart(coveredFree ? `Venta ${loaded.code} registrada sin cobro: lo cubrió la membresía.` : `Venta ${loaded.code} registrada como venta sin cobro: no lleva boleta ni factura.`);
        load(branchId);
        return null;
      }
      setCart((current) => ({ ...current, saleId: loaded.sale_id, code: loaded.code, editBlocked: loaded.edit_blocked }));
      return loaded.sale_id;
    } catch (err) {
      setError(apiError(err, 'No se pudo guardar la venta.'));
      return null;
    } finally {
      setSaving(false);
    }
  };

  const leavePending = async () => {
    const code = cart.code;
    const id = await save();
    if (!id) return;
    const res = await api.get<VentasSchemas['LoadedCart']>(`/pos/sales/${id}`).catch(() => null);
    resetCart(`La venta ${res?.data?.code ?? code ?? ''} quedó por cobrar: la encuentras en "Por cobrar".`);
    load(branchId);
  };

  const charge = async () => {
    const id = cart.editBlocked && cart.saleId ? cart.saleId : await save();
    if (!id) return;
    setCharged(null);
    setCharging(id);
  };

  const closeCharge = () => {
    const paid = charged?.sale?.status === 'paid';
    const code = charged?.sale?.code ?? cart.code;
    const sold = (charged?.packages ?? []).map((p) => `${p.code} (${p.name})${p.created.length ? `: ${sessionsLabel(p.created.length)} agendadas` : ''}${p.failed.length ? `; ${p.failed.length} no se pudieron agendar porque el horario se ocupó, agéndalas desde el paquete` : ''}`);
    const members = (charged?.memberships ?? []).map((m) => `${m.renewed ? 'Se renovó' : 'Quedó activa'} la membresía ${m.code} (${m.name}) hasta el ${shortDate(m.ends_at)}.${m.replaced ? ` La membresía ${m.replaced} quedó cancelada por el cambio de plan.` : ''}`);
    const gifts = (charged?.gift_cards ?? []).map((g) => `${g.code} por ${money(g.amount, charged?.sale?.currency)}${g.recipient_name ? ` para ${g.recipient_name}` : ''}`);
    const visit = paid ? charged?.next_visit ?? null : null;
    setCharging(null);
    setCharged(null);
    if (paid) {
      resetCart(`Venta ${code} cobrada.${sold.length ? ` Paquete ${sold.join(' · ')}. Lo ves en Paquetes y en la página del cliente.` : ''}${members.length ? ` ${members.join(' ')}` : ''}${gifts.length ? ` Gift card activa: ${gifts.join(' · ')}. Entrega el código a quien la recibe.` : ''}`);
      setNextVisit(visit);
    } else {
      setNotice(`La venta ${code ?? ''} quedó por cobrar. Puedes cobrarla ahora o después, desde "Por cobrar".`);
    }
    load(branchId);
  };

  const booked = (walkIn: BookedWalkIn) => {
    setWalkInOpen(false);
    const run = (fresh: boolean) => {
      setCart((current) => ({
        ...(fresh ? emptyCart() : current),
        customer: walkIn.customer,
        items: [...(fresh ? [] : current.items), { type: 'appointment', id: walkIn.id, quantity: 1, label: walkIn.service.name, unit_price: walkIn.service.price }],
      }));
      setNotice(`Cita ${walkIn.code} agendada para las ${walkIn.starts_at} con ${walkIn.professional} (${walkIn.status_name.toLowerCase()}). Ya está en el carrito.`);
    };
    if (cart.items.length > 0 && cart.customer && cart.customer.id !== walkIn.customer.id) {
      setPendingSwitch({ message: `La cita quedó agendada. El carrito es de ${fullName(cart.customer)}: ¿vaciarlo para cobrarle a ${fullName(walkIn.customer)}?`, run: () => run(true) });
    } else {
      run(false);
    }
    load(branchId);
  };

  const lines = cart.items.map((item, index) => {
    const line = preview && preview.lines.length === cart.items.length ? preview.lines[index] : null;
    return { item, index, line };
  });
  const totals = preview?.totals;
  const membershipSaving = (preview?.lines ?? []).filter((l) => !l.discount_percent).reduce((sum, l) => sum + (l.discount ?? 0), 0);
  const lineSaving = (preview?.lines ?? []).filter((l) => l.discount_percent).reduce((sum, l) => sum + (l.discount ?? 0), 0);
  const discountsOn = Boolean(board?.discounts?.ready);
  const coveredFree = Boolean(totals && totals.total <= 0 && membershipSaving > 0);
  const nothingToCharge = Boolean(totals && totals.total <= 0 && !coveredFree);
  const lineCount = cart.items.reduce((sum, item) => sum + item.quantity, 0);
  const canSave = cart.saleId ? Boolean(can?.edit) : Boolean(can?.create);
  const ready = cart.items.length > 0 && Boolean(totals) && !previewError && !previewing;
  const professionals = board?.professionals ?? [];

  const tabs: { id: Tab; label: string; count?: number }[] = [
    { id: 'pending', label: 'Por cobrar', count: (board?.pending.sales.filter((s) => s.id !== cart.saleId).length ?? 0) + (board?.pending.appointments.length ?? 0) },
    { id: 'services', label: 'Servicios' },
    ...(board?.products_ready ? [{ id: 'products' as Tab, label: 'Productos' }] : []),
    ...(board?.packages_enabled ? [{ id: 'packages' as Tab, label: 'Paquetes' }] : []),
    ...(board?.memberships_enabled ? [{ id: 'memberships' as Tab, label: 'Membresías' }] : []),
    ...(board?.gift_cards_enabled ? [{ id: 'gift_cards' as Tab, label: 'Gift cards' }] : []),
    ...(board?.can?.price ? [{ id: 'custom' as Tab, label: 'Otro cobro' }] : []),
  ];

  return (
    <div className="space-y-6 mb-8" data-pos>
      <div className="flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 className="text-2xl font-bold text-brand-ink">Punto de venta</h1>
          <p className="text-sm text-slate-600 mt-1">Cobra citas, servicios y productos en una sola venta, o déjala por cobrar.</p>
        </div>
        <div className="flex flex-wrap items-center gap-3">
          {board && board.branches.length > 1 && (
            <div className="w-64" data-branch-select title={cart.items.length ? 'Vacía el carrito para cambiar de sede' : undefined}>
              <Select
                ariaLabel="Sede"
                value={branchId}
                clearable={false}
                disabled={cart.items.length > 0}
                onChange={(e) => { setTab('pending'); load(String(e.target.value)); }}
                options={board.branches.map((b) => ({ value: b.id, label: b.name }))}
              />
            </div>
          )}
          {can?.walk_in && (
            <button type="button" data-walk-in-open onClick={() => setWalkInOpen(true)} className="flex items-center gap-1.5 px-4 py-2.5 text-sm font-bold border border-brand text-brand-ink rounded-xl hover:bg-brand-soft/15 transition-colors">
              <CalendarPlus size={16} /> Agendar para ahora
            </button>
          )}
        </div>
      </div>

      <ErrorAlert message={error} />
      <SuccessAlert message={notice} />

      {nextVisit && cart.items.length === 0 && (
        <div className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-brand-soft bg-brand-soft/10 px-4 py-3" data-next-visit>
          <span className="flex items-center gap-2 text-sm text-brand-ink">
            <CalendarPlus size={16} className="text-brand-accent shrink-0" />
            <span>¿Quiere volver? Agenda su próxima cita de <strong>{nextVisit.service_name}</strong> sin volver a buscar sus datos.{nextVisitHint(nextVisit)}</span>
          </span>
          <div className="flex items-center gap-2">
            <button type="button" onClick={() => setNextVisit(null)} className="px-3 py-2 text-sm font-medium text-slate-600 rounded-lg hover:bg-white transition-colors">Ahora no</button>
            <Link href={nextVisitUrl(nextVisit)} data-next-visit-link className="flex items-center gap-1.5 px-4 py-2 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover shadow-sm transition-colors">
              <CalendarPlus size={15} /> Agendar la próxima cita
            </Link>
          </div>
        </div>
      )}

      {board && !branchId && (
        <p className="text-sm text-slate-600 bg-slate-50 border border-slate-200 rounded-lg px-3 py-2">Tu empresa aún no tiene una sucursal activa donde vender.</p>
      )}

      <div className="grid grid-cols-1 xl:grid-cols-[minmax(0,1fr)_26rem] gap-6 items-start">
        <section className="bg-white rounded-3xl border border-slate-200/80 p-5 space-y-4" data-catalog>
          <div className="flex flex-wrap items-center justify-between gap-3">
            <div className="flex flex-wrap gap-2" role="tablist">
              {tabs.map((t) => (
                <button
                  key={t.id}
                  type="button"
                  role="tab"
                  aria-selected={tab === t.id}
                  data-tab={t.id}
                  onClick={() => { setTab(t.id); setQuery(''); }}
                  className={`flex items-center gap-2 px-4 py-2 text-sm font-semibold rounded-xl transition-colors ${tab === t.id ? 'bg-brand text-white' : 'text-slate-600 hover:bg-slate-100'}`}
                >
                  {t.label}
                  {t.count !== undefined && <span className={`px-2 py-0.5 text-xs rounded-full ${tab === t.id ? 'bg-white/15' : 'bg-slate-100'}`}>{t.count}</span>}
                </button>
              ))}
            </div>
            <div className={`relative w-full sm:w-64 ${tab === 'gift_cards' || tab === 'custom' ? 'hidden' : ''}`}>
              <Search size={15} className="absolute left-3 top-1/2 -translate-y-1/2 text-slate-500" />
              <input
                aria-label="Buscar en el catálogo"
                placeholder={tab === 'pending' ? 'Cliente, cita o venta' : tab === 'services' ? 'Buscar servicio' : tab === 'packages' ? 'Buscar paquete' : tab === 'memberships' ? 'Buscar membresía' : 'Nombre, código o lector'}
                className={`${inputClass} pl-9`}
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); scanProduct(); } }}
              />
            </div>
          </div>

          {tab === 'pending' && (
            <>
              {pendingEntries.length === 0 ? (
                <p className="text-sm text-slate-500 py-6 text-center">
                  {term ? 'Nada coincide con lo que buscas.' : 'No hay nada por cobrar en esta sede: ni citas de hoy sin pagar, ni atendidas sin cobrar, ni ventas pendientes.'}
                </p>
              ) : (
                <div className="grid grid-cols-1 md:grid-cols-2 gap-3" data-pending>
                  {pendingPage.rows.map((entry) => entry.kind === 'sale' ? (
                    <article key={entry.sale.id} className={`${tileClass} border-amber-200 bg-amber-50/40`} data-pending-sale={entry.sale.code}>
                      <div className="flex items-start justify-between gap-2">
                        <span className="flex items-center gap-1.5 text-sm font-bold text-brand-ink"><Receipt size={15} /> Venta {entry.sale.code}</span>
                        <span className="px-2 py-0.5 text-xs rounded-full font-semibold bg-amber-100 text-amber-800">{(entry.sale.deposit ?? 0) > 0 ? 'Adelanto pagado' : entry.sale.status === 'partial' ? 'Pago parcial' : 'Por cobrar'}</span>
                      </div>
                      <span className="text-sm font-semibold text-slate-800">
                        {entry.sale.customer ? <CustomerLink id={entry.sale.customer.id}>{entry.sale.customer.name}</CustomerLink> : 'Sin cliente'}
                      </span>
                      <span className="text-xs text-slate-500 line-clamp-2">{entry.sale.detail}</span>
                      {(entry.sale.deposit ?? 0) > 0 && <span className="text-xs font-semibold text-brand-accent">Adelanto en línea {money(entry.sale.deposit, entry.sale.currency)} · falta {money(entry.sale.balance, entry.sale.currency)}</span>}
                      <span className="text-xs text-slate-500">{momentOf(entry.sale.created_at)}{entry.sale.by ? ` · ${entry.sale.by}` : ''}</span>
                      <div className="flex items-center justify-between gap-2 mt-auto">
                        <span className="text-sm font-black text-brand-ink tabular-nums">{money(entry.sale.balance, entry.sale.currency)}</span>
                        <button type="button" data-open-sale={entry.sale.code} onClick={() => openSale(entry.sale)} className={addButton.replace('mt-auto self-start ', '')}>
                          Abrir
                        </button>
                      </div>
                    </article>
                  ) : (
                    <article key={entry.appointment.id} className={tileClass} data-pending-appointment={entry.appointment.code}>
                      <div className="flex items-start justify-between gap-2">
                        <span className="text-sm font-bold text-brand-ink">{whenOf(entry.appointment.starts_at, entry.appointment.today)}</span>
                        <span className="px-2 py-0.5 text-xs rounded-full font-semibold bg-slate-100 text-slate-600">{entry.appointment.status_name}</span>
                      </div>
                      <span className="text-sm font-semibold text-slate-800">
                        {entry.appointment.customer ? <CustomerLink id={entry.appointment.customer.id}>{entry.appointment.customer.name}</CustomerLink> : 'Sin cliente'}
                      </span>
                      <span className="text-xs text-slate-500">
                        {entry.appointment.service} · {entry.appointment.professional ? <ProfessionalLink id={entry.appointment.professional.id}>{entry.appointment.professional.name}</ProfessionalLink> : '—'} · {entry.appointment.code}
                      </span>
                      <div className="flex items-center justify-between gap-2 mt-auto">
                        <span className="text-sm font-black text-brand-ink tabular-nums">{money(entry.appointment.price, entry.appointment.currency)}</span>
                        <button
                          type="button"
                          data-add-appointment={entry.appointment.code}
                          disabled={inCart.has(entry.appointment.id) || !!cart.editBlocked}
                          onClick={() => addAppointment(entry.appointment)}
                          className={addButton.replace('mt-auto self-start ', '')}
                        >
                          {inCart.has(entry.appointment.id) ? 'En el carrito' : <><Plus size={13} /> Agregar</>}
                        </button>
                      </div>
                    </article>
                  ))}
                </div>
              )}
              {pendingPage.pages > 1 && <Pager page={pendingPage.page} pages={pendingPage.pages} onChange={pendingPage.setPage} />}
            </>
          )}

          {tab === 'services' && (
            <>
              <p className="flex items-start gap-2 text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2" data-services-hint>
                <Sparkles size={14} className="shrink-0 mt-0.5" />
                <span>
                  Lo que vendes aquí no ocupa la agenda. Si alguien va a atender a la persona{board?.services?.[0] ? ` (por ejemplo, ${board.services[0].name.toLowerCase()} para quien llegó sin reserva)` : ' que llegó sin reserva'},
                  {can?.walk_in
                    ? <> usa <button type="button" onClick={() => setWalkInOpen(true)} className="font-bold underline underline-offset-2">Agendar para ahora</button> para que quede en la agenda y en los tiempos de atención.</>
                    : ' pide a recepción que lo agende para ahora: así queda en la agenda y luego lo cobras desde "Por cobrar".'}
                </span>
              </p>
              {services.length === 0 ? (
                <p className="text-sm text-slate-500 py-6 text-center">{term ? 'Ningún servicio coincide.' : 'Tu empresa aún no tiene servicios activos.'}</p>
              ) : (
                <div className="grid grid-cols-1 md:grid-cols-2 gap-3" data-services>
                  {servicePage.rows.map((service) => (
                    <article key={service.id} className={tileClass} data-service={service.name}>
                      <span className="text-sm font-bold text-brand-ink">{service.name}</span>
                      <span className="text-xs text-slate-500">{[service.category, `${service.duration_minutes} min`].filter(Boolean).join(' · ')}</span>
                      <div className="flex items-center justify-between gap-2 mt-auto">
                        <span className="text-sm font-black text-brand-ink tabular-nums">{money(service.price, currency)}</span>
                        <button
                          type="button"
                          data-add-service={service.name}
                          disabled={!!cart.editBlocked}
                          onClick={() => addItem({ type: 'service', id: service.id, quantity: 1, professional_id: null, label: service.name, unit_price: service.price })}
                          className={addButton.replace('mt-auto self-start ', '')}
                        >
                          <Plus size={13} /> Agregar
                        </button>
                      </div>
                    </article>
                  ))}
                </div>
              )}
              {servicePage.pages > 1 && <Pager page={servicePage.page} pages={servicePage.pages} onChange={servicePage.setPage} />}
            </>
          )}

          {tab === 'products' && (
            <>
              {products.length === 0 ? (
                <p className="text-sm text-slate-500 py-6 text-center">
                  {term ? 'Ningún producto coincide.' : 'Aún no tienes productos para vender.'}
                  {!term && can?.products && <> <Link href="/products" className="font-semibold text-brand-accent underline underline-offset-2">Regístralos en Productos</Link>.</>}
                </p>
              ) : (
                <div className="grid grid-cols-1 md:grid-cols-2 gap-3" data-products>
                  {productPage.rows.map((product) => {
                    const showStock = Boolean(board?.inventory_enabled && product.track_stock && product.stock !== null && product.stock !== undefined);
                    const stockVal = product.stock ?? 0;
                    const inCartQty = cart.items.filter((i) => i.type === 'product' && i.id === product.id).reduce((s, i) => s + i.quantity, 0);
                    const noMoreStock = showStock && !board?.allow_negative_stock && stockVal - inCartQty <= 0;

                    return (
                      <article key={product.id} className={tileClass} data-product={product.name}>
                        <div className="flex items-start justify-between gap-2">
                          <span className="flex items-center gap-1.5 text-sm font-bold text-brand-ink"><Package size={14} className="text-brand-accent shrink-0" /> {product.name}</span>
                          {showStock && (
                            <span className={`shrink-0 px-2 py-0.5 text-[11px] font-bold rounded-full ${stockVal <= 0 ? 'bg-red-50 text-red-600' : stockVal <= 3 ? 'bg-amber-50 text-amber-700' : 'bg-slate-100 text-slate-600'}`}>
                              {stockVal <= 0 ? 'Sin stock' : `${stockVal} disp.`}
                            </span>
                          )}
                        </div>
                        <span className="text-xs text-slate-500">{[product.category, product.sku].filter(Boolean).join(' · ')}</span>
                        <div className="flex items-center justify-between gap-2 mt-auto">
                          <span className="text-sm font-black text-brand-ink tabular-nums">{money(product.price, currency)}</span>
                          <button
                            type="button"
                            data-add-product={product.name}
                            disabled={!!cart.editBlocked || noMoreStock}
                            onClick={() => addItem({ type: 'product', id: product.id, quantity: 1, label: product.name, unit_price: product.price })}
                            className={addButton.replace('mt-auto self-start ', '')}
                          >
                            <Plus size={13} /> {noMoreStock ? 'Agotado' : 'Agregar'}
                          </button>
                        </div>
                      </article>
                    );
                  })}
                </div>
              )}
              {productPage.pages > 1 && <Pager page={productPage.page} pages={productPage.pages} onChange={productPage.setPage} />}
            </>
          )}

          {tab === 'packages' && (
            <>
              {plans.length === 0 ? (
                <p className="text-sm text-slate-500 py-6 text-center">
                  {term ? 'Ningún paquete coincide.' : 'Aún no tienes paquetes a la venta.'}
                  {!term && can?.packages && <> <Link href="/packages" className="font-semibold text-brand-accent underline underline-offset-2">Créalos en Paquetes → Catálogo</Link>.</>}
                </p>
              ) : (
                <div className="grid grid-cols-1 md:grid-cols-2 gap-3" data-packages-catalog>
                  {planPage.rows.map((plan) => (
                    <article key={plan.id} className={tileClass} data-plan={plan.name}>
                      <span className="flex items-center gap-1.5 text-sm font-bold text-brand-ink"><Boxes size={14} className="text-brand-accent shrink-0" /> {plan.name}</span>
                      <span className="text-xs text-slate-500">{plan.items.map((i) => `${i.sessions} × ${i.name}`).join(' · ')}</span>
                      <span className="flex items-center gap-1 text-xs text-slate-500">
                        {plan.booking_mode === 'scheduled' && <CalendarClock size={12} className="text-brand-accent" />}
                        {plan.schedule_label} · vale {plan.validity_days} {plan.validity_days === 1 ? 'día' : 'días'}
                      </span>
                      <div className="flex items-center justify-between gap-2 mt-auto">
                        <span>
                          <span className="block text-sm font-black text-brand-ink tabular-nums">{money(plan.price, plan.currency)}</span>
                          {plan.savings > 0 && <span className="block text-[11px] font-semibold text-emerald-700">Ahorra {money(plan.savings, plan.currency)}</span>}
                        </span>
                        <button type="button" data-add-plan={plan.name} disabled={!!cart.editBlocked} onClick={() => addPackage(plan.id)} className={addButton.replace('mt-auto self-start ', '')}>
                          <Plus size={13} /> Agregar
                        </button>
                      </div>
                    </article>
                  ))}
                </div>
              )}
              {planPage.pages > 1 && <Pager page={planPage.page} pages={planPage.pages} onChange={planPage.setPage} />}
            </>
          )}

          {tab === 'memberships' && (
            <>
              {membershipPlans.length === 0 ? (
                <p className="text-sm text-slate-500 py-6 text-center">
                  {term ? 'Ninguna membresía coincide.' : 'Aún no tienes planes de membresía a la venta.'}
                  {!term && <> <Link href="/memberships" className="font-semibold text-brand-accent underline underline-offset-2">Créalos en Membresías → Planes</Link>.</>}
                </p>
              ) : (
                <div className="grid grid-cols-1 md:grid-cols-2 gap-3" data-memberships-catalog>
                  {membershipPage.rows.map((plan) => (
                    <article key={plan.id} className={tileClass} data-membership-plan={plan.name}>
                      <span className="flex items-center gap-1.5 text-sm font-bold text-brand-ink"><BadgeCheck size={14} className="text-brand-accent shrink-0" /> {plan.name}</span>
                      <span className="text-xs text-slate-500">{plan.benefits_text}</span>
                      <div className="flex items-center justify-between gap-2 mt-auto">
                        <span className="block text-sm font-black text-brand-ink tabular-nums">{money(plan.price, plan.currency)} <span className="text-xs font-semibold text-slate-500">{plan.per_label}</span></span>
                        <button type="button" data-add-membership={plan.name} disabled={!!cart.editBlocked} onClick={() => addMembership(plan.id)} className={addButton.replace('mt-auto self-start ', '')}>
                          <Plus size={13} /> Agregar
                        </button>
                      </div>
                    </article>
                  ))}
                </div>
              )}
              {membershipPage.pages > 1 && <Pager page={membershipPage.page} pages={membershipPage.pages} onChange={membershipPage.setPage} />}
            </>
          )}

          {tab === 'custom' && (
            <form
              className="rounded-2xl border border-slate-200/80 bg-white p-4 space-y-4 max-w-xl"
              data-custom-line-form
              onSubmit={(e) => { e.preventDefault(); addCustom(); }}
            >
              <div>
                <span className="flex items-center gap-1.5 text-sm font-bold text-brand-ink"><Sparkles size={15} className="text-brand-accent" /> Cobrar algo que no está en el catálogo</span>
                <p className="text-xs text-slate-500 mt-1">Por ejemplo, un arreglo extra o un recargo. Va en la venta y en el comprobante con el nombre que escribas.</p>
              </div>
              <div className="grid grid-cols-1 sm:grid-cols-[minmax(0,1fr)_9rem] gap-3">
                <div>
                  <label className={labelClass} htmlFor="custom-description">Qué se cobra *</label>
                  <input id="custom-description" maxLength={120} className={inputClass} placeholder="Ej. Arreglo extra" value={customForm.description} onChange={(e) => { setCustomForm({ ...customForm, description: e.target.value }); setCustomError(''); }} />
                </div>
                <div>
                  <label className={labelClass} htmlFor="custom-price">Precio *</label>
                  <input id="custom-price" inputMode="decimal" className={`${inputClass} tabular-nums`} placeholder="0.00" value={customForm.price} onChange={(e) => { setCustomForm({ ...customForm, price: cleanAmount(e.target.value) }); setCustomError(''); }} />
                </div>
              </div>
              {customError && <p role="alert" className="text-sm text-red-600 bg-red-50 border border-red-100 rounded-lg px-3 py-2">{customError}</p>}
              <button type="submit" data-add-custom-line disabled={!!cart.editBlocked} className={addButton}>
                <Plus size={13} /> Agregar al carrito
              </button>
            </form>
          )}

          {tab === 'gift_cards' && (
            <form
              className="rounded-2xl border border-slate-200/80 bg-white p-4 space-y-4 max-w-xl"
              data-gift-card-form
              onSubmit={(e) => { e.preventDefault(); addGiftCard(); }}
            >
              <div>
                <span className="flex items-center gap-1.5 text-sm font-bold text-brand-ink"><Gift size={15} className="text-brand-accent" /> Vender una gift card</span>
                <p className="text-xs text-slate-500 mt-1">Se cobra como cualquier venta, con su comprobante. El código se crea y se activa cuando la venta queda pagada.</p>
              </div>
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label className={labelClass} htmlFor="gift-amount">Monto *</label>
                  <input id="gift-amount" inputMode="decimal" className={inputClass} placeholder="Desde 10" value={giftForm.amount} onChange={(e) => { setGiftForm({ ...giftForm, amount: e.target.value.replace(/[^\d.]/g, '').slice(0, 9) }); setGiftError(''); }} />
                  <div className="flex flex-wrap gap-1.5 mt-2" data-gift-quick>
                    {[50, 100, 150, 200, 300].map((value) => (
                      <button
                        key={value}
                        type="button"
                        onClick={() => { setGiftForm({ ...giftForm, amount: String(value) }); setGiftError(''); }}
                        className={`px-2.5 py-1 text-xs font-bold rounded-lg border transition-colors ${Number(giftForm.amount) === value ? 'border-brand bg-brand text-white' : 'border-slate-200 text-slate-700 hover:bg-slate-50'}`}
                      >
                        {money(value, board?.currency)}
                      </button>
                    ))}
                  </div>
                </div>
                <div>
                  <label className={labelClass} htmlFor="gift-name">Para quién (opcional)</label>
                  <input id="gift-name" maxLength={150} className={inputClass} placeholder="Nombre de quien la recibe" value={giftForm.name} onChange={(e) => setGiftForm({ ...giftForm, name: e.target.value })} />
                </div>
                <div className="sm:col-span-2">
                  <label className={labelClass} htmlFor="gift-email">Correo de quien la recibe (opcional)</label>
                  <input id="gift-email" maxLength={250} inputMode="email" className={inputClass} value={giftForm.email} onChange={(e) => { setGiftForm({ ...giftForm, email: e.target.value }); setGiftError(''); }} />
                </div>
              </div>
              {giftError && <p role="alert" className="text-sm text-red-600 bg-red-50 border border-red-100 rounded-lg px-3 py-2">{giftError}</p>}
              <button type="submit" data-add-gift-card disabled={!!cart.editBlocked} className={addButton}>
                <Plus size={13} /> Agregar al carrito
              </button>
            </form>
          )}
        </section>

        {cart.items.length > 0 && (
          <button
            type="button"
            data-jump-cart
            onClick={() => document.querySelector('[data-cart]')?.scrollIntoView({ behavior: 'smooth', block: 'start' })}
            className="lg:hidden fixed bottom-4 left-1/2 -translate-x-1/2 z-30 flex items-center gap-2 px-5 py-3 whitespace-nowrap rounded-full bg-brand text-white text-sm font-bold shadow-xl"
          >
            <ShoppingCart size={16} /> Ver carrito ({cart.items.length}){totals ? ` · ${money(totals.total, totals.currency)}` : ''}
          </button>
        )}

        <aside className="bg-white rounded-3xl rounded-tr-[2.5rem] border border-slate-200/80 p-4 sm:p-5 space-y-5 xl:sticky xl:top-4 scroll-mt-4" data-cart>
          <div className="flex items-start justify-between gap-3">
            <div>
              <h2 className="flex items-center gap-2 text-lg font-black text-brand-ink"><ShoppingCart size={18} /> Carrito</h2>
              <p className="text-xs text-slate-500 mt-0.5" data-cart-title>
                {cart.code ? `Venta ${cart.code} · ${cart.editBlocked ? 'con pagos' : 'por cobrar'}` : 'Venta nueva'}{branchName ? ` · ${branchName}` : ''}
              </p>
            </div>
            {(cart.items.length > 0 || cart.saleId) && (
              <button type="button" data-clear-cart onClick={() => resetCart()} className="flex items-center gap-1 text-xs font-semibold text-slate-500 hover:text-red-600 transition-colors">
                <X size={13} /> {cart.saleId ? 'Cerrar venta' : 'Vaciar'}
              </button>
            )}
          </div>

          {cart.editBlocked && (
            <p className="text-sm text-slate-600 bg-slate-50 border border-slate-200 rounded-lg px-3 py-2" data-edit-blocked>{cart.editBlocked} Puedes cobrar el saldo.</p>
          )}

          <CustomerPicker
            value={cart.customer}
            onChange={(customer) => setCart((current) => ({ ...current, customer }))}
            required={false}
            locked={hasAppointment || !!cart.editBlocked}
            lockedHint={hasAppointment ? `Es ${vocab.pick('client', 'el', 'la')} ${vocab.client.toLowerCase()} de la cita` : undefined}
          />
          {!cart.customer && <p className="-mt-3 text-xs text-slate-500">Opcional: sin {vocab.client.toLowerCase()}, la boleta sale a nombre de &quot;Cliente varios&quot;.</p>}
          <CustomerSummaryChip customerId={cart.customer?.id} />

          {preview?.membership && cart.customer && (
            <div className="-mt-2 rounded-xl border border-brand-soft bg-brand-soft/10 px-3.5 py-2.5 text-xs text-brand-ink space-y-0.5" data-cart-membership>
              <span className="flex items-center gap-1.5 text-sm font-bold"><BadgeCheck size={14} className="text-brand-accent" /> {preview.membership.name} <span className="font-mono text-xs font-semibold text-slate-500">{preview.membership.code}</span></span>
              <span className="block text-slate-600">{preview.membership.benefits_text} · {preview.membership.status === 'grace' ? `venció el ${shortDate(preview.membership.ends_at)}, en gracia hasta el ${shortDate(preview.membership.grace_until ?? null)}` : `vigente hasta el ${shortDate(preview.membership.ends_at)}`}</span>
              {preview.membership.included.length > 0 && <span className="block text-slate-600">Este periodo: {includedLeftText(preview.membership.included)}</span>}
            </div>
          )}

          <div className="space-y-2" data-cart-lines>
            {cart.items.length === 0 ? (
              <p className="text-sm text-slate-500 border border-dashed border-slate-200 rounded-xl px-4 py-6 text-center">
                Agrega lo que {vocab.pick('client', 'el', 'la')} {vocab.client.toLowerCase()} va a pagar: una cita de &quot;Por cobrar&quot;, un servicio o un producto.
              </p>
            ) : lines.map(({ item, index, line }) => (
              <div key={`${item.type}-${item.id}-${index}`} className="rounded-xl border border-slate-200 px-3.5 py-3 space-y-2" data-cart-line={line?.description ?? item.label}>
                <div className="flex items-start justify-between gap-3">
                  <div className="min-w-0">
                    <span className="block text-sm font-semibold text-slate-800">{line?.description ?? item.label}</span>
                    <span className="block text-xs text-slate-500">
                      {item.type === 'appointment'
                        ? <>Cita {line?.appointment?.code ?? ''}{line?.appointment ? ` · ${line.appointment.starts_at.slice(11)}` : ''}{line?.professional ? <> · <ProfessionalLink id={line.professional.id}>{line.professional.name}</ProfessionalLink></> : ''}</>
                        : item.type === 'membership'
                          ? `Membresía${line?.membership_plan ? ` · ${line.membership_plan.period_label} · ${line.membership_plan.benefits_text}` : ''}${line?.membership_plan?.replaces ? `. Reemplaza a ${line.membership_plan.replaces.code} (${line.membership_plan.replaces.name}), que deja de valer desde hoy${line.membership_plan.replaces.credit > 0 ? `. Se descuenta ${money(line.membership_plan.replaces.credit, board?.currency)} de lo que le quedaba pagado` : ''}` : ''}`
                        : item.type === 'gift_card'
                          ? `Gift card · se activa al pagar${item.gift?.recipient_email ? ` · ${item.gift.recipient_email}` : ''}`
                        : item.type === 'package'
                          ? (() => {
                            const plan = (board?.packages ?? []).find((p) => p.id === item.id);
                            const sessions = line?.package?.sessions ?? plan?.sessions;
                            const label = line?.package?.schedule_label ?? plan?.schedule_label;
                            return `Paquete${sessions ? ` · ${sessionsLabel(sessions)}` : ''}${label ? ` · ${label}` : ''}`;
                          })()
                          : item.type === 'custom'
                            ? `Fuera del catálogo · ${money(line?.unit_price ?? item.unit_price, currency)} c/u`
                          : `${item.type === 'service' ? 'Servicio' : 'Producto'} · ${money(line?.unit_price ?? item.unit_price, currency)} c/u`}
                      {line?.list_price != null && <span className="block text-amber-800" data-price-changed>Precio cambiado a mano · antes {money(line.list_price, currency)}</span>}
                    </span>
                  </div>
                  <div className="text-right shrink-0">
                    {(line?.discount ?? 0) > 0 && <span className="block text-xs text-slate-500 line-through tabular-nums">{money((line?.total ?? 0) + (line?.discount ?? 0), currency)}</span>}
                    <span className="block text-sm font-bold text-slate-800 tabular-nums">{money(line?.total ?? item.unit_price * item.quantity, currency)}</span>
                  </div>
                </div>

                {preview?.membership && (item.type === 'service' || item.type === 'appointment' || (item.type === 'product' && preview.membership.discount_scope === 'all')) && !cart.editBlocked && (line?.membership || item.no_membership) && (
                  <div className={`flex items-center justify-between gap-2 rounded-lg px-2.5 py-2 text-xs ${item.no_membership ? 'bg-slate-50 text-slate-600' : 'bg-emerald-50 text-emerald-800'}`} data-line-membership>
                    <span className="flex items-center gap-1.5 font-semibold"><BadgeCheck size={13} /> {item.no_membership ? 'Se cobra sin la membresía' : line?.membership?.label}</span>
                    <button type="button" data-toggle-membership onClick={() => changeItem(index, { no_membership: !item.no_membership })} className="font-bold underline underline-offset-2">
                      {item.no_membership ? 'Aplicar membresía' : 'Cobrar sin membresía'}
                    </button>
                  </div>
                )}

                {item.type === 'package' && (board?.packages ?? []).find((p) => p.id === item.id)?.booking_mode === 'scheduled' && (
                  <div className={`flex items-center justify-between gap-2 rounded-lg px-2.5 py-2 text-xs ${item.details?.slots.length ? 'bg-brand-soft/15 text-brand-ink' : 'bg-amber-50 text-amber-800'}`} data-package-schedule>
                    <span className="flex items-center gap-1.5 font-semibold">
                      <CalendarClock size={13} />
                      {item.details?.slots.length ? `${item.details.slots.length} de ${(board?.packages ?? []).find((p) => p.id === item.id)?.sessions ?? item.details.slots.length} con fecha` : 'Sin fechas todavía'}
                    </span>
                    {!cart.editBlocked && (
                      <button type="button" data-schedule-line disabled={!cart.customer} title={cart.customer ? undefined : 'Elige primero al cliente'} onClick={() => { setScheduleInitial(item.details ?? null); setScheduleIndex(index); }}
                        className="font-bold underline underline-offset-2 disabled:opacity-50 disabled:no-underline">
                        {item.details?.slots.length ? 'Cambiar fechas' : 'Agendar sesiones'}
                      </button>
                    )}
                  </div>
                )}

                <div className="flex flex-wrap items-center gap-2">
                  {item.type !== 'appointment' && item.type !== 'package' && item.type !== 'membership' && item.type !== 'gift_card' && (
                    <div className="flex items-center gap-1.5" data-quantity>
                      <button type="button" aria-label="Uno menos" data-qty-minus disabled={item.quantity <= 1 || !!cart.editBlocked} onClick={() => changeItem(index, { quantity: item.quantity - 1 })} className={stepButton}><Minus size={13} /></button>
                      <span className="w-7 text-center text-sm font-semibold tabular-nums" data-qty>{item.quantity}</span>
                      <button type="button" aria-label="Uno más" data-qty-plus disabled={item.quantity >= (item.type === 'service' ? 99 : 999) || !!cart.editBlocked} onClick={() => changeItem(index, { quantity: item.quantity + 1 })} className={stepButton}><Plus size={13} /></button>
                    </div>
                  )}
                  {can?.price && PRICED_TYPES.includes(item.type) && (!cart.editBlocked || item.price != null) && (
                    <label className="flex items-center gap-1 rounded-lg border border-slate-200 px-2 py-1 text-xs text-slate-600" data-line-price>
                      <span>Precio</span>
                      <input
                        inputMode="decimal"
                        aria-label="Precio de la línea"
                        placeholder={String(line?.list_price ?? line?.unit_price ?? '')}
                        disabled={!!cart.editBlocked}
                        className="w-16 bg-transparent text-right font-semibold tabular-nums outline-none"
                        value={item.price != null ? String(item.price) : ''}
                        onChange={(e) => {
                          const raw = cleanAmount(e.target.value);
                          changeItem(index, { price: raw === '' ? null : Number(raw) });
                        }}
                      />
                    </label>
                  )}
                  {(item.type === 'service' || item.type === 'custom' || (item.type === 'product' && commissionsOn)) && professionals.length > 0 && (
                    <div className="flex-1 min-w-[9rem]">
                      <Select
                        variant="chip"
                        ariaLabel={item.type === 'product' ? 'Quién lo vendió' : 'Quién lo atendió'}
                        placeholder={item.type === 'product' ? '¿Quién lo vendió? (opcional)' : '¿Quién atendió? (opcional)'}
                        value={item.professional_id ?? ''}
                        disabled={!!cart.editBlocked}
                        onChange={(e) => changeItem(index, { professional_id: String(e.target.value) || null })}
                        options={professionals.map((p) => ({ value: p.id, label: p.display_name }))}
                      />
                    </div>
                  )}
                  {discountsOn && LINE_DISCOUNT_TYPES.includes(item.type) && (!cart.editBlocked || (item.discount_percent ?? 0) > 0) && (
                    <label className="flex items-center gap-1 rounded-lg border border-slate-200 px-2 py-1 text-xs text-slate-600" data-line-discount>
                      <span>Desc.</span>
                      <input
                        inputMode="decimal"
                        aria-label="Descuento de la línea en porcentaje"
                        placeholder="0"
                        disabled={!!cart.editBlocked}
                        className="w-10 bg-transparent text-right font-semibold tabular-nums outline-none"
                        value={item.discount_percent ? String(item.discount_percent) : ''}
                        onChange={(e) => {
                          const value = Math.min(100, Number(e.target.value.replace(/[^\d.]/g, '').slice(0, 5) || 0));
                          changeItem(index, { discount_percent: value > 0 ? value : null });
                        }}
                      />
                      <span>%</span>
                    </label>
                  )}
                  {!cart.editBlocked && (
                    <button type="button" title="Quitar del carrito" data-remove-line onClick={() => removeItem(index)} className="ml-auto p-1.5 text-slate-500 hover:text-red-600 hover:bg-red-50 rounded-lg transition-colors">
                      <Trash2 size={15} />
                    </button>
                  )}
                </div>
              </div>
            ))}
          </div>

          {commissionsOn && !cart.editBlocked && cart.items.some((item) => (item.type === 'service' || item.type === 'product') && !item.professional_id) && (
            <p className="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2" data-commission-warning>
              Hay líneas sin quién las atendió o vendió: esas no generan comisión.
            </p>
          )}

          {cart.items.length > 0 && !cart.editBlocked && (
            <div data-cart-coupon>
              <label className={labelClass} htmlFor="pos-coupon">Cupón</label>
              {cart.coupon ? (
                <div className="flex items-center justify-between gap-3 border border-emerald-200 bg-emerald-50/60 rounded-lg px-3.5 py-2.5">
                  <span className="flex items-center gap-1.5 text-sm font-bold text-emerald-800"><TicketPercent size={15} /> {cart.coupon}{preview?.coupon ? ` · ${preview.coupon.benefit}` : ''}</span>
                  <button type="button" data-coupon-remove onClick={() => setCart((current) => ({ ...current, coupon: '' }))} className="flex items-center gap-1 text-xs font-semibold text-slate-600 hover:text-red-600 transition-colors">
                    <X size={13} /> Quitar
                  </button>
                </div>
              ) : (
                <div className="flex items-center gap-2">
                  <input
                    id="pos-coupon"
                    maxLength={40}
                    placeholder="Código que trae el cliente"
                    className={`${inputClass} uppercase placeholder:normal-case`}
                    value={couponInput}
                    onChange={(e) => { setCouponInput(e.target.value.toUpperCase().replace(/\s/g, '')); setCouponError(''); }}
                    onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); applyCoupon(); } }}
                  />
                  <button type="button" data-coupon-apply disabled={!couponInput} onClick={applyCoupon} className="shrink-0 px-4 py-2.5 text-sm font-semibold border border-slate-200 rounded-lg text-slate-700 hover:bg-slate-50 transition-colors disabled:opacity-50">
                    Aplicar
                  </button>
                </div>
              )}
              {couponError && <p role="alert" data-coupon-error className="text-xs text-red-600 mt-1.5">{couponError}</p>}
            </div>
          )}

          {limitError && !approval && (
            <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2.5 text-sm text-amber-900" data-discount-over>
              <span>El descuento pasa de tu tope.</span>
              <button type="button" data-ask-approval onClick={() => setApprovalOpen(true)} className="px-3 py-1.5 text-xs font-bold rounded-lg bg-brand text-white hover:bg-brand-hover">Pedir autorización</button>
            </div>
          )}
          {approval && (
            <p className="text-xs text-emerald-800 bg-emerald-50 border border-emerald-200 rounded-lg px-3 py-2" data-discount-approved>Descuento autorizado por {approval.name}.</p>
          )}

          {cart.items.length > 0 && !cart.editBlocked && board?.discounts && (board.discounts.can_exceed || board.discounts.max_discount > 0 || board.discounts.ready) && (
            <div data-cart-discount>
              <label className={labelClass} htmlFor="pos-discount">Descuento a mano</label>
              {!board.discounts.ready ? (
                <p className="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">Falta actualizar la base de datos para dar descuentos a mano (php artisan migrate).</p>
              ) : (
                <div className="grid grid-cols-[8rem_1fr] gap-2">
                  <input
                    id="pos-discount"
                    type="number"
                    min={0}
                    step="0.01"
                    inputMode="decimal"
                    placeholder="0.00"
                    className={`${inputClass} tabular-nums`}
                    value={cart.discount}
                    onChange={(e) => setCart((current) => ({ ...current, discount: e.target.value }))}
                  />
                  <input
                    maxLength={255}
                    placeholder="Motivo, por ejemplo: cliente frecuente"
                    className={inputClass}
                    value={cart.discountReason}
                    onChange={(e) => setCart((current) => ({ ...current, discountReason: e.target.value }))}
                  />
                </div>
              )}
              {board.discounts.ready && !board.discounts.can_exceed && (
                <p className="text-xs text-slate-500 mt-1.5" data-discount-limit>{board.discounts.max_discount > 0 ? `Puedes descontar hasta el ${board.discounts.max_discount} % de la venta, sumando los descuentos por línea.` : 'Tu empresa no permite descuentos sin autorización.'} Para más, quien tiene el permiso «Descuento alto» lo autoriza con su clave.</p>
              )}
            </div>
          )}

          {cart.items.length > 0 && !cart.editBlocked && board?.discounts?.tips_enabled && (
            <div data-cart-tip>
              <label className={labelClass} htmlFor="pos-tip">Propina</label>
              <input
                id="pos-tip"
                type="number"
                min={0}
                step="0.01"
                inputMode="decimal"
                placeholder="0.00"
                className={`${inputClass} tabular-nums`}
                value={cart.tip}
                onChange={(e) => setCart((current) => ({ ...current, tip: e.target.value }))}
              />
              <p className="text-xs text-slate-500 mt-1.5">Se suma al total que paga {vocab.pick('client', 'el', 'la')} {vocab.client.toLowerCase()}. No lleva IGV ni va en la boleta.</p>
              {Number(cart.tip || 0) > 0 && professionals.length > 0 && (
                <div className="mt-3" data-tip-professional>
                  <Select
                    label="Para quién es la propina"
                    placeholder={preview?.tip_professional?.name ? `${preview.tip_professional.name} (quien atendió)` : 'Para el negocio'}
                    value={cart.tipProfessional}
                    onChange={(e) => setCart((current) => ({ ...current, tipProfessional: String(e.target.value) }))}
                    options={professionals.map((p) => ({ value: p.id, label: p.display_name }))}
                  />
                  <p className="text-xs text-slate-500 mt-1.5">Le llega completa en sus comisiones del mes.</p>
                </div>
              )}
            </div>
          )}

          {cart.items.length > 0 && (
            <div className="space-y-1.5 text-sm border-t border-dashed border-slate-200 pt-4" data-cart-totals>
              <div className="flex justify-between text-slate-500"><span>{lineCount} {lineCount === 1 ? 'ítem' : 'ítems'}</span><span className="tabular-nums">{totals ? money(totals.subtotal, totals.currency) : '—'}</span></div>
              {lineSaving > 0 && (
                <div className="flex justify-between text-emerald-700" data-line-saving><span>Ya descontado por línea</span><span className="tabular-nums">{money(lineSaving, totals?.currency ?? currency)}</span></div>
              )}
              {membershipSaving > 0 && (
                <div className="flex justify-between text-emerald-700" data-membership-saving><span>Ya descontado por membresía</span><span className="tabular-nums">{money(membershipSaving, totals?.currency ?? currency)}</span></div>
              )}
              {totals && totals.discount - (totals.manual_discount ?? 0) > 0.001 && (
                <div className="flex justify-between text-emerald-700"><span>Cupón {cart.coupon}</span><span className="tabular-nums">− {money(totals.discount - (totals.manual_discount ?? 0), totals.currency)}</span></div>
              )}
              {totals && (totals.manual_discount ?? 0) > 0 && (
                <div className="flex justify-between text-emerald-700" data-manual-discount><span>Descuento a mano</span><span className="tabular-nums">− {money(totals.manual_discount ?? 0, totals.currency)}</span></div>
              )}
              {totals && (
                <>
                  <TaxRows rowClass="flex justify-between text-slate-500" total={totals.total} tip={totals.tip ?? 0} tax={totals.tax} taxRate={totals.tax_rate} included={totals.prices_include_tax} detail={totals.tax_detail} currency={totals.currency} />
                  {(totals.tip ?? 0) > 0 && (
                    <div className="flex justify-between text-slate-500" data-cart-tip-total><span>Propina</span><span className="tabular-nums">{money(totals.tip ?? 0, totals.currency)}</span></div>
                  )}
                </>
              )}
              <div className="flex items-center justify-between pt-2 border-t border-slate-200">
                <span className="font-bold text-brand-ink">Total</span>
                <span className="text-2xl font-black text-brand-ink tabular-nums" data-cart-total>{totals ? money(totals.total, totals.currency) : previewing ? 'Calculando...' : '—'}</span>
              </div>
            </div>
          )}

          {previewError && <p role="alert" data-preview-error className="text-sm text-red-600 bg-red-50 border border-red-100 rounded-lg px-3 py-2">{previewError}</p>}

          {cart.items.length > 0 && (
            <div className="flex flex-wrap items-center gap-3 pt-1">
              {!cart.editBlocked && canSave && !coveredFree && !nothingToCharge && (
                <button type="button" data-leave-pending disabled={!ready || saving} onClick={leavePending} className="px-4 py-2.5 text-sm font-semibold text-slate-700 border border-slate-200 rounded-xl hover:bg-slate-50 transition-colors disabled:opacity-50">
                  {cart.saleId ? 'Guardar cambios' : 'Dejar por cobrar'}
                </button>
              )}
              {can?.charge && (canSave || cart.editBlocked) && (
                <button type="button" data-charge-cart disabled={!ready || saving} onClick={charge} className="flex-1 px-5 py-2.5 text-sm font-bold bg-brand text-white rounded-xl hover:bg-brand-hover shadow-sm transition-colors disabled:opacity-50">
                  {saving ? 'Guardando...' : coveredFree ? 'Registrar (lo cubre la membresía)' : nothingToCharge ? 'Registrar sin cobro' : `Cobrar ${totals ? money(totals.total, totals.currency) : ''}`}
                </button>
              )}
            </div>
          )}
          {cart.items.length > 0 && !can?.charge && (
            <p className="text-xs text-slate-500">Tu cuenta deja ventas por cobrar; el cobro lo hace quien tiene permiso de cobrar.</p>
          )}
        </aside>
      </div>

      <ChargePanel saleId={charging} appointmentId={null} onClose={closeCharge} onChanged={setCharged} />

      <SchedulePanel
        isOpen={scheduleIndex !== null && scheduleSource !== null}
        onClose={() => setScheduleIndex(null)}
        source={scheduleSource}
        branchId={branchId || null}
        customerId={cart.customer?.id ?? null}
        initial={scheduleInitial}
        confirmLabel={(count) => `Guardar ${sessionsLabel(count)}`}
        onConfirm={saveSchedule}
      />

      <WalkInPanel
        isOpen={walkInOpen}
        onClose={() => setWalkInOpen(false)}
        branchId={branchId || null}
        services={board?.services ?? []}
        customer={cart.customer}
        customerLocked={Boolean(cart.customer && cart.items.length > 0)}
        onBooked={booked}
      />

      <AppModal
        isOpen={pendingSwitch !== null}
        type="confirm"
        title="¿Cambiar el carrito?"
        message={pendingSwitch?.message ?? ''}
        confirmText="Sí, cambiar"
        cancelText="No, dejarlo así"
        onConfirm={() => { const run = pendingSwitch?.run; setPendingSwitch(null); run?.(); }}
        onClose={() => setPendingSwitch(null)}
      />

      <DiscountApprovalDrawer
        isOpen={approvalOpen}
        reason={limitError}
        onClose={() => setApprovalOpen(false)}
        onApproved={(granted) => { setApproval({ token: granted.token, name: granted.name }); setLimitError(''); }}
      />
    </div>
  );
}
