import { setLocaleData } from '@wordpress/i18n';

// We are using "@wordpress/i18n" from our bundle while WordPress initializes
// translation data on the core one — we need to pass the data to our code.
export const registerTranslations = () =>
  setLocaleData(window.wp.i18n.getLocaleData('mailpoet'), 'mailpoet');

// WordPress adds each script's translations right before the script runs.
// Copying them as they arrive also translates strings built at module load.
export const syncTranslations = () => {
  registerTranslations();
  window.wp.i18n.subscribe(registerTranslations);
};
