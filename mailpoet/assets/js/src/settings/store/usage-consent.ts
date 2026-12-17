import type { Settings } from './types';

// MailPoet decides whether to send usage data when the page loads. Check the
// settings too, so turning sharing off stops it before the next reload.
export function sharesUsageData(settings: Settings): boolean {
  return (
    settings.analytics?.enabled === '1' &&
    settings['3rd_party_libs']?.enabled === '1'
  );
}
