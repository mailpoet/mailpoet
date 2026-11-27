import type { Settings } from '../../../assets/js/src/settings/store/types';
import {
  recommendedFrequency,
  recommendedFrequencyChanges,
  sendingMethodFromProvider,
} from '../../../assets/js/src/settings/one-page/form/sending-method';

const hosts = {
  web: {
    godaddy: { name: 'GoDaddy', emails: 5, interval: 30 },
  },
  smtp: {
    AmazonSES: { emails: 100, interval: 5, regions: {} },
    SendGrid: { emails: 100, interval: 5 },
  },
};

describe('sending method', () => {
  it('sends SMTP mail through the SMTP group', () => {
    expect(sendingMethodFromProvider('manual')).to.deep.equal({
      mta_group: 'smtp',
      mta: { method: 'SMTP' },
    });
  });

  it('sends through the web host when no provider is picked', () => {
    expect(sendingMethodFromProvider('server')).to.deep.equal({
      mta_group: 'website',
      mta: { method: 'PHPMail' },
    });
  });

  it('recommends the speed the web host allows', () => {
    expect(
      recommendedFrequency({ provider: 'server', webHost: 'godaddy' }, hosts),
    ).to.deep.equal({ emails: '5', interval: '30' });
  });

  it('recommends 25 emails every 5 minutes for a host that isn’t listed', () => {
    expect(
      recommendedFrequency({ provider: 'server', webHost: 'manual' }, hosts),
    ).to.deep.equal({ emails: '25', interval: '5' });
  });

  it('recommends the provider’s speed for Amazon SES', () => {
    expect(
      recommendedFrequency({ provider: 'AmazonSES', webHost: '' }, hosts),
    ).to.deep.equal({ emails: '100', interval: '5' });
  });
});

describe('recommended sending speed', () => {
  const settings = {
    mta: { method: 'PHPMail', frequency: { emails: '25', interval: '5' } },
    mailpoet_sending_frequency: 'auto',
    smtp_provider: 'server',
    web_host: 'godaddy',
  } as unknown as Settings;

  it('follows the web host while the speed is recommended', () => {
    expect(recommendedFrequencyChanges(settings, hosts)).to.deep.equal([
      [['mta', 'frequency', 'emails'], '5'],
      [['mta', 'frequency', 'interval'], '30'],
    ]);
  });

  it('keeps a speed the user set', () => {
    expect(
      recommendedFrequencyChanges(
        { ...settings, mailpoet_sending_frequency: 'manual' },
        hosts,
      ),
    ).to.deep.equal([]);
  });
});
