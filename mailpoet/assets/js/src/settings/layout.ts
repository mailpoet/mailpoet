import { MailPoet } from 'mailpoet';

export function isOnePageLayout(): boolean {
  return (
    MailPoet.FeaturesController.isSupported(
      MailPoet.FeaturesController.FEATURE_SETTINGS_ONE_PAGE,
    ) === true
  );
}

// Sent with usage data, so the one-page layout can be compared with the tabs.
export function layoutName(): 'one page' | 'tabs' {
  return isOnePageLayout() ? 'one page' : 'tabs';
}
