import type { Metadata } from 'next';

export const metadata: Metadata = { title: { absolute: 'Página no encontrada' }, robots: { index: false } };

export default function NotFound() {
  return (
    <main className="grid min-h-screen place-items-center bg-app px-4 text-center" data-business-not-found>
      <div className="max-w-md space-y-2">
        <h1 className="text-2xl font-black text-ink">No encontramos esta página</h1>
        <p className="text-sm text-ink-soft">Puede que el negocio haya cambiado su dirección o que su página no esté publicada. Revisa el enlace o pídeselo al negocio.</p>
      </div>
    </main>
  );
}
