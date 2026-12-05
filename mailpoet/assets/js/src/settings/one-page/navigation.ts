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

export function resolveHashTarget(path: string): HashTarget | null {
  const [key, showModal] = (path.startsWith('/') ? path.slice(1) : path).split(
    '/',
  );
  // Only the tabs listed here, not names every object has, like "constructor".
  const legacyTab = Object.prototype.hasOwnProperty.call(LEGACY_TABS, key)
    ? LEGACY_TABS[key]
    : null;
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
