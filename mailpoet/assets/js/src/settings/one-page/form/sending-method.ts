import type { Settings, State } from 'settings/store/types';

type Provider = Settings['smtp_provider'];

// Each provider in the Sending method dialog maps to a sending method and
// the group it belongs to.
export function sendingMethodFromProvider(provider: Provider): {
  mta_group: Settings['mta_group'];
  mta: { method: Settings['mta']['method'] };
} {
  switch (provider) {
    case 'manual':
      return { mta_group: 'smtp', mta: { method: 'SMTP' } };
    case 'AmazonSES':
      return { mta_group: 'smtp', mta: { method: 'AmazonSES' } };
    case 'SendGrid':
      return { mta_group: 'smtp', mta: { method: 'SendGrid' } };
    default:
      return { mta_group: 'website', mta: { method: 'PHPMail' } };
  }
}

// The speed a host or provider allows. A host that isn't listed gets
// 25 emails every 5 minutes, like the "Not listed" option in the host list.
export function recommendedFrequency(
  { provider, webHost }: { provider: Provider; webHost: string },
  hosts: Pick<State['hosts'], 'web' | 'smtp'>,
): { emails: string; interval: string } {
  let speed = { emails: 25, interval: 5 };
  if (provider === 'manual') {
    speed = { emails: 100, interval: 5 };
  } else if (provider === 'AmazonSES' || provider === 'SendGrid') {
    speed = hosts.smtp[provider];
  } else if (hosts.web[webHost]) {
    speed = hosts.web[webHost];
  }
  return { emails: `${speed.emails}`, interval: `${speed.interval}` };
}

// While the speed is "Recommended", it follows the host or provider.
export function recommendedFrequencyChanges(
  settings: Settings,
  hosts: Pick<State['hosts'], 'web' | 'smtp'>,
): [string[], string][] {
  if (
    settings.mta.method === 'MailPoet' ||
    settings.mailpoet_sending_frequency !== 'auto'
  ) {
    return [];
  }
  const { emails, interval } = recommendedFrequency(
    { provider: settings.smtp_provider, webHost: settings.web_host },
    hosts,
  );
  const changes: [string[], string][] = [];
  if (settings.mta.frequency.emails !== emails) {
    changes.push([['mta', 'frequency', 'emails'], emails]);
  }
  if (settings.mta.frequency.interval !== interval) {
    changes.push([['mta', 'frequency', 'interval'], interval]);
  }
  return changes;
}
