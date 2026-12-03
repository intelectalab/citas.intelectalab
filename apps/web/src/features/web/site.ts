import 'server-only';
import { withCms } from '@/cms/read';
import { getSiteBase, type SiteData } from './web';

export async function getSite(): Promise<SiteData> {
  return withCms(await getSiteBase());
}
