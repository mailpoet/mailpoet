import { extractEmailDomain, isEmail } from 'common/functions';
import { MailPoet } from 'mailpoet';
import { isSenderAuthorizationEnforced } from '../shared/sender-domain-authentication';
import { UseSenderFields } from '../shared/use-sender-fields';

export function isFreeMailSenderAddress(address: string): boolean {
  return (
    isEmail(address) &&
    MailPoet.freeMailDomains.indexOf(extractEmailDomain(address)) > -1
  );
}

// Resolves which sender-authorization warnings apply. Free-mail domains are
// covered by FreeMailSenderNotice instead.
export function getSenderAuthorizationState(senderFields: UseSenderFields): {
  showEmailAuthorization: boolean;
  showDomainWarning: boolean;
} {
  const { senderAddress, isSenderAddressAuthorized, showSenderDomainWarning } =
    senderFields;

  const isEnforced = isSenderAuthorizationEnforced() && Boolean(senderAddress);

  return {
    showEmailAuthorization: isEnforced && !isSenderAddressAuthorized,
    showDomainWarning:
      isEnforced &&
      isSenderAddressAuthorized &&
      showSenderDomainWarning &&
      !isFreeMailSenderAddress(senderAddress),
  };
}

export function hasSenderAuthorizationIssue(
  senderFields: UseSenderFields,
): boolean {
  const { showEmailAuthorization, showDomainWarning } =
    getSenderAuthorizationState(senderFields);
  return showEmailAuthorization || showDomainWarning;
}
