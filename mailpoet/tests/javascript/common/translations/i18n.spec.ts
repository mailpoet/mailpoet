import { __, createI18n, resetLocaleData } from '@wordpress/i18n';
import { syncTranslations } from '../../../../assets/js/src/common/translations/i18n';

describe('syncTranslations', () => {
  const originalWindow = (global as { window?: unknown }).window;
  let core: ReturnType<typeof createI18n>;

  beforeEach(() => {
    core = createI18n();
    (global as { window?: unknown }).window = { wp: { i18n: core } };
  });

  afterEach(() => {
    (global as { window?: unknown }).window = originalWindow;
    resetLocaleData(undefined, 'mailpoet');
  });

  it('passes translations that WordPress already added to our bundled i18n', () => {
    core.setLocaleData({ list: ['Liste'] }, 'mailpoet');

    syncTranslations();

    expect(__('list', 'mailpoet')).to.equal('Liste');
  });

  it('passes translations that WordPress adds later to our bundled i18n', () => {
    syncTranslations();
    // WordPress adds a script's translations right before the script runs.
    core.setLocaleData({ cart: ['Warenkorb'] }, 'mailpoet');

    expect(__('cart', 'mailpoet')).to.equal('Warenkorb');
  });
});
