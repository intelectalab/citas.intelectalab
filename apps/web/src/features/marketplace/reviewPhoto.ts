export const REVIEW_PHOTO_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

export const REVIEW_PHOTO_MAX_MB = 5;

export const REVIEW_PHOTO_ACCEPT = '.jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp';

export function reviewPhotoProblem(file: File): string | null {
  if (!REVIEW_PHOTO_TYPES.includes(file.type)) return 'Sube la foto en JPG, PNG o WEBP.';
  if (file.size > REVIEW_PHOTO_MAX_MB * 1024 * 1024) return `La foto pesa más de ${REVIEW_PHOTO_MAX_MB} MB. Usa una más liviana.`;
  return null;
}
