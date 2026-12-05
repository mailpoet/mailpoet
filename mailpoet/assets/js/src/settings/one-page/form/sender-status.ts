import { extractEmailDomain } from 'common/functions/extract-email-domain';

export type SenderStatus = 'not-authorized' | 'domain-not-authenticated' | null;

type SenderInput = {
  address: string;
  isMssTheSendingMethod: boolean;
  skipAuthorization: boolean;
  authorizedEmails: string[];
  verifiedDomains: string[];
  freeMailDomains: string[];
};

// Only the MailPoet Sending Service checks who an email comes from.
export function getSenderStatus(input: SenderInput): SenderStatus {
  if (!input.isMssTheSendingMethod || !input.address) {
    return null;
  }
  const domain = extractEmailDomain(input.address);
  if (input.verifiedDomains.includes(domain)) {
    return null;
  }
  if (
    !input.skipAuthorization &&
    !input.authorizedEmails.includes(input.address)
  ) {
    return 'not-authorized';
  }
  // Shared domains such as gmail.com can't be authenticated.
  if (input.freeMailDomains.includes(domain)) {
    return null;
  }
  return 'domain-not-authenticated';
}
