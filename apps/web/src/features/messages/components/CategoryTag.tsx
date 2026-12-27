import { inkOn } from '@/lib/brand';
import type { ConversationCategory } from '../messages';

export default function CategoryTag({ category, suggested = false }: { category: Pick<ConversationCategory, 'name' | 'color'>; suggested?: boolean }) {
  return (
    <span data-category className="inline-flex max-w-full items-center rounded-md px-2 py-0.5 text-xs font-semibold" style={{ backgroundColor: category.color, color: inkOn(category.color) }}>
      <span className="truncate">{category.name}</span>
      {suggested && <span className="ml-1 shrink-0 font-normal">(sugerida)</span>}
    </span>
  );
}
