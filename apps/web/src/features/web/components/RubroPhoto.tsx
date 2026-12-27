import SiteImage, { type SiteImageData } from './SiteImage';

export default function RubroPhoto({ image, sizes, priority = false, className = 'w-full h-full', inPost = false }: { image: (SiteImageData & { kind?: string }) | null | undefined; sizes: string; priority?: boolean; className?: string; inPost?: boolean }) {
  if (!image?.url) return null;
  const drawing = image.kind === 'drawing';

  return <SiteImage image={image} sizes={sizes} priority={priority} className={className} style={drawing ? { objectFit: 'contain', objectPosition: '50% 40%', padding: '8% 8% 22%' } : undefined} data-drawing={drawing || undefined} data-post-rubro-image={inPost || undefined} />;
}
