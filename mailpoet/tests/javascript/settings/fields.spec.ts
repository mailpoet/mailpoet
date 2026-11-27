import { textField } from '../../../assets/js/src/settings/one-page/form/fields';
import type { Settings } from '../../../assets/js/src/settings/store/types';

describe('settings text fields', () => {
  const statsField = textField('stats.address', 'Send stats to', {
    type: 'email',
    validate: (settings) =>
      (settings as unknown as { stats: { address: string } }).stats.address
        ? null
        : 'Enter the address to send stats to.',
  });
  const validate = (address: string) =>
    statsField.isValid.custom(
      { stats: { address } } as unknown as Settings,
      undefined,
    );

  it('rejects text that is not an email address, even with its own check', () => {
    expect(validate('not-an-email')).to.be.a('string');
  });

  it('runs its own check on a valid address', () => {
    expect(validate('')).to.equal('Enter the address to send stats to.');
    expect(validate('me@example.com')).to.equal(null);
  });
});
