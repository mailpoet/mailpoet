export type HashTarget = {
  scrollTo: CardId;
  open: CardId[];
  showModal?: string;
};

export const CARD_IDS = [
  'license-key',
  'sending-service',
  'sender',
  'wordpress-emails',
  'emails-to-you',
  'signup-checkboxes',
  'signup-confirmation',
  'spam-protection',
  'subscription-pages',
  'list-cleanup',
  'tracking',
  'sharing',
  'woocommerce-emails',
  'checkout',
  'background-tasks',
  'access',
  'shortcodes',
  'troubleshooting',
] as const;

export type CardId = typeof CARD_IDS[number];

// The settings page used to have tabs; links to them still exist in emails,
// help articles and other admin pages. Each old tab opens the cards that now
// hold its settings.
const LEGACY_TABS: Record<string, CardId[]> = {
  basics: [
    'sender',
    'signup-checkboxes',
    'subscription-pages',
    'emails-to-you',
    'shortcodes',
    'sharing',
  ],
  signup: ['signup-confirmation', 'list-cleanup'],
  mta: ['sending-service'],
  woocommerce: ['woocommerce-emails', 'checkout'],
  advanced: [
    'background-tasks',
    'sender',
    'access',
    'tracking',
    'wordpress-emails',
    'list-cleanup',
    'sharing',
    'spam-protection',
    'troubleshooting',
  ],
  premium: ['license-key'],
};

function isCardId(value: string): value is CardId {
  return (CARD_IDS as readonly string[]).includes(value);
}

function isLegacyTab(key: string): boolean {
  // Only the tabs listed here, not names every object has, like "constructor".
  return Object.keys(LEGACY_TABS).includes(key);
}

function splitPath(path: string): string[] {
  return (path.startsWith('/') ? path.slice(1) : path).split('/');
}

// The card or old tab a link points to, for usage data. Anything else in the
// URL is left out.
export function linkTarget(path: string): string | null {
  const [key] = splitPath(path);
  return isCardId(key) || isLegacyTab(key) ? key : null;
}

// The card or old tab a clicked link points to, when it stays on the
// Settings page.
export function clickedLinkTarget(
  href: string,
  pageUrl: string,
): string | null {
  let link: URL;
  try {
    link = new URL(href, pageUrl);
  } catch {
    // A link with an address the browser can't read, e.g. from another plugin.
    return null;
  }
  const page = new URL(pageUrl);
  const isSettingsPage =
    link.origin === page.origin &&
    link.pathname === page.pathname &&
    link.searchParams.get('page') === page.searchParams.get('page');
  return isSettingsPage && link.hash.startsWith('#/')
    ? linkTarget(link.hash.slice(1))
    : null;
}

export function resolveHashTarget(path: string): HashTarget | null {
  const [key, showModal] = splitPath(path);
  const legacyTab = isLegacyTab(key) ? LEGACY_TABS[key] : null;
  const open = legacyTab ?? (isCardId(key) ? [key] : null);
  if (!open) {
    return null;
  }
  return {
    scrollTo: open[0],
    open,
    ...(key === 'basics' && showModal ? { showModal } : {}),
  };
}
