import {
  canAuthenticateSenderDomain,
  excludePartiallyVerifiedDomains,
  getRecommendedSender,
} from '../../../assets/js/src/mailpoet-email-editor-integration/shared/sender-domain-authentication';

describe('Sender domain authentication', () => {
  let originalWindow: typeof window;

  const setWindow = (overrides: Record<string, unknown> = {}) => {
    global.window = {
      mailpoet_mss_active: true,
      mailpoet_mta_method: 'MailPoet',
      mailpoet_can_manage_settings: true,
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

  it('keeps partially verified domains out of the verified domains', () => {
    setWindow({ mailpoet_partially_verified_sender_domains: ['partial.com'] });
    expect(
      excludePartiallyVerifiedDomains(['verified.com', 'partial.com']),
    ).to.deep.equal(['verified.com']);
  });

  it('does not allow any domain when another sending method is used', () => {
    setWindow({ mailpoet_mss_active: false, mailpoet_mta_method: 'SMTP' });
    expect(canAuthenticateSenderDomain('example.com')).to.equal(false);
  });

  it('does not allow any domain when the plan skips authorization', () => {
    setWindow({ mailpoet_sender_restrictions: { skipAuthorization: true } });
    expect(canAuthenticateSenderDomain('example.com')).to.equal(false);
  });

  it('does not allow any domain when the user cannot manage settings', () => {
    setWindow({ mailpoet_can_manage_settings: false });
    expect(canAuthenticateSenderDomain('example.com')).to.equal(false);
  });

  it('recommends the authorized address on the domain', () => {
    setWindow({
      mailpoet_authorized_emails: ['me@gmail.com', 'hello@verified.com'],
    });
    expect(getRecommendedSender('verified.com', false)).to.equal(
      'hello@verified.com',
    );
  });

  it('recommends a contact address when the whole domain is verified', () => {
    setWindow({ mailpoet_authorized_emails: ['me@gmail.com'] });
    expect(getRecommendedSender('verified.com', false)).to.equal(
      'contact@verified.com',
    );
  });

  it('does not recommend an authorized address when the domain must be verified', () => {
    setWindow({ mailpoet_authorized_emails: ['hello@example.com'] });
    expect(getRecommendedSender('example.com', true)).to.equal(null);
  });

  it('recommends an address on a partially verified domain, which can send', () => {
    setWindow({
      mailpoet_partially_verified_sender_domains: ['partial.com'],
      mailpoet_authorized_emails: ['hello@partial.com'],
    });
    expect(getRecommendedSender('partial.com', true)).to.equal(
      'hello@partial.com',
    );
  });

  it('recommends a contact address on a partially verified domain', () => {
    setWindow({
      mailpoet_partially_verified_sender_domains: ['partial.com'],
      mailpoet_authorized_emails: ['me@gmail.com'],
    });
    expect(getRecommendedSender('partial.com', true)).to.equal(
      'contact@partial.com',
    );
  });

  it('recommends nothing when no address on the domain can send', () => {
    setWindow({ mailpoet_authorized_emails: ['me@gmail.com'] });
    expect(getRecommendedSender('example.com', false)).to.equal(null);
  });
});
