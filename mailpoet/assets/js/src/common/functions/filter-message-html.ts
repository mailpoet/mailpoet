import { AllowedHtml, filterHtml } from './filter-html';

export { isAllowedHref } from './filter-html';

// Tags kept in messages, with the attributes each of them may keep.
const messageHtml: AllowedHtml = {
  a: ['href', 'target', 'rel', 'class'],
  b: [],
  br: [],
  button: ['class', 'type', 'value'],
  code: [],
  del: [],
  em: [],
  i: [],
  ins: [],
  p: ['class'],
  span: ['class'],
  strong: [],
};

/**
 * Keeps the simple markup used in notices and dialog titles (links, bold, line breaks, …)
 * and turns everything else into plain text.
 */
export const filterMessageHtml = (html: string): string =>
  filterHtml(html, messageHtml);
