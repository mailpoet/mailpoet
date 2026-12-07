import { MailPoet } from 'mailpoet';
import { premiumInstallEvents } from './upgrade-info';

// Set by the server when WordPress's own activation redirects back to Key Activation.
const activatedQueryArg = 'mailpoet_premium_activated';

export function trackPremiumActivatedFromUrl(win: Window): void {
  const url = new URL(win.location.href);
  if (url.searchParams.get(activatedQueryArg) !== '1') {
    return;
  }
  MailPoet.trackEvent(premiumInstallEvents.activated);
  url.searchParams.delete(activatedQueryArg);
  // A reload must not count the activation twice.
  win.history.replaceState(win.history.state, '', url.toString());
}
