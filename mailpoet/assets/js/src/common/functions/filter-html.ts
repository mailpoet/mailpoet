const ELEMENT_NODE = 1;
const TEXT_NODE = 3;

// Tags that may stay, with the attributes each of them may keep.
export type AllowedHtml = Record<string, string[]>;

// Tags removed together with their content. Any other tag is replaced by its content.
const removedTags = [
  'embed',
  'iframe',
  'math',
  'noembed',
  'noframes',
  'noscript',
  'object',
  'plaintext',
  'script',
  'style',
  'svg',
  'template',
  'textarea',
  'title',
  'xmp',
];

const allowedProtocols = ['http:', 'https:', 'mailto:', 'tel:'];

export const isAllowedHref = (href: string): boolean => {
  try {
    return allowedProtocols.includes(
      new URL(href, window.location.href).protocol,
    );
  } catch {
    return false;
  }
};

const filterAttributes = (element: Element, allowed: string[]): void => {
  Array.from(element.attributes).forEach(({ name, value }) => {
    const isAllowed =
      allowed.includes(name) ||
      (element.nodeName.toLowerCase() === 'a' && name.startsWith('data-'));
    const isUrl = name === 'href' || name === 'src';
    if (!isAllowed || (isUrl && !isAllowedHref(value))) {
      element.removeAttribute(name);
    }
  });
};

const filterChildren = (parent: Element, allowedHtml: AllowedHtml): void => {
  Array.from(parent.childNodes).forEach((node) => {
    if (node.nodeType === TEXT_NODE) {
      return;
    }
    if (node.nodeType !== ELEMENT_NODE) {
      parent.removeChild(node);
      return;
    }
    const element = node as Element;
    const tag = element.nodeName.toLowerCase();
    if (removedTags.includes(tag)) {
      parent.removeChild(element);
      return;
    }
    filterChildren(element, allowedHtml);
    if (!Object.prototype.hasOwnProperty.call(allowedHtml, tag)) {
      element.replaceWith(...Array.from(element.childNodes));
      return;
    }
    filterAttributes(element, allowedHtml[tag]);
  });
};

/**
 * Keeps the tags and attributes listed in `allowedHtml` and turns everything else into plain text.
 */
export const filterHtml = (html: string, allowedHtml: AllowedHtml): string => {
  // The HTML is parsed in a separate document, so nothing in it is loaded or run.
  const { body } = document.implementation.createHTMLDocument('');
  body.innerHTML = html;
  filterChildren(body, allowedHtml);
  return body.innerHTML;
};
