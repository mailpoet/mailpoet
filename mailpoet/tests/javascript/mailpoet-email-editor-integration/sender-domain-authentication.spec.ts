import { canAuthenticateSenderDomain } from '../../../assets/js/src/mailpoet-email-editor-integration/shared/sender-domain-authentication';

describe('canAuthenticateSenderDomain', () => {
  let originalWindow: typeof window;

  const setWindow = (overrides: Record<string, unknown> = {}) => {
    global.window = {
      mailpoet_mss_active: true,
      mailpoet_mta_method: 'MailPoet',
      mailpoet_verified_sender_domains: ['verified.com'],
      mailpoet_sender_restrictions: { skipAuthorization: false },
      ...overrides,
    } as unknown as typeof window;
  };

  beforeEach(() => {
    originalWindow = global.window;
  });

  afterEach(() => {
    global.window = originalWindow;
  });

  it('allows a domain that is not verified yet', () => {
    setWindow();
    expect(canAuthenticateSenderDomain('example.com')).to.equal(true);
  });

  it('does not allow a domain that is already verified', () => {
    setWindow();
    expect(canAuthenticateSenderDomain('verified.com')).to.equal(false);
  });

  it('does not allow any domain when another sending method is used', () => {
    setWindow({ mailpoet_mss_active: false, mailpoet_mta_method: 'SMTP' });
    expect(canAuthenticateSenderDomain('example.com')).to.equal(false);
  });

  it('does not allow any domain when the plan skips authorization', () => {
    setWindow({ mailpoet_sender_restrictions: { skipAuthorization: true } });
    expect(canAuthenticateSenderDomain('example.com')).to.equal(false);
  });
});
