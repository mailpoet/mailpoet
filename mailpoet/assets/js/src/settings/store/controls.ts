import { MailPoet } from 'mailpoet';
import { select } from '@wordpress/data';
import { Hooks } from 'wp-js-hooks';
import { STORE_NAME } from './store-name';
import { layoutName } from '../layout';
import { sharesUsageData } from './usage-consent';

export { callApi as CALL_API } from 'common/controls/call-api';

// eslint-disable-next-line @typescript-eslint/naming-convention
export function TRACK_SETTINGS_SAVED({
  changedSettings,
}: {
  changedSettings: string[];
}) {
  const settings = select(STORE_NAME).getSettings();
  if (!sharesUsageData(settings)) {
    return;
  }
  const data = {
    Layout: layoutName(),
    'Changed settings': changedSettings,
    'Sending method type': settings.mta_group || null,
    'Sending frequency (emails)':
      settings.mta_group !== 'mailpoet' &&
      settings.mta &&
      settings.mta.frequency &&
      settings.mta.frequency.emails,
    'Sending frequency (interval)':
      settings.mta_group !== 'mailpoet' &&
      settings.mta &&
      settings.mta.frequency &&
      settings.mta.frequency.interval,
    'Sending provider': settings.mta_group === 'smtp' && settings.smtp_provider,
    'Sign-up confirmation enabled':
      settings.signup_confirmation && settings.signup_confirmation.enabled,
    'Bounce email is present':
      settings.bounce && settings.bounce.address !== '',
    'Newsletter task scheduler method':
      settings.cron_trigger && settings.cron_trigger.method,
  };
  if (MailPoet.isWoocommerceActive) {
    data['WooCommerce email customizer enabled'] =
      settings.woocommerce && settings.woocommerce.use_mailpoet_editor;
  }
  MailPoet.trackEvent('User has saved Settings', data);
}

// eslint-disable-next-line @typescript-eslint/naming-convention
export function REFRESH_HELD_CAMPAIGNS() {
  Hooks.doAction('mailpoet.held_campaigns.refresh');
}

// eslint-disable-next-line @typescript-eslint/naming-convention
export function TRACK_REINSTALLED() {
  MailPoet.trackEvent('User has reinstalled MailPoet via Settings');
}

// eslint-disable-next-line @typescript-eslint/naming-convention
export function TRACK_TEST_EMAIL_SENT(actionData) {
  MailPoet.trackEvent('User has sent a test email from Settings', {
    'Sending was successful': !!actionData.success,
    'Sending method type': actionData.method,
  });
}

// eslint-disable-next-line @typescript-eslint/naming-convention
export function TRACK_UNAUTHORIZED_EMAIL(actionData) {
  if (actionData.meta !== undefined && actionData.meta.invalid_sender_address) {
    MailPoet.trackEvent('Unauthorized email used', {
      'Unauthorized email source': 'settings',
    });
  }
}
