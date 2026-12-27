import Link from 'next/link';

const TABS = [
  { id: 'home', label: 'Página de inicio', href: '/admin/site/home' },
  { id: 'content', label: 'Textos y ajustes', href: '/admin/site' },
  { id: 'images', label: 'Fotos', href: '/admin/site/images' },
  { id: 'colors', label: 'Colores', href: '/admin/site/colors' },
  { id: 'blog', label: 'Blog', href: '/admin/blog' },
] as const;

export default function SiteTabs({ current }: { current: (typeof TABS)[number]['id'] }) {
  return (
    <nav aria-label="Contenido del sitio" className="flex gap-5 border-b border-slate-200 overflow-x-auto overflow-y-hidden" data-site-tabs>
      {TABS.map((tab) => (
        <Link key={tab.id} href={tab.href} aria-current={current === tab.id ? 'page' : undefined} className={`pb-2.5 -mb-px border-b-2 text-sm font-semibold whitespace-nowrap ${current === tab.id ? 'border-brand text-brand-ink' : 'border-transparent text-slate-600 hover:text-brand-ink'}`}>
          {tab.label}
        </Link>
      ))}
    </nav>
  );
}
