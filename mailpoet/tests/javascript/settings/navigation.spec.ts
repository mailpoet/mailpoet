import {
  linkTarget,
  resolveHashTarget,
} from '../../../assets/js/src/settings/one-page/navigation';

describe('settings hash navigation', () => {
  it('opens the license key card for the old key activation tab', () => {
    expect(resolveHashTarget('/premium')).to.deep.equal({
      scrollTo: 'license-key',
      open: ['license-key'],
    });
    expect(resolveHashTarget('premium')).to.deep.equal({
      scrollTo: 'license-key',
      open: ['license-key'],
    });
  });

  it('opens every card that holds settings from an old tab', () => {
    expect(resolveHashTarget('/signup')).to.deep.equal({
      scrollTo: 'signup-confirmation',
      open: ['signup-confirmation', 'list-cleanup'],
    });
  });

  it('keeps the authorized email modal of the old basics route', () => {
    expect(resolveHashTarget('/basics/authorizedEmailModal')).to.deep.equal({
      scrollTo: 'sender',
      open: [
        'sender',
        'signup-checkboxes',
        'subscription-pages',
        'emails-to-you',
        'shortcodes',
        'sharing',
      ],
      showModal: 'authorizedEmailModal',
    });
  });

  it('opens a single card linked by its id', () => {
    expect(resolveHashTarget('/spam-protection')).to.deep.equal({
      scrollTo: 'spam-protection',
      open: ['spam-protection'],
    });
  });

  it('ignores an empty or unknown hash', () => {
    expect(resolveHashTarget('/')).to.equal(null);
    expect(resolveHashTarget('/nonsense')).to.equal(null);
  });

  it('ignores names inherited by every object, such as constructor', () => {
    expect(resolveHashTarget('/constructor')).to.equal(null);
  });
});

describe('settings link target', () => {
  it('names the card or old tab a link points to, and nothing else', () => {
    expect(linkTarget('/sender')).to.equal('sender');
    expect(linkTarget('/mta')).to.equal('mta');
    expect(linkTarget('/basics/some-modal')).to.equal('basics');
    expect(linkTarget('/')).to.equal(null);
    expect(linkTarget('/jane@example.com')).to.equal(null);
    expect(linkTarget('/constructor')).to.equal(null);
  });
});
