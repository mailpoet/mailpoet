import { initialOpenCards } from '../../../assets/js/src/settings/one-page/form/open-cards';

describe('cards open on load', () => {
  it('keeps every card closed when nothing needs attention', () => {
    expect([
      ...initialOpenCards({
        keyProblem: false,
        senderNotAuthorized: false,
        target: null,
      }),
    ]).to.deep.equal([]);
  });

  it('opens the License key card when the key has a problem', () => {
    expect([
      ...initialOpenCards({
        keyProblem: true,
        senderNotAuthorized: false,
        target: null,
      }),
    ]).to.deep.equal(['license-key']);
  });

  it('opens the Sender card when MailPoet may not send from the address', () => {
    expect([
      ...initialOpenCards({
        keyProblem: false,
        senderNotAuthorized: true,
        target: null,
      }),
    ]).to.deep.equal(['sender']);
  });

  it('opens the cards an old tab link points to', () => {
    expect([
      ...initialOpenCards({
        keyProblem: false,
        senderNotAuthorized: false,
        target: {
          scrollTo: 'woocommerce-emails',
          open: ['woocommerce-emails', 'checkout'],
        },
      }),
    ]).to.deep.equal(['woocommerce-emails', 'checkout']);
  });
});
