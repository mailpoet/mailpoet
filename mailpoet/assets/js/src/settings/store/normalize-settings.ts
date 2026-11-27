import _ from 'lodash';
import { t, isTruthy } from 'common';
import { Settings } from './types';

function asString(defaultValue: string) {
  return (value: unknown): string => {
    if (value === undefined) return defaultValue;
    if (!value) return '';
    return `${value}`;
  };
}

function asNonBlankString(defaultValue: string) {
  return (value: unknown): string => {
    const result = asString(defaultValue)(value);
    return result.trim() === '' ? defaultValue : result;
  };
}

function asStringArray(defaultValue: string[]) {
  return (value: unknown): string[] => {
    if (!_.isArray(value)) return defaultValue;
    return value.map(asString(''));
  };
}

function asBoolean<T, F>(trueValue: T, falseValue: F, defaultValue: T | F) {
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  return (value: any): T | F => {
    if (value === undefined) return defaultValue;
    if (value === trueValue || value === falseValue) return value;
    if (value) return trueValue;
    return falseValue;
  };
}

function asEnum(choices: string[], defaultValue: string) {
  return (value: string): string => {
    if (!choices.includes(value)) return defaultValue;
    return value;
  };
}

function asObject<T extends Schema>(schema: T) {
  return (value: unknown): SchemaResult<T> => {
    const object = Object.keys(schema).reduce(
      (result, field) => ({
        [field]: schema[field](value ? (value[field] as string) : undefined),
        ...result,
      }),
      {},
    );
    return object as SchemaResult<T>;
  };
}

function asIs<T>(value: T): T {
  return value;
}

export function normalizeSettings(data: Record<string, unknown>): Settings {
  const text = asString('');
  const disabledCheckbox = asBoolean('1', '0', '0');
  const enabledCheckbox = asBoolean('1', '0', '1');
  const disabledRadio = asBoolean('1', '', '');
  const enabledRadio = asBoolean('1', '', '1');
  const emptyArray = asStringArray([]);
  const smtpServer = asEnum(
    ['server', 'manual', 'AmazonSES', 'SendGrid'],
    'server',
  );
  const accessRestriction = asEnum(
    [
      'email_volume_limit_reached',
      'subscribers_limit_reached',
      'insufficient_privileges',
      null,
    ],
    null,
  );

  const settingsSchema = asObject({
    sender: asObject({ name: text, address: text }),
    reply_to: asObject({ name: text, address: text }),
    bounce: asObject({ address: text }),
    subscribe: asObject({
      on_comment: asObject({
        enabled: disabledCheckbox,
        label: asNonBlankString(t('yesAddMe')),
        segments: emptyArray,
      }),
      on_register: asObject({
        enabled: disabledCheckbox,
        label: asNonBlankString(t('yesAddMe')),
        segments: emptyArray,
      }),
    }),
    subscription: asObject({
      manage_subscription_page_style: asEnum(['classic', 'modern'], 'modern'),
      pages: asObject({
        manage: text,
        unsubscribe: text,
        confirmation: text,
        captcha: text,
        confirm_unsubscribe: text,
      }),
      unsubscribe_survey: asObject({
        enabled: enabledCheckbox,
        allow_other_text: disabledCheckbox,
      }),
      segments: emptyArray,
    }),
    stats_notifications: asObject({
      enabled: enabledCheckbox,
      automated: enabledCheckbox,
      address: text,
    }),
    subscriber_email_notification: asObject({
      enabled: enabledRadio,
      address: text,
    }),
    reEngagement: asObject({
      page: text,
    }),
    cron_trigger: asObject({
      method: asEnum(
        ['WordPress', 'Action Scheduler', 'Linux Cron', 'Disabled'],
        'Action Scheduler',
      ),
    }),
    tracking: asObject({
      level: asEnum(['full', 'partial', 'basic'], 'full'),
      opens: asEnum(['merged', 'separated'], 'merged'),
      consent: asObject({
        subscriber_choice: asEnum(
          ['track_all', 'ask_new', 'ask_all'],
          'track_all',
        ),
      }),
    }),
    send_transactional_emails: disabledRadio,
    allow_sending_in_non_production: disabledRadio,
    deactivate_subscriber_after_inactive_days: asEnum(
      ['', '90', '180', '365', '540'],
      '365',
    ),
    delete_unconfirmed_subscribers_after_days: asEnum(['', '30'], ''),
    sending_status_retention_days: asEnum(['', '30', '60', '90', '180'], ''),
    sending_queue_body_retention_days: asEnum(
      ['', '7', '30', '90', '365'],
      '30',
    ),
    analytics: asObject({ enabled: disabledRadio }),
    collect_subscriber_timezones: asObject({ enabled: enabledRadio }),
    sharing: asObject({
      default_visibility: asEnum(['public', 'private'], 'public'),
    }),
    '3rd_party_libs': asObject({ enabled: disabledRadio }),
    captcha: asObject({
      type: asEnum(
        ['', 'built-in', 'recaptcha', 'recaptcha-invisible', 'turnstile'],
        'built-in',
      ),
      recaptcha_site_token: text,
      recaptcha_secret_token: text,
      recaptcha_invisible_site_token: text,
      recaptcha_invisible_secret_token: text,
      turnstile_site_token: text,
      turnstile_secret_token: text,
      on_register_forms: asObject({
        enabled: disabledRadio,
      }),
    }),
    logging: asEnum(['everything', 'errors', 'nothing'], 'errors'),
    mss_super_sending: asObject({ enabled: disabledRadio }),
    mta_group: asEnum(['mailpoet', 'website', 'smtp'], 'website'),
    mta: asObject({
      method: asEnum(
        ['MailPoet', 'AmazonSES', 'SendGrid', 'PHPMail', 'SMTP'],
        'PHPMail',
      ),
      frequency: asObject({
        emails: asString('25'),
        interval: asString('5'),
      }),
      mailpoet_api_key: text,
      host: text,
      port: text,
      region: asString('us-east-1'),
      access_key: text,
      secret_key: text,
      api_key: text,
      login: text,
      password: text,
      encryption: text,
      authentication: asEnum(['1', '-1'], '1'),
      mailpoet_api_key_state: asObject({
        state: asEnum(
          [
            'valid',
            'invalid',
            'expiring',
            'already_used',
            'check_error',
            'valid_underprivileged',
          ],
          'check_error',
        ),
        data: asObject({
          is_approved: isTruthy,
          expire_at: asIs,
        }),
        code: asIs,
        access_restriction: accessRestriction,
      }),
    }),
    mailpoet_smtp_provider: smtpServer,
    smtp_provider: smtpServer,
    web_host: asString('manual'),
    mailpoet_sending_frequency: asEnum(['auto', 'manual'], 'manual'),
    signup_confirmation: asObject({
      enabled: enabledRadio,
      subject: text,
      body: text,
      use_mailpoet_editor: disabledRadio,
      transactional_email_id: text,
    }),
    woocommerce: asObject({
      use_mailpoet_editor: disabledRadio,
      transactional_email_id: text,
      optin_on_checkout: asObject({
        enabled: enabledRadio,
        segments: emptyArray,
        message: text,
        position: text,
      }),
      accept_cookie_revenue_tracking: asObject({
        set: enabledRadio,
      }),
    }),
    mailpoet_subscribe_old_woocommerce_customers: asObject({
      enabled: disabledCheckbox,
    }),
    premium: asObject({
      premium_key: text,
      premium_key_state: asObject({
        state: asEnum(
          [
            'valid',
            'invalid',
            'expiring',
            'already_used',
            'valid_underprivileged',
            'check_error',
          ],
          'check_error',
        ),
        access_restriction: accessRestriction,
        data: asIs,
      }),
    }),
    authorized_emails_addresses_check: asIs,
    welcome_wizard_current_step: asString(''),
  });
  return settingsSchema(data) as Settings;
}

type Schema = {
  [key: string]: ReturnType<
    | typeof asString
    | typeof asStringArray
    | typeof asBoolean
    | typeof asEnum
    | typeof asObject
  >;
};
type SchemaResult<T extends Schema> = {
  [key in keyof T]: ReturnType<T[key]>;
};
