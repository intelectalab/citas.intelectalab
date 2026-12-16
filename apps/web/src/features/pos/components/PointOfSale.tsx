'use client';

import { ErrorAlert, SuccessAlert } from '@/app/components/common/Alert';
import { inputClass } from '@/app/components/ui/forms/styles';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import Link from 'next/link';
import CustomerSummaryChip from './CustomerSummaryChip';
import DiscountApprovalDrawer from './DiscountApprovalDrawer';
import { BadgeCheck, CalendarPlus, Search, ShoppingCart, X } from 'lucide-react';
import SchedulePanel, { type ScheduleSource } from '@/features/packages/components/SchedulePanel';
import { sessionsLabel, type ScheduleDetails } from '@/features/packages/packages';
import { includedLeftText, shortDate } from '@/features/memberships/memberships';
import { api } from '@/lib/axios';
import type { VentasSchemas } from '@/types/panel';
import { useAuth } from '@/hooks/useAuth';
import { useVocabulary } from '@/hooks/useVocabulary';
import Select from '@/app/components/common/Select';
import { usePaged } from '@/app/components/common/Pager';
import { AppModal } from '@/app/components/ui/modals/AppModal';
import CustomerPicker, { type PickedCustomer } from '@/features/customers/components/CustomerPicker';
import { apiError } from '@/features/appointments/appointments';
import ChargePanel from '@/features/sales/components/ChargePanel';
import { money, nextVisitHint, type ChargeContext } from '@/features/sales/sales';
import { emptyCart, type Cart, type CartItem, type CartPreview, type LoadedCart, type PendingAppointment, type PendingSale, type PosBoard } from '../pos';
import WalkInPanel, { type BookedWalkIn } from './WalkInPanel';
import { MembershipsTab, PackagesTab, PendingTab, ProductsTab, ServicesTab } from './CatalogTabs';
import { CustomLineForm, GiftCardForm } from './ExtraLineForms';
import CartLine from './CartLine';
import CartTotals from './CartTotals';
import CartAdjustments from './CartAdjustments';
import { fullName, newLineId, nextVisitUrl, readStored, store, toLine, type NextVisit, type PendingEntry, type Tab } from './posParts';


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
                placeholder={tab === 'pending' ? `${vocab.client}, cita o venta` : tab === 'services' ? 'Buscar servicio' : tab === 'packages' ? 'Buscar paquete' : tab === 'memberships' ? 'Buscar membresía' : 'Nombre, código o lector'}
                className={`${inputClass} pl-9`}
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); scanProduct(); } }}
              />
            </div>
          </div>

          {tab === 'pending' && <PendingTab pendingEntries={pendingEntries} pendingPage={pendingPage} term={term} inCart={inCart} cart={cart} openSale={openSale} addAppointment={addAppointment} />}

          {tab === 'services' && <ServicesTab board={board} can={can} services={services} servicePage={servicePage} term={term} currency={currency} cart={cart} addItem={addItem} setWalkInOpen={setWalkInOpen} />}

          {tab === 'products' && <ProductsTab board={board} can={can} products={products} productPage={productPage} term={term} currency={currency} cart={cart} addItem={addItem} />}

          {tab === 'packages' && <PackagesTab can={can} plans={plans} planPage={planPage} term={term} cart={cart} addPackage={addPackage} />}

          {tab === 'memberships' && <MembershipsTab membershipPlans={membershipPlans} membershipPage={membershipPage} term={term} cart={cart} addMembership={addMembership} />}

          {tab === 'custom' && <CustomLineForm cart={cart} customForm={customForm} setCustomForm={setCustomForm} customError={customError} setCustomError={setCustomError} addCustom={addCustom} />}

          {tab === 'gift_cards' && <GiftCardForm board={board} cart={cart} giftForm={giftForm} setGiftForm={setGiftForm} giftError={giftError} setGiftError={setGiftError} addGiftCard={addGiftCard} />}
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
              <CartLine
                key={`${item.type}-${item.id}-${index}`}
                item={item}
                index={index}
                line={line}
                board={board}
                can={can}
                currency={currency}
                preview={preview}
                cart={cart}
                professionals={professionals}
                commissionsOn={commissionsOn}
                discountsOn={discountsOn}
                changeItem={changeItem}
                removeItem={removeItem}
                setScheduleInitial={setScheduleInitial}
                setScheduleIndex={setScheduleIndex}
              />
            ))}
          </div>

          {commissionsOn && !cart.editBlocked && cart.items.some((item) => (item.type === 'service' || item.type === 'product') && !item.professional_id) && (
            <p className="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2" data-commission-warning>
              Hay líneas sin quién las atendió o vendió: esas no generan comisión.
            </p>
          )}

          <CartAdjustments board={board} cart={cart} setCart={setCart} preview={preview} professionals={professionals} couponInput={couponInput} setCouponInput={setCouponInput} couponError={couponError} setCouponError={setCouponError} applyCoupon={applyCoupon} limitError={limitError} approval={approval} setApprovalOpen={setApprovalOpen} commissionsOn={commissionsOn} />

          {cart.items.length > 0 && (
            <CartTotals cart={cart} totals={totals} currency={currency} lineCount={lineCount} lineSaving={lineSaving} membershipSaving={membershipSaving} previewing={previewing} />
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
