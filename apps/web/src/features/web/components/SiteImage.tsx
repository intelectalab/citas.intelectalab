import type { ComponentPropsWithoutRef } from 'react';

export interface SiteImageData {
  url: string | null;
  srcset?: string | null;
  focus_x?: number;
  focus_y?: number;
  alt?: string | null;
}

interface SiteImageProps extends Omit<ComponentPropsWithoutRef<'img'>, 'src' | 'srcSet' | 'alt'> {
  image: SiteImageData | null | undefined;
  priority?: boolean;
}

export const focusOf = (image: SiteImageData) => `${image.focus_x ?? 50}% ${image.focus_y ?? 50}%`;

export default function SiteImage({ image, priority = false, className = '', style, sizes = '100vw', ...rest }: SiteImageProps) {
  if (!image?.url) return null;

  return (
    <img
      {...rest}
      src={image.url}
      srcSet={image.srcset ?? undefined}
      sizes={image.srcset ? sizes : undefined}
      alt={image.alt ?? ''}
      loading={priority ? 'eager' : 'lazy'}
      fetchPriority={priority ? 'high' : undefined}
      decoding="async"
      className={`object-cover ${className}`}
      style={{ objectPosition: focusOf(image), ...style }}
    />
  );
}
