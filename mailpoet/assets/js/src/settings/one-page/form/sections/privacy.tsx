import { __ } from '@wordpress/i18n';
import { t } from 'common/functions/t';
import { useSelector } from 'settings/store/hooks';
import { checkboxField, choiceField } from '../fields';
import { ExternalLink, SummaryValue, WithLink } from '../parts';
import type { SettingsSection, SummaryProps } from '../types';

function TrackingValue({ item }: SummaryProps) {
  const labels = {
    basic: __('Basic tracking', 'mailpoet'),
    partial: __('Partial tracking', 'mailpoet'),
    full: __('Full tracking', 'mailpoet'),
  };
  return <SummaryValue>{labels[item.tracking.level]}</SummaryValue>;
}

function BasicTrackingNote() {
  const settings = useSelector('getSettings');
  if (settings.tracking.level !== 'basic') {
    return null;
  }
  return (
    <>
      {__(
        'Saving turns off re-engagement emails and inactive-subscriber handling.',
        'mailpoet',
      )}
    </>
  );
}

export function privacySection(): SettingsSection {
  return {
    id: 'privacy',
    label: __('Privacy & tracking', 'mailpoet'),
    cards: [
      {
        id: 'tracking',
        label: __('Tracking', 'mailpoet'),
        description: (
          <>
            {__(
              'If you have subscribers in the EU, you need to comply with its data privacy law.',
              'mailpoet',
            )}{' '}
            <ExternalLink href="https://kb.mailpoet.com/article/246-guide-to-conform-to-gdpr">
              {__('Read our GDPR guide', 'mailpoet')}
            </ExternalLink>
          </>
        ),
        Value: TrackingValue,
        fields: [
          choiceField(
            'tracking.level',
            __('Engagement tracking', 'mailpoet'),
            [
              {
                value: 'basic',
                label: __('Basic / None', 'mailpoet'),
                description: __(
                  'Only use data your site already has. No email engagement or cookie tracking, and no re-engagement emails.',
                  'mailpoet',
                ),
              },
              {
                value: 'partial',
                label: __('Partial', 'mailpoet'),
                description: __(
                  'Also track opens and clicks. No cookie-based tracking.',
                  'mailpoet',
                ),
              },
              {
                value: 'full',
                label: __('Full', 'mailpoet'),
                description: __(
                  'Also use browser cookies for better site and email engagement tracking and abandoned cart emails.',
                  'mailpoet',
                ),
              },
            ],
            { description: <BasicTrackingNote /> },
          ),
          choiceField(
            'tracking.consent.subscriber_choice',
            __('Subscriber choice', 'mailpoet'),
            [
              {
                value: 'track_all',
                label: __('Track everyone, don’t ask', 'mailpoet'),
                description: __(
                  'Subscribers see no tracking controls. This is how MailPoet works today.',
                  'mailpoet',
                ),
              },
              {
                value: 'ask_new',
                label: __('Ask new subscribers', 'mailpoet'),
                description: t('subscriberChoiceAskNewDescription'),
              },
              {
                value: 'ask_all',
                label: __('Ask everyone', 'mailpoet'),
                description: t('subscriberChoiceAskAllDescription'),
              },
            ],
            {
              isVisible: (settings) => settings.tracking.level !== 'basic',
              description: (
                <WithLink
                  text={__(
                    'Let subscribers decide whether their opens and clicks are measured. Applies to Partial and Full tracking.',
                    'mailpoet',
                  )}
                  href="https://kb.mailpoet.com/article/how-to-let-subscribers-opt-out-of-email-open-and-click-tracking"
                />
              ),
            },
          ),
          choiceField(
            'tracking.opens',
            __('Human and machine opens', 'mailpoet'),
            [
              {
                value: 'merged',
                label: __('Merged', 'mailpoet'),
                description: __(
                  'Both count as total opens, like other email marketing tools.',
                  'mailpoet',
                ),
              },
              {
                value: 'separated',
                label: __('Separated', 'mailpoet'),
                description: __(
                  'Only human opens count. More accurate, but numbers tend to be lower.',
                  'mailpoet',
                ),
              },
            ],
          ),
          checkboxField(
            'collect_subscriber_timezones.enabled',
            __('Collect subscribers’ time zones', 'mailpoet'),
            {
              description: __(
                'Collected from MailPoet forms, to send newsletters at each subscriber’s local time.',
                'mailpoet',
              ),
            },
          ),
        ],
        children: [
          'tracking.level',
          'tracking.consent.subscriber_choice',
          'tracking.opens',
          'collect_subscriber_timezones.enabled',
        ],
      },
      {
        id: 'sharing',
        label: __('Sharing', 'mailpoet'),
        description: __(
          'What MailPoet shares and loads from other services.',
          'mailpoet',
        ),
        fields: [
          choiceField(
            'sharing.default_visibility',
            __('Default email sharing visibility', 'mailpoet'),
            [
              { value: 'public', label: __('Public', 'mailpoet') },
              { value: 'private', label: __('Private', 'mailpoet') },
            ],
            {
              description: __(
                'For sent emails without their own visibility setting. New emails start with this too.',
                'mailpoet',
              ),
            },
          ),
          checkboxField(
            'analytics.enabled',
            __('Share anonymous data', 'mailpoet'),
            {
              description: (
                <WithLink
                  text={__('Help us improve MailPoet.', 'mailpoet')}
                  href="https://kb.mailpoet.com/article/130-sharing-your-data-with-us"
                />
              ),
            },
          ),
          checkboxField(
            '3rd_party_libs.enabled',
            __('Load 3rd-party libraries', 'mailpoet'),
            {
              description: (
                <WithLink
                  text={__(
                    'For example Google Fonts in the editors, and WordPress.com for help.',
                    'mailpoet',
                  )}
                  href="https://kb.mailpoet.com/article/338-enabledisable-3rd-party-libraries"
                />
              ),
            },
          ),
        ],
        children: [
          'sharing.default_visibility',
          'analytics.enabled',
          '3rd_party_libs.enabled',
        ],
      },
    ],
  };
}
