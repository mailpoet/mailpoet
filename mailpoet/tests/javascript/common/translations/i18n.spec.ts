import { __, createI18n, setLocaleData } from '@wordpress/i18n';
import { syncTranslations } from '../../../../assets/js/src/common/translations/i18n';

describe('syncTranslations', () => {
  const originalWindow = (global as { window?: unknown }).window;

  afterEach(() => {
    (global as { window?: unknown }).window = originalWindow;
    setLocaleData({ '': {} }, 'mailpoet');
  });

  it('passes translations that WordPress adds later to our bundled i18n', () => {
    const core = createI18n();
    (global as { window?: unknown }).window = { wp: { i18n: core } };

    syncTranslations();
    // WordPress adds a script's translations right before the script runs.
    core.setLocaleData({ cart: ['Warenkorb'] }, 'mailpoet');

    expect(__('cart', 'mailpoet')).to.equal('Warenkorb');
  });
});
