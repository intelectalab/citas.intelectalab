import { Star } from 'lucide-react';
import { ratingText, reviewsText } from './market';

export function StarRow({ value, size = 14 }: { value: number; size?: number }) {
  return (
    <span className="inline-flex items-center gap-0.5" aria-hidden="true">
      {[1, 2, 3, 4, 5].map((n) => (
        <Star key={n} size={size} className={n <= Math.round(value) ? 'text-amber-500 fill-amber-400' : 'text-slate-300 fill-slate-200'} />
      ))}
    </span>
  );
}

export function RatingBadge({ rating, reviews, size = 14 }: { rating: number | null; reviews: number; size?: number }) {
  if (rating === null || reviews === 0) {
    return <span className="text-xs font-semibold text-slate-500" data-rating="none">Sin reseñas todavía</span>;
  }

  return (
    <span className="inline-flex items-center gap-1.5 text-sm" data-rating={rating}>
      <StarRow value={rating} size={size} />
      <span className="font-bold text-brand-ink">{ratingText(rating)}</span>
      <span className="text-slate-500">({reviewsText(reviews)})</span>
      <span className="sr-only">{ratingText(rating)} de 5 estrellas</span>
    </span>
  );
}
