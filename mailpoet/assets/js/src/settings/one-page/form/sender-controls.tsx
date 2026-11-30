import { __ } from '@wordpress/i18n';
import type { DataFormControlProps } from '@wordpress/dataviews';
import { MailPoet } from 'mailpoet';
import { extractEmailDomain } from 'common/functions/extract-email-domain';
import { SenderEmailAddressWarning } from 'common/sender-email-address-warning';
import { useSelector } from 'settings/store/hooks';
import type { Settings } from 'settings/store/types';
import { useSenderContext, useSenderStatus } from './sender-context';
import { StatusBadge, SummaryValue } from './parts';

// Under the From email: whether the Sending Service may send from the
// address, with the existing authorize and authenticate dialogs.
export function SenderStatusControl({ data }: DataFormControlProps<Settings>) {
  const address = data.sender.address;
  const isMssActive = useSelector('isMssActive');
  const status = useSenderStatus(address);
  const {
    verifiedDomains,
    partiallyVerifiedDomains,
    addAuthorizedEmail,
    addVerifiedDomain,
    showModal,
  } = useSenderContext();
  const domain = extractEmailDomain(address);

  // Other sending methods still get the free-mail advice.
  if (!address) {
    return null;
  }
  return (
    <div className="mailpoet-settings-sender-status">
      <SenderEmailAddressWarning
        emailAddress={address}
        mssActive={isMssActive}
        showModal={showModal}
        isEmailAuthorized={status !== 'not-authorized'}
        showSenderDomainWarning={!verifiedDomains.includes(domain)}
        isPartiallyVerifiedDomain={partiallyVerifiedDomains.includes(domain)}
        senderRestrictions={window.mailpoet_sender_restrictions}
        onSuccessfulEmailOrDomainAuthorization={(result) => {
          if (result.type === 'email') {
            addAuthorizedEmail(address);
            MailPoet.trackEvent('MSS in plugin authorize email', {
              'authorized email source': 'settings',
              wasSuccessful: 'yes',
            });
          }
          if (result.type === 'domain') {
            addVerifiedDomain(domain);
            MailPoet.trackEvent('MSS in plugin verify sender domain', {
              'verify sender domain source': 'settings',
              wasSuccessful: 'yes',
            });
          }
        }}
      />
    </div>
  );
}

export function SenderBadge({ item }: { item: Settings }) {
  const status = useSenderStatus(item.sender.address);
  if (status === 'not-authorized') {
    return (
      <StatusBadge intent="high">
        {__('Not authorized', 'mailpoet')}
      </StatusBadge>
    );
  }
  if (status === 'domain-not-authenticated') {
    return (
      <StatusBadge intent="medium">
        {__('Domain not authenticated', 'mailpoet')}
      </StatusBadge>
    );
  }
  return null;
}

export function SenderValue({ item }: { item: Settings }) {
  return (
    <SummaryValue>
      {[item.sender.name, item.sender.address].filter(Boolean).join(' · ')}
    </SummaryValue>
  );
}
