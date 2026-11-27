import { getLicenseStatus } from '../../../assets/js/src/settings/one-page/form/license-status';

const activeKey = {
  hasKey: true,
  isKeyValid: true,
  keyProblem: false,
  isMssTheSendingMethod: true,
  isMssActiveForKey: true,
  isApproved: true,
  keyState: 'valid',
  expiresAt: null,
};

describe('license key status', () => {
  it('says the key is not activated when no key is entered', () => {
    expect(
      getLicenseStatus({ ...activeKey, hasKey: false, isKeyValid: null }),
    ).to.deep.equal({ kind: 'not-activated', intent: 'medium' });
  });

  it('says the key is active when it works', () => {
    expect(getLicenseStatus(activeKey)).to.deep.equal({
      kind: 'active',
      intent: 'stable',
    });
  });

  it('says sending is paused when MailPoet sends with an invalid key', () => {
    expect(
      getLicenseStatus({ ...activeKey, isKeyValid: false, keyProblem: true }),
    ).to.deep.equal({ kind: 'sending-paused', intent: 'high' });
  });

  it('says the key needs attention when another method sends', () => {
    expect(
      getLicenseStatus({
        ...activeKey,
        isKeyValid: false,
        keyProblem: true,
        isMssTheSendingMethod: false,
      }),
    ).to.deep.equal({ kind: 'needs-attention', intent: 'medium' });
  });

  it('says the key waits for approval before MailPoet can send freely', () => {
    expect(getLicenseStatus({ ...activeKey, isApproved: false })).to.deep.equal(
      { kind: 'pending-approval', intent: 'informational' },
    );
  });

  it('gives the expiry date of an expiring key', () => {
    expect(
      getLicenseStatus({
        ...activeKey,
        keyState: 'expiring',
        expiresAt: '2026-12-12 00:00:00',
      }),
    ).to.deep.equal({
      kind: 'expiring',
      intent: 'medium',
      expiresAt: '2026-12-12 00:00:00',
    });
  });
});
