import { __, sprintf } from '@wordpress/i18n';
import { MailPoet } from 'mailpoet';
import { extractEmailDomain } from 'common/functions/extract-email-domain';
import type { Settings } from 'settings/store/types';
import {
  checkboxField,
  choiceField,
  customField,
  group,
  indented,
  row,
  textField,
} from '../fields';
import { LicenseBadge, LicenseKeyControl } from '../license';
import { SummaryValue, WithLink } from '../parts';
import {
  SenderBadge,
  SenderStatusControl,
  SenderValue,
} from '../sender-controls';
import {
  CustomSpeed,
  intervalLabel,
  RecommendedSpeed,
  SendWithControl,
  SpfNotice,
  TestEmailControl,
} from '../sending-controls';
import { sendingMethodFromProvider } from '../sending-method';
import type { MethodForm } from '../method-dialog';
import type { SettingsContext, SettingsSection, SummaryProps } from '../types';

function providerLabels(): Record<Settings['smtp_provider'], string> {
  return {
    server: __('Your web host', 'mailpoet'),
    manual: 'SMTP',
    AmazonSES: 'Amazon SES',
    SendGrid: 'SendGrid',
  };
}

function SendingServiceValue({ item }: SummaryProps) {
  return (
    <SummaryValue>
      {item.mta.method === 'MailPoet'
        ? __('MailPoet Sending Service', 'mailpoet')
        : providerLabels()[item.smtp_provider]}
    </SummaryValue>
  );
}

const isProvider =
  (...providers: Settings['smtp_provider'][]) =>
  (settings: Settings) =>
    providers.includes(settings.smtp_provider);

function sendingMethodFields(context: SettingsContext) {
  const labels = providerLabels();
  return [
    {
      ...choiceField(
        'smtp_provider',
        __('Method', 'mailpoet'),
        (['server', 'manual', 'AmazonSES', 'SendGrid'] as const).map(
          (value) => ({ value, label: labels[value] }),
        ),
        { control: 'select' },
      ),
      setValue: ({ value }) => ({
        smtp_provider: value as Settings['smtp_provider'],
        ...sendingMethodFromProvider(value as Settings['smtp_provider']),
      }),
    },
    choiceField(
      'web_host',
      __('Your web host', 'mailpoet'),
      Object.entries(context.webHosts).map(([value, host]) => ({
        value,
        label: host.name,
      })),
      {
        control: 'select',
        description: __('Picks a sending speed your host allows.', 'mailpoet'),
        isVisible: isProvider('server'),
      },
    ),
    textField('mta.host', __('SMTP hostname', 'mailpoet'), {
      placeholder: 'smtp.example.com',
      isVisible: isProvider('manual'),
      required: true,
    }),
    textField('mta.port', __('Port', 'mailpoet'), {
      placeholder: '587',
      isVisible: isProvider('manual'),
      required: true,
    }),
    choiceField(
      'mta.encryption',
      __('Secure connection', 'mailpoet'),
      [
        { value: '', label: __('None', 'mailpoet') },
        { value: 'ssl', label: 'SSL/TLS' },
        { value: 'tls', label: 'STARTTLS' },
      ],
      { control: 'select', isVisible: isProvider('manual') },
    ),
    checkboxField('mta.authentication', __('Requires login', 'mailpoet'), {
      on: '1',
      off: '-1',
      isVisible: isProvider('manual'),
    }),
    textField('mta.login', __('Login', 'mailpoet'), {
      isVisible: (settings) =>
        settings.smtp_provider === 'manual' &&
        settings.mta.authentication === '1',
    }),
    textField('mta.password', __('Password', 'mailpoet'), {
      type: 'password',
      isVisible: (settings) =>
        settings.smtp_provider === 'manual' &&
        settings.mta.authentication === '1',
    }),
    choiceField(
      'mta.region',
      __('Region', 'mailpoet'),
      Object.entries(context.hosts.smtp.AmazonSES.regions).map(
        ([label, value]) => ({ value, label }),
      ),
      { control: 'select', isVisible: isProvider('AmazonSES') },
    ),
    textField('mta.access_key', __('Access key', 'mailpoet'), {
      type: 'password',
      isVisible: isProvider('AmazonSES'),
      required: true,
    }),
    textField('mta.secret_key', __('Secret key', 'mailpoet'), {
      type: 'password',
      isVisible: isProvider('AmazonSES'),
      required: true,
    }),
    textField('mta.api_key', __('API key', 'mailpoet'), {
      type: 'password',
      isVisible: isProvider('SendGrid'),
      required: true,
    }),
    choiceField(
      'mailpoet_sending_frequency',
      __('Sending speed', 'mailpoet'),
      [
        { value: 'auto', label: __('Recommended', 'mailpoet') },
        { value: 'manual', label: __('Set my own', 'mailpoet') },
      ],
      {
        description: __(
          'Sending too fast can get your emails blocked by your host or provider.',
          'mailpoet',
        ),
      },
    ),
    customField(
      'sending-speed-recommended',
      __('Recommended sending speed', 'mailpoet'),
      RecommendedSpeed,
      {
        isVisible: (settings) => settings.mailpoet_sending_frequency === 'auto',
      },
    ),
    {
      ...textField('mta.frequency.emails', __('Emails', 'mailpoet'), {
        type: 'integer',
        isVisible: (settings) =>
          settings.mailpoet_sending_frequency === 'manual',
      }),
      isValid: { required: true, min: 1, max: 1000 },
      getValue: ({ item }) => Number(item.mta.frequency.emails) || undefined,
      setValue: ({ value }) => ({
        mta: { frequency: { emails: value ? `${value}` : '' } },
      }),
    },
    choiceField(
      'mta.frequency.interval',
      __('Every', 'mailpoet'),
      [1, 2, 5, 10, 15, 30].map((minutes) => ({
        value: `${minutes}`,
        label:
          minutes === 5
            ? sprintf(
                // translators: %s is a time span such as "every 5 minutes".
                __('%s (recommended)', 'mailpoet'),
                intervalLabel(minutes),
              )
            : intervalLabel(minutes),
      })),
      {
        control: 'select',
        isVisible: (settings) =>
          settings.mailpoet_sending_frequency === 'manual',
      },
    ),
    customField(
      'sending-speed-custom',
      __('Your sending speed', 'mailpoet'),
      CustomSpeed,
      {
        isVisible: (settings) =>
          settings.mailpoet_sending_frequency === 'manual',
      },
    ),
    customField(
      'sending-method-test',
      __('Test the sending method', 'mailpoet'),
      TestEmailControl,
    ),
    customField('sending-method-spf', __('SPF', 'mailpoet'), SpfNotice),
  ];
}

export function sendingSection(context: SettingsContext): SettingsSection {
  const methodForm: MethodForm = {
    fields: sendingMethodFields(context),
    form: {
      fields: [
        'smtp_provider',
        'web_host',
        'mta.host',
        'mta.port',
        'mta.encryption',
        'mta.authentication',
        indented('smtp-login', ['mta.login', 'mta.password']),
        'mta.region',
        'mta.access_key',
        'mta.secret_key',
        'mta.api_key',
        'mailpoet_sending_frequency',
        'sending-speed-recommended',
        indented('sending-speed-own', [
          row('sending-speed-own-row', [
            'mta.frequency.emails',
            'mta.frequency.interval',
          ]),
          'sending-speed-custom',
        ]),
        'sending-method-test',
        'sending-method-spf',
      ],
    },
  };
  return {
    id: 'sending',
    label: __('Sending', 'mailpoet'),
    cards: [
      {
        id: 'license-key',
        label: __('License key', 'mailpoet'),
        description: __(
          'Activates MailPoet Premium and the MailPoet Sending Service.',
          'mailpoet',
        ),
        Status: LicenseBadge,
        fields: [
          customField(
            'license-key-input',
            __('Activation key', 'mailpoet'),
            LicenseKeyControl,
          ),
        ],
        children: ['license-key-input'],
      },
      {
        id: 'sending-service',
        label: __('Sending service', 'mailpoet'),
        description: __(
          'Choose how MailPoet delivers your emails.',
          'mailpoet',
        ),
        Value: SendingServiceValue,
        fields: [
          customField('send-with', __('Send with', 'mailpoet'), (props) => (
            <SendWithControl {...props} methodForm={methodForm} />
          )),
          checkboxField(
            'mss_super_sending.enabled',
            __('Super Sending', 'mailpoet'),
            {
              description: __(
                'Send to large lists in a fraction of the time, even on regular hosting.',
                'mailpoet',
              ),
              isVisible: (settings) => settings.mta.method === 'MailPoet',
            },
          ),
          checkboxField(
            'allow_sending_in_non_production',
            __('Allow sending on this site', 'mailpoet'),
            {
              description: sprintf(
                // translators: %s is the WordPress environment type, for example "staging" or "local"
                __(
                  'WordPress reports this site’s type as %s, so MailPoet doesn’t send newsletters, post notifications or automation emails. Everything waiting in the queue goes out once sending is turned on. Turn this on only if this is your live site.',
                  'mailpoet',
                ),
                context.environmentType,
              ),
              isVisible: () => context.environmentType !== 'production',
            },
          ),
        ],
        children: [
          'send-with',
          'mss_super_sending.enabled',
          'allow_sending_in_non_production',
        ],
      },
      {
        id: 'sender',
        label: __('Sender', 'mailpoet'),
        description: __(
          'Who your emails come from and where bounces go.',
          'mailpoet',
        ),
        Status: SenderBadge,
        Value: SenderValue,
        fields: [
          textField('sender.name', __('From name', 'mailpoet'), {
            placeholder: __('Your name', 'mailpoet'),
          }),
          textField('sender.address', __('From email', 'mailpoet'), {
            type: 'email',
            placeholder: 'from@mydomain.com',
            lowercase: true,
          }),
          customField(
            'sender-status',
            __('Sender status', 'mailpoet'),
            SenderStatusControl,
            // The Sending Service checks the sender; every method gets
            // advice for free-mail addresses such as gmail.com.
            {
              isVisible: (settings) =>
                settings.mta.method === 'MailPoet' ||
                MailPoet.freeMailDomains.includes(
                  extractEmailDomain(settings.sender.address),
                ),
            },
          ),
          textField('reply_to.name', __('Reply-to name', 'mailpoet'), {
            placeholder: __('Your name', 'mailpoet'),
          }),
          textField('reply_to.address', __('Reply-to email', 'mailpoet'), {
            type: 'email',
            placeholder: 'reply_to@mydomain.com',
            lowercase: true,
          }),
          textField('bounce.address', __('Bounce email address', 'mailpoet'), {
            type: 'email',
            placeholder: 'bounce@mydomain.com',
            lowercase: true,
            description: (
              <WithLink
                text={__(
                  'Your bounced emails will be sent to this address.',
                  'mailpoet',
                )}
                href="https://kb.mailpoet.com/article/180-bounce-management-in-mailpoet-3"
              />
            ),
          }),
        ],
        children: [
          row('sender-from', ['sender.name', 'sender.address']),
          'sender-status',
          row('sender-reply-to', ['reply_to.name', 'reply_to.address']),
          'bounce.address',
        ],
      },
      {
        id: 'wordpress-emails',
        label: __('WordPress emails', 'mailpoet'),
        description: __(
          'Use the same sending method for password resets, receipts, and other site emails.',
          'mailpoet',
        ),
        link: {
          href: 'https://kb.mailpoet.com/article/292-choose-how-to-send-your-wordpress-websites-emails',
          label: __('How to send your site’s emails', 'mailpoet'),
        },
        fields: [
          choiceField(
            'send_transactional_emails',
            __('Email delivery service', 'mailpoet'),
            [
              {
                value: '1',
                label: __('The current sending method', 'mailpoet'),
                description: __(
                  'Attachments, CC, BCC and multiple TO aren’t supported.',
                  'mailpoet',
                ),
              },
              {
                value: '',
                label: __(
                  'The default WordPress sending method (default)',
                  'mailpoet',
                ),
              },
            ],
          ),
        ],
        children: ['send_transactional_emails'],
      },
      {
        id: 'emails-to-you',
        label: __('Emails to you', 'mailpoet'),
        description: __('Stats and alerts MailPoet sends to you.', 'mailpoet'),
        fields: [
          textField(
            'stats_notifications.address',
            __('Send stats to', 'mailpoet'),
            {
              type: 'email',
              placeholder: 'me@mydomain.com',
              lowercase: true,
              description: __(
                'Newsletter stats arrive 24 hours after sending; Welcome and WooCommerce email stats every first Monday of the month.',
                'mailpoet',
              ),
              required: true,
              // Asked only once a stats email is chosen.
              isVisible: (settings) =>
                settings.stats_notifications.enabled === '1' ||
                settings.stats_notifications.automated === '1',
            },
          ),
          checkboxField(
            'stats_notifications.enabled',
            __('Newsletters and Post Notifications', 'mailpoet'),
            { off: '0' },
          ),
          checkboxField(
            'stats_notifications.automated',
            __('Welcome Emails and WooCommerce emails', 'mailpoet'),
            { off: '0' },
          ),
          checkboxField(
            'subscriber_email_notification.enabled',
            __('When someone subscribes', 'mailpoet'),
          ),
          textField(
            'subscriber_email_notification.address',
            __('Send notifications to', 'mailpoet'),
            {
              type: 'email',
              placeholder: 'me@mydomain.com',
              lowercase: true,
              required: true,
              isVisible: (settings) =>
                settings.subscriber_email_notification.enabled === '1',
            },
          ),
        ],
        children: [
          // Both groups: what you get first, then where it goes.
          group('stats-notifications', __('Stats notifications', 'mailpoet'), [
            'stats_notifications.enabled',
            'stats_notifications.automated',
            indented('stats-notifications-address', [
              'stats_notifications.address',
            ]),
          ]),
          group(
            'new-subscriber-notifications',
            __('New subscriber notifications', 'mailpoet'),
            [
              'subscriber_email_notification.enabled',
              indented('new-subscriber-notifications-address', [
                'subscriber_email_notification.address',
              ]),
            ],
          ),
        ],
      },
    ],
  };
}
