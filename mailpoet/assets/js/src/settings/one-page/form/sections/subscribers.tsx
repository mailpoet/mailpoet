import { createInterpolateElement } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { useSelector } from 'settings/store/hooks';
import type { Settings } from 'settings/store/types';
import {
  checkboxField,
  choiceField,
  customField,
  indented,
  pageField,
} from '../fields';
import { RecalculateScoresControl } from '../action-controls';
import { ExternalLink, SummaryValue, WithPreview } from '../parts';
import type { SettingsContext, SettingsSection, SummaryProps } from '../types';

const isBasicTracking = (settings: Settings) =>
  settings.tracking.level === 'basic';

const mailpoetPageCode = { code: <code /> };

function ListCleanupValue({ item }: SummaryProps) {
  const days = item.deactivate_subscriber_after_inactive_days;
  // Without open and click tracking MailPoet can't tell who is inactive.
  if (!days || isBasicTracking(item)) {
    return (
      <SummaryValue>{__('Inactive subscribers kept', 'mailpoet')}</SummaryValue>
    );
  }
  const months = Math.round(Number(days) / 30);
  return (
    <SummaryValue>
      {sprintf(
        // translators: %d is a number of months.
        _n(
          'Inactive after %d month',
          'Inactive after %d months',
          months,
          'mailpoet',
        ),
        months,
      )}
    </SummaryValue>
  );
}

// Descriptions are fixed per field, so the notes that depend on the
// tracking level read it themselves.
function useIsBasicTracking(): boolean {
  return isBasicTracking(useSelector('getSettings'));
}

function ReEngagementOffNote() {
  if (!useIsBasicTracking()) {
    return null;
  }
  return (
    <span className="mailpoet-settings-note">
      {__(
        'Re-engagement emails are off while engagement tracking is Basic / None.',
        'mailpoet',
      )}
    </span>
  );
}

function TrackingOffNote() {
  if (!useIsBasicTracking()) {
    return null;
  }
  return (
    <>
      {__(
        'Turned off while engagement tracking is Basic / None, because it can’t tell who’s inactive.',
        'mailpoet',
      )}
    </>
  );
}

export function subscribersSection(context: SettingsContext): SettingsSection {
  return {
    id: 'subscribers',
    label: __('Subscribers', 'mailpoet'),
    cards: [
      {
        id: 'subscription-pages',
        label: __('Subscription pages', 'mailpoet'),
        description: __(
          'Pages your subscribers see when they manage or end their subscription.',
          'mailpoet',
        ),
        fields: [
          pageField(
            'subscription.pages.manage',
            __('Manage subscription page', 'mailpoet'),
            context.pages,
            {
              description: (
                <>
                  {__(
                    'Where the “Manage your subscription” link goes.',
                    'mailpoet',
                  )}{' '}
                  <ExternalLink href="https://kb.mailpoet.com/article/222-customize-your-manage-subscription-page">
                    {__('Customize this page', 'mailpoet')}
                  </ExternalLink>
                  {' · '}
                  <WithPreview
                    id="subscription.pages.manage"
                    preview="manage"
                  />
                </>
              ),
            },
          ),
          choiceField(
            'subscription.manage_subscription_page_style',
            __('Manage subscription page style', 'mailpoet'),
            [
              {
                value: 'modern',
                label: __('Modern', 'mailpoet'),
                description: __(
                  'Yes/No list controls and public list descriptions.',
                  'mailpoet',
                ),
              },
              {
                value: 'classic',
                label: __('Classic', 'mailpoet'),
                description: __(
                  'The previous layout with checkbox list controls.',
                  'mailpoet',
                ),
              },
            ],
          ),
          pageField(
            'subscription.pages.confirm_unsubscribe',
            __('Unsubscribe confirmation page', 'mailpoet'),
            context.pages,
            {
              description: (
                <WithPreview
                  text={createInterpolateElement(
                    __(
                      'Where the “Unsubscribe” link goes. The page must contain the <code>[mailpoet_page]</code> shortcode.',
                      'mailpoet',
                    ),
                    mailpoetPageCode,
                  )}
                  id="subscription.pages.confirm_unsubscribe"
                  preview="confirm_unsubscribe"
                />
              ),
            },
          ),
          pageField(
            'subscription.pages.unsubscribe',
            __('Unsubscribe success page', 'mailpoet'),
            context.pages,
            {
              description: (
                <WithPreview
                  id="subscription.pages.unsubscribe"
                  preview="unsubscribe"
                />
              ),
            },
          ),
          checkboxField(
            'subscription.unsubscribe_survey.enabled',
            __('Ask why they’re unsubscribing', 'mailpoet'),
            { off: '0' },
          ),
          checkboxField(
            'subscription.unsubscribe_survey.allow_other_text',
            __('Show a text field when “Other” is selected', 'mailpoet'),
            {
              off: '0',
              isVisible: (settings) =>
                settings.subscription.unsubscribe_survey.enabled === '1',
            },
          ),
          pageField(
            'reEngagement.page',
            __('Re-engagement page', 'mailpoet'),
            context.pages,
            {
              isDisabled: isBasicTracking,
              description: (
                <>
                  <WithPreview
                    text={__(
                      'Thanks subscribers who come back through a re-engagement email.',
                      'mailpoet',
                    )}
                    id="reEngagement.page"
                    preview="re_engagement"
                  />
                  <ReEngagementOffNote />
                </>
              ),
            },
          ),
        ],
        children: [
          'subscription.pages.manage',
          'subscription.manage_subscription_page_style',
          'subscription.pages.confirm_unsubscribe',
          'subscription.pages.unsubscribe',
          'subscription.unsubscribe_survey.enabled',
          indented('unsubscribe-survey', [
            'subscription.unsubscribe_survey.allow_other_text',
          ]),
          'reEngagement.page',
        ],
      },
      {
        id: 'list-cleanup',
        label: __('List cleanup', 'mailpoet'),
        description: __(
          'Email providers treat mail as spam when it goes unopened for long.',
          'mailpoet',
        ),
        link: {
          href: 'https://kb.mailpoet.com/article/264-inactive-subscribers',
          label: __('About inactive subscribers', 'mailpoet'),
        },
        Value: ListCleanupValue,
        fields: [
          choiceField(
            'deactivate_subscriber_after_inactive_days',
            __('Stop sending to inactive subscribers', 'mailpoet'),
            [
              { value: '', label: __('Never', 'mailpoet') },
              {
                value: '90',
                label: __('After 3 months', 'mailpoet'),
                description: __(
                  'Recommended if you send once a day.',
                  'mailpoet',
                ),
              },
              {
                value: '180',
                label: __('After 6 months', 'mailpoet'),
                description: __(
                  'Recommended if you send at least twice a month.',
                  'mailpoet',
                ),
              },
              {
                value: '365',
                label: __('After 12 months (default)', 'mailpoet'),
              },
              { value: '540', label: __('After 18 months', 'mailpoet') },
            ],
            { isDisabled: isBasicTracking, description: <TrackingOffNote /> },
          ),
          choiceField(
            'delete_unconfirmed_subscribers_after_days',
            __('Delete unconfirmed subscribers', 'mailpoet'),
            [
              { value: '', label: __('Never', 'mailpoet') },
              { value: '30', label: __('After 30 days', 'mailpoet') },
            ],
            {
              description: __(
                'Also applies to existing unconfirmed subscribers. Deleted subscribers can sign up again.',
                'mailpoet',
              ),
            },
          ),
          customField(
            'recalculate-scores',
            __('Recalculate subscriber scores', 'mailpoet'),
            RecalculateScoresControl,
          ),
        ],
        children: [
          'deactivate_subscriber_after_inactive_days',
          'delete_unconfirmed_subscribers_after_days',
          'recalculate-scores',
        ],
      },
    ],
  };
}
