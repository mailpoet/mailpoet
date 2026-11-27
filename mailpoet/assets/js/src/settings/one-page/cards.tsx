import { ReactNode } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { t } from 'common/functions';
import { useSelector, useSetting } from 'settings/store/hooks';
import { MssStatus } from 'settings/store/types';
import { KeyActivation } from '../pages/key-activation/key-activation';
import { SendWithChoice } from '../pages/send-with/send-with-choice';
import { DefaultSender } from '../pages/basics/default-sender';
import { SubscribeOn } from '../pages/basics/subscribe-on';
import { ManageSubscription } from '../pages/basics/manage-subscription';
import { UnsubscribePage } from '../pages/basics/unsubscribe-page';
import { ReEngagementPage } from '../pages/basics/re-engagement-page';
import { StatsNotifications } from '../pages/basics/stats-notifications';
import { NewSubscriberNotifications } from '../pages/basics/new-subscriber-notifications';
import { Shortcode } from '../pages/basics/shortcode';
import { GdprCompliant } from '../pages/basics/gdpr-compliant';
import { EnableSignupConfirmation } from '../pages/signup-confirmation/enable-signup-confirmation';
import { ConfirmationEmailCustomizer } from '../pages/signup-confirmation/confirmation-email-customizer';
import { EmailSubject } from '../pages/signup-confirmation/email-subject';
import { EmailContent } from '../pages/signup-confirmation/email-content';
import { ConfirmationPage } from '../pages/signup-confirmation/confirmation-page';
import { DeleteUnconfirmedSubscribers } from '../pages/signup-confirmation/delete-unconfirmed-subscribers';
import { EmailCustomizer } from '../pages/woo-commerce/email-customizer';
import { CheckoutOptin } from '../pages/woo-commerce/checkout-optin';
import { SubscribeOldCustomers } from '../pages/woo-commerce/subscribe-old-customers';
import { BounceAddress } from '../pages/advanced/bounce-address';
import { TaskScheduler } from '../pages/advanced/task-scheduler';
import { NonProductionSending } from '../pages/advanced/non-production-sending';
import { Roles } from '../pages/advanced/roles';
import { EngagementTracking } from '../pages/advanced/engagement-tracking';
import { SubscriberChoice } from '../pages/advanced/subscriber-choice';
import { HumanAndMachineOpens } from '../pages/advanced/human-and-machine-opens';
import { Transactional } from '../pages/advanced/transactional';
import { RecalculateSubscriberScore } from '../pages/advanced/recalculate-subscriber-score';
import { InactiveSubscribers } from '../pages/advanced/inactive-subscribers';
import { SendingStatusRetention } from '../pages/advanced/sending-status-retention';
import { SubscriberTimeZoneData } from '../pages/advanced/subscriber-time-zone-data';
import { EmailSharingVisibility } from '../pages/advanced/email-sharing-visibility';
import { ShareData } from '../pages/advanced/share-data';
import { Libs3rdParty } from '../pages/advanced/libs-3rd-party';
import { Captcha } from '../pages/advanced/captcha';
import { CaptchaPage } from '../pages/advanced/captcha-page';
import { CaptchaOnSignup } from '../pages/advanced/captcha-on-signup';
import { Reinstall } from '../pages/advanced/reinstall';
import { Logging } from '../pages/advanced/logging';
import { hasKeyProblem } from './key-status';
import { CardId } from './navigation';

export type CardDefinition = {
  id: CardId;
  title: string;
  description: string;
  Summary?: () => ReactNode;
  Content: (props: { showModal?: string }) => JSX.Element;
};

export type SectionDefinition = {
  id: string;
  title: string;
  cards: CardDefinition[];
};

export function useKeyProblem(): boolean {
  const state = useSelector('getKeyActivationState');
  const [method] = useSetting('mta', 'method');
  return hasKeyProblem({
    isKeyValid: state.isKeyValid,
    mssAccessRestriction: state.mssAccessRestriction,
    premiumAccessRestriction: state.premiumAccessRestriction,
    isMssTheSendingMethod: method === 'MailPoet',
    isMssActiveForKey: state.mssStatus === MssStatus.VALID_MSS_ACTIVE,
  });
}

function onOff(enabled: boolean): string {
  return enabled ? __('On', 'mailpoet') : __('Off', 'mailpoet');
}

function LicenseKeySummary() {
  const { key } = useSelector('getKeyActivationState');
  const keyProblem = useKeyProblem();
  if (keyProblem) {
    return __('Needs attention', 'mailpoet');
  }
  return key ? __('Active', 'mailpoet') : __('Not activated', 'mailpoet');
}

function SendingServiceSummary() {
  const [method] = useSetting('mta', 'method');
  const labels: Record<string, string> = {
    MailPoet: __('MailPoet Sending Service', 'mailpoet'),
    PHPMail: __('Your web host', 'mailpoet'),
    SMTP: 'SMTP',
    AmazonSES: 'Amazon SES',
    SendGrid: 'SendGrid',
  };
  return labels[method] ?? null;
}

function SenderSummary() {
  const [name] = useSetting('sender', 'name');
  const [address] = useSetting('sender', 'address');
  return [name, address].filter(Boolean).join(' · ');
}

function SignupConfirmationSummary() {
  const [enabled] = useSetting('signup_confirmation', 'enabled');
  return onOff(enabled === '1');
}

function SpamProtectionSummary() {
  const [type] = useSetting('captcha', 'type');
  return onOff(!!type);
}

function ListCleanupSummary() {
  const [days] = useSetting('deactivate_subscriber_after_inactive_days');
  const [trackingLevel] = useSetting('tracking', 'level');
  // Without open and click tracking MailPoet can't tell who is inactive.
  if (!days || trackingLevel === 'basic') {
    return __('Off', 'mailpoet');
  }
  const months = Math.round(Number(days) / 30);
  return sprintf(
    // translators: %d is a number of months.
    _n(
      'Inactive after %d month',
      'Inactive after %d months',
      months,
      'mailpoet',
    ),
    months,
  );
}

function TrackingSummary() {
  const [level] = useSetting('tracking', 'level');
  const labels: Record<string, string> = {
    basic: __('Basic tracking', 'mailpoet'),
    partial: __('Partial tracking', 'mailpoet'),
    full: __('Full tracking', 'mailpoet'),
  };
  return labels[level] ?? null;
}

function WooCommerceEmailsSummary() {
  const [enabled] = useSetting('woocommerce', 'use_mailpoet_editor');
  return onOff(enabled === '1');
}

function CheckoutSummary() {
  const [enabled] = useSetting('woocommerce', 'optin_on_checkout', 'enabled');
  return enabled === '1'
    ? __('Opt-in on', 'mailpoet')
    : __('Opt-in off', 'mailpoet');
}

function BackgroundTasksSummary() {
  const [method] = useSetting('cron_trigger', 'method');
  const labels: Record<string, string> = {
    'Action Scheduler': __('Action Scheduler (recommended)', 'mailpoet'),
    WordPress: __('Visitors to your website', 'mailpoet'),
    'Linux Cron': __('Server side cron (Linux cron)', 'mailpoet'),
    Disabled: __('Disabled', 'mailpoet'),
  };
  return labels[method] ?? null;
}

function TroubleshootingSummary() {
  const [logging] = useSetting('logging');
  const labels: Record<string, string> = {
    everything: __('Logging: everything', 'mailpoet'),
    errors: __('Logging: errors only', 'mailpoet'),
    nothing: __('Logging: off', 'mailpoet'),
  };
  return labels[logging] ?? null;
}

function SpamProtectionContent() {
  const [captchaType] = useSetting('captcha', 'type');
  return (
    <>
      <Captcha />
      {captchaType === 'built-in' && <CaptchaPage />}
      <CaptchaOnSignup />
    </>
  );
}

export function getSections(hasWooCommerce: boolean): SectionDefinition[] {
  const sections: SectionDefinition[] = [
    {
      id: 'sending',
      title: __('Sending', 'mailpoet'),
      cards: [
        {
          id: 'license-key',
          title: __('License key', 'mailpoet'),
          description: __(
            'Activates MailPoet Premium and the MailPoet Sending Service.',
            'mailpoet',
          ),
          Summary: LicenseKeySummary,
          Content: () => (
            <KeyActivation
              subscribersCount={window.mailpoet_subscribers_count}
            />
          ),
        },
        {
          id: 'sending-service',
          title: __('Sending service', 'mailpoet'),
          description: __(
            'Choose how MailPoet delivers your emails.',
            'mailpoet',
          ),
          Summary: SendingServiceSummary,
          Content: () => (
            <>
              <SendWithChoice />
              <NonProductionSending />
            </>
          ),
        },
        {
          id: 'sender',
          title: __('Sender', 'mailpoet'),
          description: __(
            'Who your emails come from and where bounces go.',
            'mailpoet',
          ),
          Summary: SenderSummary,
          Content: ({ showModal }) => (
            <>
              <DefaultSender showModal={showModal} />
              <BounceAddress />
            </>
          ),
        },
        {
          id: 'wordpress-emails',
          title: __('WordPress emails', 'mailpoet'),
          description: __(
            'Use the same sending method for password resets, receipts, and other site emails.',
            'mailpoet',
          ),
          Content: () => <Transactional />,
        },
        {
          id: 'emails-to-you',
          title: __('Emails to you', 'mailpoet'),
          description: __(
            'Stats and alerts MailPoet sends to you.',
            'mailpoet',
          ),
          Content: () => (
            <>
              <StatsNotifications />
              <NewSubscriberNotifications />
            </>
          ),
        },
      ],
    },
    {
      id: 'signup',
      title: __('Sign-up & forms', 'mailpoet'),
      cards: [
        {
          id: 'signup-checkboxes',
          title: __('Sign-up checkboxes', 'mailpoet'),
          description: __(
            'Let people subscribe from forms your site already has.',
            'mailpoet',
          ),
          Content: () => (
            <>
              <SubscribeOn
                event="on_comment"
                title={t('subscribeInCommentsTitle')}
                description={t('subscribeInCommentsDescription')}
              />
              <SubscribeOn
                event="on_register"
                title={t('subscribeInRegistrationTitle')}
                description={t('subscribeInRegistrationDescription')}
              />
            </>
          ),
        },
        {
          id: 'signup-confirmation',
          title: __('Sign-up confirmation', 'mailpoet'),
          description: __(
            'Ask new subscribers to confirm by email.',
            'mailpoet',
          ),
          Summary: SignupConfirmationSummary,
          Content: () => (
            <>
              <EnableSignupConfirmation />
              <ConfirmationEmailCustomizer />
              <EmailSubject />
              <EmailContent />
              <ConfirmationPage />
            </>
          ),
        },
        {
          id: 'spam-protection',
          title: __('Spam protection', 'mailpoet'),
          description: __(
            'Unprotected forms are often abused by bots and can hurt your deliverability.',
            'mailpoet',
          ),
          Summary: SpamProtectionSummary,
          Content: SpamProtectionContent,
        },
      ],
    },
    {
      id: 'subscribers',
      title: __('Subscribers', 'mailpoet'),
      cards: [
        {
          id: 'subscription-pages',
          title: __('Subscription pages', 'mailpoet'),
          description: __(
            'Pages your subscribers see when they manage or end their subscription.',
            'mailpoet',
          ),
          Content: () => (
            <>
              <ManageSubscription />
              <UnsubscribePage />
              <ReEngagementPage />
            </>
          ),
        },
        {
          id: 'list-cleanup',
          title: __('List cleanup', 'mailpoet'),
          description: __(
            'Email providers treat mail as spam when it goes unopened for long.',
            'mailpoet',
          ),
          Summary: ListCleanupSummary,
          Content: () => (
            <>
              <InactiveSubscribers />
              <DeleteUnconfirmedSubscribers />
              <RecalculateSubscriberScore />
            </>
          ),
        },
      ],
    },
    {
      id: 'privacy',
      title: __('Privacy & tracking', 'mailpoet'),
      cards: [
        {
          id: 'tracking',
          title: __('Tracking', 'mailpoet'),
          description: __(
            'If you have subscribers in the EU, you need to comply with its data privacy law.',
            'mailpoet',
          ),
          Summary: TrackingSummary,
          Content: () => (
            <>
              <EngagementTracking />
              <SubscriberChoice />
              <HumanAndMachineOpens />
              <SubscriberTimeZoneData />
            </>
          ),
        },
        {
          id: 'sharing',
          title: __('Sharing', 'mailpoet'),
          description: __(
            'What MailPoet shares and loads from other services.',
            'mailpoet',
          ),
          Content: () => (
            <>
              <EmailSharingVisibility />
              <ShareData />
              <Libs3rdParty />
              <GdprCompliant />
            </>
          ),
        },
      ],
    },
  ];

  if (hasWooCommerce) {
    sections.push({
      id: 'woocommerce',
      title: __('WooCommerce', 'mailpoet'),
      cards: [
        {
          id: 'woocommerce-emails',
          title: __('WooCommerce emails', 'mailpoet'),
          description: __(
            'Style your store’s order emails with the MailPoet editor.',
            'mailpoet',
          ),
          Summary: WooCommerceEmailsSummary,
          Content: () => <EmailCustomizer />,
        },
        {
          id: 'checkout',
          title: __('Checkout', 'mailpoet'),
          description: __(
            'Let customers subscribe when they check out.',
            'mailpoet',
          ),
          Summary: CheckoutSummary,
          Content: () => (
            <>
              <CheckoutOptin />
              <SubscribeOldCustomers />
            </>
          ),
        },
      ],
    });
  }

  sections.push({
    id: 'advanced',
    title: __('Advanced', 'mailpoet'),
    cards: [
      {
        id: 'background-tasks',
        title: __('Background tasks', 'mailpoet'),
        description: __('Most sites never need to change these.', 'mailpoet'),
        Summary: BackgroundTasksSummary,
        Content: () => (
          <>
            <TaskScheduler />
            <SendingStatusRetention />
          </>
        ),
      },
      {
        id: 'access',
        title: __('Access', 'mailpoet'),
        description: __(
          'MailPoet uses the free Members plugin to choose which WordPress roles can use which features.',
          'mailpoet',
        ),
        Content: () => <Roles />,
      },
      {
        id: 'shortcodes',
        title: __('Shortcodes', 'mailpoet'),
        description: __(
          'Show your email archive or subscriber count on any page or post.',
          'mailpoet',
        ),
        Content: () => (
          <>
            <Shortcode
              name="mailpoet_archive"
              title={t('archiveShortcodeTitle')}
              description={t('archiveShortcodeDescription')}
            />
            <Shortcode
              name="mailpoet_subscribers_count"
              title={t('subscribersCountShortcodeTitle')}
              description={t('subscribersCountShortcodeDescription')}
            />
          </>
        ),
      },
      {
        id: 'troubleshooting',
        title: __('Troubleshooting', 'mailpoet'),
        description: __(
          'Logs and reset options for when something goes wrong.',
          'mailpoet',
        ),
        Summary: TroubleshootingSummary,
        Content: () => (
          <>
            <Logging />
            <Reinstall />
          </>
        ),
      },
    ],
  });

  return sections;
}
