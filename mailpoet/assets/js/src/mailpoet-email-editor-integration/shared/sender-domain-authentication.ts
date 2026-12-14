// Sender authorization only matters for the MailPoet Sending Service, on plans
// that don't skip it.
export function isSenderAuthorizationEnforced(): boolean {
  return (
    window.mailpoet_mss_active &&
    window.mailpoet_mta_method === 'MailPoet' &&
    !window.mailpoet_sender_restrictions?.skipAuthorization
  );
}

function isVerifiedDomain(domain: string): boolean {
  return (window.mailpoet_verified_sender_domains ?? []).includes(domain);
}

function isPartiallyVerifiedDomain(domain: string): boolean {
  return (window.mailpoet_partially_verified_sender_domains ?? []).includes(
    domain,
  );
}

// The send check returns fully and partially verified domains together, because
// both can send. Partially verified ones still need their DNS records updated.
export function excludePartiallyVerifiedDomains(domains: string[]): string[] {
  return domains.filter((domain) => !isPartiallyVerifiedDomain(domain));
}

export function getSuggestedSender(domain: string): string {
  return `contact@${domain}`;
}

// The authentication dialog calls the settings API, so it needs a user who can
// manage settings.
export function canAuthenticateSenderDomain(domain: string): boolean {
  return (
    isSenderAuthorizationEnforced() &&
    window.mailpoet_can_manage_settings &&
    !isVerifiedDomain(domain)
  );
}

// An address on the domain that can send right away: any address once the domain
// is verified, or an authorized one when a verified domain isn't required. The
// send check accepts partially verified domains too.
export function getRecommendedSender(
  domain: string,
  isVerifiedDomainRequired: boolean,
): string | null {
  const isVerified =
    isVerifiedDomain(domain) || isPartiallyVerifiedDomain(domain);
  if (isVerifiedDomainRequired && !isVerified) {
    return null;
  }
  const authorizedEmail = (window.mailpoet_authorized_emails ?? []).find(
    (email) => email.toLowerCase().endsWith(`@${domain}`),
  );
  return authorizedEmail ?? (isVerified ? getSuggestedSender(domain) : null);
}
