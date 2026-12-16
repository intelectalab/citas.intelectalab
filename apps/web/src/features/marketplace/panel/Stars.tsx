import { Star } from 'lucide-react';

export default function Stars({ value, size = 14 }: { value: number; size?: number }) {
  const rounded = Math.round(value);

  return (
    <span className="inline-flex items-center gap-0.5" role="img" aria-label={`${value} de 5 estrellas`} data-stars={value}>
      {[1, 2, 3, 4, 5].map((n) => (
        <Star key={n} size={size} className={n <= rounded ? 'fill-amber-400 text-amber-400' : 'text-slate-300'} aria-hidden="true" />
      ))}
    </span>
  );
}
