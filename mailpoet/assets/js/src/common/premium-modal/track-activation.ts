import { MailPoet } from 'mailpoet';
import { premiumInstallEvents } from './upgrade-info';

// Set by the server when WordPress's own activation redirects back to Key Activation.
const activatedQueryArg = 'mailpoet_premium_activated';
const mixpanelPollIntervalMs = 100;
const mixpanelWaitLimitMs = 5000;

type MixpanelWindow = Window & {
  mixpanel?: unknown;
  mixpanelIsLoaded?: boolean;
  mailpoetTracks?: { flushQueue: () => void };
};

function trackWhenMixpanelIsReady(win: MixpanelWindow): void {
  const send = () => {
    MailPoet.trackEvent(premiumInstallEvents.activated);
  };
  if (!win.mixpanel || win.mixpanelIsLoaded) {
    send();
    return;
  }
  // Mixpanel drops events until it loads. After the limit we send anyway so Tracks still gets it.
  let waitedMs = 0;
  let timer: ReturnType<typeof setInterval> | undefined;
  const settle = (leavingPage?: Event) => {
    clearInterval(timer);
    win.removeEventListener('pagehide', settle);
    send();
    if (leavingPage) {
      win.mailpoetTracks?.flushQueue();
    }
  };
  timer = setInterval(() => {
    waitedMs += mixpanelPollIntervalMs;
    if (win.mixpanelIsLoaded || waitedMs >= mixpanelWaitLimitMs) {
      settle();
    }
  }, mixpanelPollIntervalMs);
  // The page's own pagehide flush may already have run, so we flush Tracks ourselves.
  win.addEventListener('pagehide', settle);
}

export function trackPremiumActivatedFromUrl(win: Window): void {
  const url = new URL(win.location.href);
  if (url.searchParams.get(activatedQueryArg) !== '1') {
    return;
  }
  url.searchParams.delete(activatedQueryArg);
  // A reload must not count the activation twice.
  win.history.replaceState(win.history.state, '', url.toString());
  trackWhenMixpanelIsReady(win);
}
