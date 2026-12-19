import { labelClass } from '@/app/components/ui/forms/styles';

const host = (url: string) => url.replace(/^https?:\/\//, '').replace(/\/.*$/, '');

export default function SeoPreview({ title, description, url, image }: { title: string; description: string; url: string; image: string | null }) {
  return (
    <div className="grid grid-cols-1 lg:grid-cols-2 gap-4" data-seo-preview>
      <div className="min-w-0">
        <span className={labelClass}>Así se ve en Google</span>
        <div className="rounded-xl bg-slate-50 border border-slate-200 p-4 min-w-0">
          <span className="block text-xs text-slate-600 truncate">{url.replace(/^https?:\/\//, '').replaceAll('/', ' › ')}</span>
          <span className="block text-base text-brand-accent font-semibold truncate" data-seo-preview-title>{title}</span>
          <span className="block text-xs text-slate-600 line-clamp-2">{description}</span>
        </div>
      </div>
      <div className="min-w-0">
        <span className={labelClass}>Así se ve al compartirla (WhatsApp o Facebook)</span>
        <div className="rounded-xl bg-slate-50 border border-slate-200 overflow-hidden max-w-sm">
          {image
            ? <img src={image} alt="" className="w-full aspect-[1200/630] object-cover" />
            : <span className="flex items-center justify-center aspect-[1200/630] bg-slate-100 text-xs text-slate-500">Sin imagen</span>}
          <span className="block p-3 min-w-0">
            <span className="block text-sm font-bold text-brand-ink truncate">{title}</span>
            <span className="block text-xs text-slate-600 line-clamp-2">{description}</span>
            <span className="block text-xs text-slate-500 mt-1 truncate">{host(url)}</span>
          </span>
        </div>
      </div>
    </div>
  );
}
