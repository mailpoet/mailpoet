import { getSenderStatus } from '../../../assets/js/src/settings/one-page/form/sender-status';

const authenticated = {
  address: 'hello@example.com',
  isMssTheSendingMethod: true,
  skipAuthorization: false,
  authorizedEmails: ['hello@example.com'],
  verifiedDomains: ['example.com'],
  freeMailDomains: ['gmail.com'],
};

describe('sender status', () => {
  it('has nothing to report for an address on an authenticated domain', () => {
    expect(
      getSenderStatus({ ...authenticated, address: 'other@example.com' }),
    ).to.equal(null);
  });

  it('reports an address MailPoet may not send from', () => {
    expect(
      getSenderStatus({
        ...authenticated,
        address: 'shop@store.com',
        verifiedDomains: [],
      }),
    ).to.equal('not-authorized');
  });

  it('reports a domain that is not authenticated for an authorized address', () => {
    expect(getSenderStatus({ ...authenticated, verifiedDomains: [] })).to.equal(
      'domain-not-authenticated',
    );
  });

  it('has nothing to report for a free email address, which can’t be authenticated', () => {
    expect(
      getSenderStatus({
        ...authenticated,
        address: 'store@gmail.com',
        authorizedEmails: ['store@gmail.com'],
        verifiedDomains: [],
      }),
    ).to.equal(null);
  });

  it('has nothing to report when another method sends', () => {
    expect(
      getSenderStatus({
        ...authenticated,
        address: 'shop@store.com',
        verifiedDomains: [],
        isMssTheSendingMethod: false,
      }),
    ).to.equal(null);
  });

  it('asks only for the domain when the site may skip authorization', () => {
    expect(
      getSenderStatus({
        ...authenticated,
        address: 'shop@store.com',
        verifiedDomains: [],
        skipAuthorization: true,
      }),
    ).to.equal('domain-not-authenticated');
  });
});
