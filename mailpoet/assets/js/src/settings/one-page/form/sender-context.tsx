import { createContext, ReactNode, useContext, useMemo, useState } from 'react';
import { MailPoet } from 'mailpoet';
import { useSelector } from 'settings/store/hooks';
import { getSenderStatus, SenderStatus } from './sender-status';

type SenderContextValue = {
  authorizedEmails: string[];
  verifiedDomains: string[];
  partiallyVerifiedDomains: string[];
  addAuthorizedEmail: (email: string) => void;
  addVerifiedDomain: (domain: string) => void;
  // A modal to open on load, from links such as #/basics/authorizedEmailModal.
  showModal?: string;
};

const SenderContext = createContext<SenderContextValue>(null);

// The header badge and the sender field both need to know which addresses
// and domains were authorized, including the ones authorized on this page.
export function SenderProvider({
  showModal,
  children,
}: {
  showModal?: string;
  children: ReactNode;
}) {
  const [authorizedEmails, setAuthorizedEmails] = useState(
    () => window.mailpoet_authorized_emails ?? [],
  );
  const [verifiedDomains, setVerifiedDomains] = useState(
    () => window.mailpoet_verified_sender_domains ?? [],
  );
  const value = useMemo(
    () => ({
      authorizedEmails,
      verifiedDomains,
      partiallyVerifiedDomains:
        window.mailpoet_partially_verified_sender_domains ?? [],
      addAuthorizedEmail: (email: string) =>
        setAuthorizedEmails((emails) => [...emails, email]),
      addVerifiedDomain: (domain: string) =>
        setVerifiedDomains((domains) => [...domains, domain]),
      showModal,
    }),
    [authorizedEmails, verifiedDomains, showModal],
  );
  return (
    <SenderContext.Provider value={value}>{children}</SenderContext.Provider>
  );
}

export function useSenderContext(): SenderContextValue {
  return useContext(SenderContext);
}

export function useSenderStatus(address: string): SenderStatus {
  const isMssActive = useSelector('isMssActive');
  const { authorizedEmails, verifiedDomains } = useSenderContext();
  return getSenderStatus({
    address,
    isMssTheSendingMethod: isMssActive,
    skipAuthorization: !!window.mailpoet_sender_restrictions?.skipAuthorization,
    authorizedEmails,
    verifiedDomains,
    freeMailDomains: MailPoet.freeMailDomains,
  });
}
