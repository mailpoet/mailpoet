import {
  createContext,
  ReactNode,
  useContext,
  useMemo,
  useRef,
  useState,
} from 'react';
import { union } from 'lodash';
import { MailPoet } from 'mailpoet';
import { useSelector } from 'settings/store/hooks';
import { getSenderStatus, SenderStatus } from './sender-status';

type SenderContextValue = {
  authorizedEmails: string[];
  verifiedDomains: string[];
  partiallyVerifiedDomains: string[];
  addAuthorizedEmail: (email: string) => void;
  addVerifiedDomain: (domain: string) => void;
  // Reads them again from the server, after a new key changed them.
  refresh: () => Promise<void>;
  // A modal to open on load, from links such as #/basics/authorizedEmailModal.
  showModal?: string;
};

// What the settings endpoint's getSenderAuthorization returns. Without the
// Sending Service, sender_restrictions is an empty list.
type SenderAuthorization = {
  authorized_emails: string[];
  verified_sender_domains: string[];
  partially_verified_sender_domains: string[];
  all_sender_domains: string[];
  sender_restrictions: Window['mailpoet_sender_restrictions'] | [];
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
  const [partiallyVerifiedDomains, setPartiallyVerifiedDomains] = useState(
    () => window.mailpoet_partially_verified_sender_domains ?? [],
  );
  // What was authorized on this page while a refresh ran, so its older
  // answer doesn't drop it.
  const addedDuringRefresh = useRef({ emails: [], domains: [] });
  const value = useMemo(
    () => ({
      authorizedEmails,
      verifiedDomains,
      partiallyVerifiedDomains,
      addAuthorizedEmail: (email: string) => {
        addedDuringRefresh.current.emails.push(email);
        setAuthorizedEmails((emails) => [...emails, email]);
      },
      addVerifiedDomain: (domain: string) => {
        addedDuringRefresh.current.domains.push(domain);
        setVerifiedDomains((domains) => [...domains, domain]);
      },
      refresh: async () => {
        addedDuringRefresh.current = { emails: [], domains: [] };
        const response: { data: SenderAuthorization } =
          await MailPoet.Ajax.post({
            api_version: MailPoet.apiVersion,
            endpoint: 'settings',
            action: 'getSenderAuthorization',
          });
        const { data } = response;
        const added = addedDuringRefresh.current;
        const emails = union(data.authorized_emails, added.emails);
        const domains = union(data.verified_sender_domains, added.domains);
        // Other parts of the page read these from the page load.
        window.mailpoet_authorized_emails = emails;
        window.mailpoet_verified_sender_domains = domains;
        window.mailpoet_partially_verified_sender_domains =
          data.partially_verified_sender_domains;
        window.mailpoet_all_sender_domains = data.all_sender_domains;
        window.mailpoet_sender_restrictions = Array.isArray(
          data.sender_restrictions,
        )
          ? undefined
          : data.sender_restrictions;
        setAuthorizedEmails(emails);
        setVerifiedDomains(domains);
        setPartiallyVerifiedDomains(data.partially_verified_sender_domains);
      },
      showModal,
    }),
    [authorizedEmails, verifiedDomains, partiallyVerifiedDomains, showModal],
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
