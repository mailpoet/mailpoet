import { copyAllowedHtml } from '../../../common/functions/filter-html';

/**
 * Mirrors CLASSIC_CONTENT_ALLOWED_HTML in
 * lib/EmailEditor/Integrations/MailPoet/Blocks/BlockTypes/LatestPosts.php, which is
 * what a classic post's content is reduced to before it reaches the email. Keep the
 * two in step. A block post is rendered block by block instead and can carry more
 * than this, so for those the preview shows less than the email does.
 */
const ALLOWED_ATTRIBUTES: Record<string, string[]> = {
  a: ['href', 'title'],
  abbr: ['title'],
  address: [],
  b: [],
  blockquote: ['cite'],
  br: [],
  cite: [],
  code: [],
  dd: [],
  del: ['cite', 'datetime'],
  dl: [],
  dt: [],
  em: [],
  figcaption: [],
  figure: [],
  h1: [],
  h2: [],
  h3: [],
  h4: [],
  h5: [],
  h6: [],
  hr: [],
  i: [],
  img: ['src', 'alt', 'width', 'height'],
  ins: ['cite', 'datetime'],
  kbd: [],
  li: [],
  mark: [],
  ol: ['start'],
  p: [],
  pre: [],
  q: ['cite'],
  s: [],
  small: [],
  span: [],
  strike: [],
  strong: [],
  sub: [],
  sup: [],
  table: ['width', 'border', 'cellpadding', 'cellspacing', 'align'],
  tbody: [],
  td: ['colspan', 'rowspan', 'align', 'valign', 'width'],
  tfoot: [],
  th: ['colspan', 'rowspan', 'align', 'valign', 'width'],
  thead: [],
  tr: ['align', 'valign'],
  u: [],
  ul: [],
};

// The URI attributes wp_kses_uri_attributes() covers that this allow-list permits.
const URL_ATTRIBUTES = ['href', 'src', 'cite'];

/** wp_allowed_protocols(), the set wp_kses() applies to the same content. */
const SAFE_PROTOCOLS = [
  'fax:',
  'feed:',
  'ftp:',
  'ftps:',
  'gopher:',
  'http:',
  'https:',
  'irc:',
  'irc6:',
  'ircs:',
  'mailto:',
  'mms:',
  'news:',
  'nntp:',
  'rtsp:',
  'sms:',
  'svn:',
  'tel:',
  'telnet:',
  'urn:',
  'webcal:',
  'xmpp:',
];

// Only the protocol of the parsed result is read, so any absolute base works. A
// fixed one keeps the answer the same in the editor and under test.
const PROTOCOL_BASE = 'https://email-preview.invalid';

/**
 * The URL parser rather than a pattern: a browser drops tabs, newlines and leading
 * control characters before it reads the protocol, so a pattern that does not would
 * keep a value the browser still resolves to a script URL. A value the parser
 * rejects is dropped too, since nothing can follow it safely.
 */
function hasSafeProtocol(value: string): boolean {
  try {
    return SAFE_PROTOCOLS.includes(new URL(value, PROTOCOL_BASE).protocol);
  } catch {
    return false;
  }
}

/** Classes stay: block markup leans on them for alignment and the email keeps them. */
function isAllowedAttribute(tag: string, { name, value }: Attr): boolean {
  if (name !== 'class' && !ALLOWED_ATTRIBUTES[tag].includes(name)) {
    return false;
  }
  return !URL_ATTRIBUTES.includes(name) || hasSafeProtocol(value);
}

/**
 * Returns markup that is safe to place in the editor canvas: the allow-list above,
 * with URL attributes limited to the protocols wp_kses() allows.
 *
 * wp_kses filters tags and attributes without enforcing nesting rules, so every
 * allowed element may contain any other allowed element and text. An element outside
 * the list is unwrapped rather than deleted: the tag and its attributes go and the
 * text inside it stays, which is what wp_kses does with the same content.
 */
export function sanitizePreviewHtml(html: string): string {
  if (!html) {
    return '';
  }

  return copyAllowedHtml(html, {
    allowedTags: Object.keys(ALLOWED_ATTRIBUTES),
    isAllowedAttribute,
  });
}
