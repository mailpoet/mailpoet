import { hasKeyProblem } from '../../../assets/js/src/settings/one-page/key-status';

const validKey = {
  isKeyValid: true,
  mssAccessRestriction: null,
  premiumAccessRestriction: null,
  isMssTheSendingMethod: false,
  isMssActiveForKey: false,
};

describe('license key problem', () => {
  it('is not a problem when no key is entered', () => {
    expect(hasKeyProblem({ ...validKey, isKeyValid: null })).to.equal(false);
  });

  it('is a problem when sending uses MailPoet but no key is entered', () => {
    expect(
      hasKeyProblem({
        ...validKey,
        isKeyValid: null,
        isMssTheSendingMethod: true,
      }),
    ).to.equal(true);
  });

  it('is not a problem when the key is valid', () => {
    expect(hasKeyProblem(validKey)).to.equal(false);
  });

  it('is a problem when the entered key is invalid', () => {
    expect(hasKeyProblem({ ...validKey, isKeyValid: false })).to.equal(true);
  });

  it('is a problem when the plan has reached a limit', () => {
    expect(
      hasKeyProblem({
        ...validKey,
        mssAccessRestriction: 'subscribers_limit_reached',
      }),
    ).to.equal(true);
    expect(
      hasKeyProblem({
        ...validKey,
        premiumAccessRestriction: 'insufficient_privileges',
      }),
    ).to.equal(true);
  });

  it('is a problem when sending uses MailPoet but the key cannot use it', () => {
    expect(
      hasKeyProblem({
        ...validKey,
        isMssTheSendingMethod: true,
        isMssActiveForKey: false,
      }),
    ).to.equal(true);
    expect(
      hasKeyProblem({
        ...validKey,
        isMssTheSendingMethod: true,
        isMssActiveForKey: true,
      }),
    ).to.equal(false);
  });
});
