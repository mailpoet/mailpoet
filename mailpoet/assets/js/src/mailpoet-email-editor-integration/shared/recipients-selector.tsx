import {
  FormTokenField,
  RadioControl,
  Spinner,
  Tooltip,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import type { RecipientType, UseRecipients } from './use-recipients';

export function RecipientsSelector({
  recipients,
}: {
  recipients: UseRecipients;
}) {
  const {
    isLoadingSegments,
    recipientType,
    handleRecipientTypeChange,
    segments,
    selectedSegments,
    setSelectedSegments,
    recipientCount,
    isLoadingRecipientCount,
    recipientCountFailed,
  } = recipients;

  if (isLoadingSegments) {
    return <Spinner />;
  }

  let recipientCountContent: JSX.Element | string;
  if (isLoadingRecipientCount) {
    recipientCountContent = (
      <Spinner className="mailpoet-status-panel__recipients-loader" />
    );
  } else if (recipientCountFailed) {
    recipientCountContent = (
      <Tooltip
        text={__(
          "We couldn't calculate the number of recipients. You can still send this email.",
          'mailpoet',
        )}
      >
        <span>{__('Unavailable', 'mailpoet')}</span>
      </Tooltip>
    );
  } else {
    recipientCountContent = (recipientCount ?? 0).toLocaleString();
  }

  return (
    <>
      <RadioControl
        selected={recipientType}
        options={[
          {
            label:
              // translators: Option to send the email to everyone subscribed, not only to chosen lists.
              __('Send to all subscribers', 'mailpoet'),
            value: 'all_subscribers',
          },
          {
            label:
              // translators: Option to send the email only to the lists and segments picked below.
              __('Send to a segment', 'mailpoet'),
            value: 'segment',
          },
        ]}
        onChange={(value) => handleRecipientTypeChange(value as RecipientType)}
      />

      <div className="mailpoet-status-panel__recipients-segments">
        {recipientType === 'segment' && (
          <FormTokenField
            label={__('Select list(s) and segment(s)', 'mailpoet')}
            value={selectedSegments.map((segment) => segment.name)}
            suggestions={segments.map((segment) => segment.name)}
            onChange={setSelectedSegments}
            __experimentalExpandOnFocus
            __experimentalAutoSelectFirstMatch
            __experimentalShowHowTo={false}
          />
        )}
        <div className="mailpoet-status-panel__recipients-total-count">
          {__('Total recipients: ', 'mailpoet')} {recipientCountContent}
        </div>
      </div>
    </>
  );
}
