import { __, sprintf } from '@wordpress/i18n';
import { useState } from '@wordpress/element';
import { useDispatch } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';
import { Notice } from '@wordpress/ui';
import { extractEmailDomain } from 'common/functions';
import { AuthorizeSenderEmailAndDomainModal } from 'common/authorize-sender-email-and-domain-modal';
import {
  canAuthenticateSenderDomain,
  getRecommendedSender,
  getSuggestedSender,
} from '../shared/sender-domain-authentication';
import { UseSenderFields } from '../shared/use-sender-fields';
import {
  getSenderAuthorizationState,
  isFreeMailSenderAddress,
} from './sender-notice-utils';

const FREE_MAIL_KB_URL =
  'https://kb.mailpoet.com/article/259-your-from-address-cannot-be-yahoo-com-gmail-com-outlook-com';

type Props = {
  senderFields: UseSenderFields;
};

const storeDomain = window.location.hostname.replace('www.', '');
const suggestedSender = getSuggestedSender(storeDomain);

function getProviderName(domain: string): string {
  const [label] = domain.split('.');
  if (!label) {
    return domain;
  }
  return label.charAt(0).toUpperCase() + label.slice(1);
}

export function FreeMailSenderNotice({
  senderFields,
}: Props): JSX.Element | null {
  const [isDismissed, setIsDismissed] = useState(false);
  const [isDomainModalOpen, setIsDomainModalOpen] = useState(false);
  const { createSuccessNotice } = useDispatch(noticesStore);
  const {
    senderAddress,
    isAuthorizedDomainRequired,
    setSenderAddress,
    setReplyToAddress,
  } = senderFields;

  const isFreeMailSender = isFreeMailSenderAddress(senderAddress);
  // While the sender email still needs authorization, show only the authorization notice.
  // The free-mail notice appears once the address is authorized.
  const { showEmailAuthorization } = getSenderAuthorizationState(senderFields);

  if (!isFreeMailSender || isDismissed || showEmailAuthorization) {
    return null;
  }

  const recommendedSender = getRecommendedSender(
    storeDomain,
    isAuthorizedDomainRequired,
  );
  const providerName = getProviderName(extractEmailDomain(senderAddress));

  const handleUseRecommendedSender = () => {
    if (!recommendedSender) {
      return;
    }
    // Keep the current free-mail address reachable as Reply-to and switch the
    // From address to the recommended sender.
    setReplyToAddress(senderAddress);
    setSenderAddress(recommendedSender);
    void createSuccessNotice(__('Sender email address updated.', 'mailpoet'), {
      type: 'snackbar',
    });
  };

  const handleKeepCurrentSender = (
    event: React.MouseEvent<HTMLAnchorElement>,
  ) => {
    event.preventDefault();
    setIsDismissed(true);
  };

  return (
    <>
      <Notice.Root intent="warning">
        <Notice.Title>
          {isAuthorizedDomainRequired
            ? __('Update sender email', 'mailpoet')
            : __('Subscribers may miss this email', 'mailpoet')}
        </Notice.Title>
        <Notice.Description>
          {sprintf(
            isAuthorizedDomainRequired
              ? /* translators: %1$s is the sender email provider name, e.g. "Gmail". %2$s is an email address on the site's domain, e.g. "contact@example.com". "Reply-to" is the name of a field below this text. */
                __(
                  'MailPoet can’t send this email from %1$s addresses, because inboxes can’t confirm that you sent it. Use an address on your site’s domain, such as %2$s, and keep your %1$s address as Reply-to.',
                  'mailpoet',
                )
              : /* translators: %1$s is the sender email provider name, e.g. "Gmail". %2$s is an email address on the site's domain, e.g. "contact@example.com". "Reply-to" is the name of a field below this text. */
                __(
                  'Emails from %1$s addresses are more likely to land in spam, because inboxes can’t confirm that you sent them. Use an address on your site’s domain, such as %2$s, and keep your %1$s address as Reply-to.',
                  'mailpoet',
                ),
            providerName,
            recommendedSender ?? suggestedSender,
          )}
        </Notice.Description>
        <Notice.Actions>
          {recommendedSender && (
            <Notice.ActionButton onClick={handleUseRecommendedSender}>
              {__('Use recommended sender', 'mailpoet')}
            </Notice.ActionButton>
          )}
          {canAuthenticateSenderDomain(storeDomain) && (
            <Notice.ActionButton
              variant={recommendedSender ? 'outline' : 'solid'}
              onClick={() => setIsDomainModalOpen(true)}
            >
              {__('Authenticate domain', 'mailpoet')}
            </Notice.ActionButton>
          )}
          {!isAuthorizedDomainRequired && (
            <Notice.ActionLink href="#" onClick={handleKeepCurrentSender}>
              {__('Keep current sender', 'mailpoet')}
            </Notice.ActionLink>
          )}
          <Notice.ActionLink href={FREE_MAIL_KB_URL} openInNewTab>
            {__('Learn more', 'mailpoet')}
          </Notice.ActionLink>
        </Notice.Actions>
      </Notice.Root>

      {isDomainModalOpen && (
        <AuthorizeSenderEmailAndDomainModal
          senderEmail={suggestedSender}
          onRequestClose={() => setIsDomainModalOpen(false)}
          showSenderEmailTab={false}
          showSenderDomainTab
          initialTab="sender_domain"
          onSuccessAction={senderFields.handleSuccessfulAuthorization}
        />
      )}
    </>
  );
}
