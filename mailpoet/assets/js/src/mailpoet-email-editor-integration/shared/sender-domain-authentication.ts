// Sender authorization only matters for the MailPoet Sending Service, on plans
// that don't skip it.
export function isSenderAuthorizationEnforced(): boolean {
  return (
    window.mailpoet_mss_active &&
    window.mailpoet_mta_method === 'MailPoet' &&
    !window.mailpoet_sender_restrictions?.skipAuthorization
  );
}

export function canAuthenticateSenderDomain(domain: string): boolean {
  const verifiedDomains = window.mailpoet_verified_sender_domains ?? [];
  return isSenderAuthorizationEnforced() && !verifiedDomains.includes(domain);
}
