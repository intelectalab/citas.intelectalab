'use client';

import { useEffect } from 'react';
import Link from 'next/link';
import { useParams, useRouter } from 'next/navigation';
import { Construction, Loader2, Lock } from 'lucide-react';
import { useAuth } from '@/hooks/useAuth';
import { MODULE_LABELS, PENDING_SECTIONS } from '@/lib/modules';
import { useModuleCatalog } from '@/lib/useModuleCatalog';

export default function ModulePage() {
  useModuleCatalog();
  const params = useParams<{ key: string }>();
  const router = useRouter();
  const { hasModule, loading, can } = useAuth();
  const moduleKey = params.key;

  useEffect(() => {
    if (!loading && (moduleKey === 'walkin' || moduleKey === 'memberships' || moduleKey === 'classes')) {
      router.replace(moduleKey === 'walkin' ? '/walkin' : moduleKey === 'classes' ? '/classes' : '/memberships');
    }
  }, [loading, moduleKey, router]);

  const section = PENDING_SECTIONS[moduleKey];
  const label = section?.label ?? MODULE_LABELS[moduleKey];

  if (loading || moduleKey === 'walkin' || moduleKey === 'memberships' || moduleKey === 'classes') {
    return (
      <div className="min-h-[60vh] flex items-center justify-center">
        <Loader2 className="w-8 h-8 text-brand-accent animate-spin" />
      </div>
    );
  }

  const gated = moduleKey === 'walkin' || moduleKey === 'classes';
  const allowed = !gated || can(`${moduleKey}.view`);
  const isAvailable = Boolean(label) && hasModule(section?.module ?? moduleKey) && allowed;

  return (
    <div className="max-w-2xl mx-auto pt-10 font-sans text-[#1F2937]">
      <div className="bg-white rounded-3xl border border-slate-200/80 shadow-xs p-8 flex items-start gap-4">
        <span className="p-3 bg-brand-soft/20 text-brand-ink rounded-2xl shrink-0">
          {isAvailable ? <Construction className="w-6 h-6" /> : <Lock className="w-6 h-6" />}
        </span>
        <div className="space-y-2">
          <h1 className="text-xl font-black text-brand-ink tracking-tight">
            {label ?? 'Módulo no encontrado'}
          </h1>
          <p className="text-sm text-slate-500 font-medium leading-relaxed">
            {isAvailable
              ? 'Está activo para tu empresa. Sus pantallas aún están en construcción.'
              : !allowed
                ? 'Tu cuenta no tiene permiso para entrar aquí. Pídeselo a quien administra tu empresa.'
                : 'No está disponible para tu empresa. Depende de tu plan y del rubro de tu negocio.'}
          </p>
          <Link href="/home" className="inline-block text-xs font-bold text-brand-accent hover:text-brand-ink transition-colors">
            Volver al inicio
          </Link>
        </div>
      </div>
    </div>
  );
}
