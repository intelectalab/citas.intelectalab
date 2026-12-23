import 'server-only';
import { webGet } from './api';
import { EMPTY_SITE, type SiteData } from './web';

export async function getSite(): Promise<SiteData> {
  return (await webGet<SiteData>('/web/site')) ?? { site: EMPTY_SITE, plans: [], business_types: [], posts: [] };
}
