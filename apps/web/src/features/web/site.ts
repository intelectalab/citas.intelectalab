import 'server-only';
import { getSiteBase, type SiteData } from './web';

export async function getSite(): Promise<SiteData> {
  return getSiteBase();
}
