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

type CopyRules = {
  allowedTags: string[];
  removedTags?: string[];
  isAllowedAttribute: (tag: string, attribute: Attr) => boolean;
};

const copyChildren = (
  source: Element,
  target: Element,
  rules: CopyRules,
): void => {
  source.childNodes.forEach((node) => {
    if (node.nodeType === TEXT_NODE) {
      target.append(node.textContent ?? '');
      return;
    }
    if (node.nodeType !== ELEMENT_NODE) {
      return;
    }
    const element = node as Element;
    const tag = element.localName;
    if (rules.removedTags?.includes(tag)) {
      return;
    }
    if (!rules.allowedTags.includes(tag)) {
      copyChildren(element, target, rules);
      return;
    }
    const copy = target.ownerDocument.createElement(tag);
    // In older browsers, setAttribute() throws on some names that the HTML parser accepts.
    Array.from(element.attributes)
      .filter((attribute) => rules.isAllowedAttribute(tag, attribute))
      .forEach((attribute) =>
        copy.setAttributeNode(attribute.cloneNode() as Attr),
      );
    copyChildren(element, copy, rules);
    target.append(copy);
  });
};

/**
 * Parses HTML in a separate document, so nothing in it is loaded or run. Names and ids are
 * removed, because a form's fields can stand in for the form's own properties.
 */
const parseHtml = (html: string): HTMLElement => {
  const { body } = document.implementation.createHTMLDocument('');
  body.innerHTML = html;
  // Forms are skipped: until their fields are done, their own methods may be replaced.
  body
    .querySelectorAll('[name]:not(form), [id]:not(form)')
    .forEach((element) => {
      element.removeAttribute('name');
      element.removeAttribute('id');
    });
  return body;
};

/**
 * Builds new HTML from the parts of `html` that the rules allow. The parsed content is only
 * read, because a browser can add elements to content that is being changed.
 */
export const copyAllowedHtml = (html: string, rules: CopyRules): string => {
  const { body } = document.implementation.createHTMLDocument('');
  copyChildren(parseHtml(html), body, rules);
  return body.innerHTML;
};

/**
 * Keeps the tags and attributes listed in `allowedHtml` and turns everything else into plain text.
 */
export const filterHtml = (html: string, allowedHtml: AllowedHtml): string =>
  copyAllowedHtml(html, {
    allowedTags: Object.keys(allowedHtml),
    removedTags,
    isAllowedAttribute: (tag, { name, value }) => {
      const isAllowed =
        allowedHtml[tag].includes(name) ||
        (tag === 'a' && name.startsWith('data-'));
      const isUrl = name === 'href' || name === 'src';
      return isAllowed && (!isUrl || isAllowedHref(value));
    },
  });
