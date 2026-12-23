export function hiddenFromSearch(): boolean {
  return ['1', 'true', 'si', 'sí'].includes((process.env.HIDE_FROM_SEARCH_ENGINES ?? '').trim().toLowerCase());
}
