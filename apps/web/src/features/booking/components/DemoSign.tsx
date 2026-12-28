import Link from 'next/link';

export default function DemoSign() {
  return (
    <aside aria-label="Aviso" className="force-light fixed inset-x-0 bottom-0 z-40 border-t border-slate-300 bg-white px-4 py-2.5 text-sm text-ink" data-demo-sign>
      <p className="mx-auto flex max-w-6xl flex-wrap items-center justify-center gap-x-3 gap-y-1 text-center">
        <b className="rounded-md bg-brand px-2 py-0.5 text-white">Negocio de ejemplo</b>
        <span>Puedes probar la reserva: no se guarda ni se envía nada.</span>
        <Link href="/demostracion" className="font-semibold text-brand-ink underline underline-offset-4">Ver otro rubro</Link>
      </p>
    </aside>
  );
}
