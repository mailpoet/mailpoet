import { AllowedHtml, filterHtml } from 'common/functions/filter-html';

// A copy of MailPoet\Form\FormHtmlSanitizer::ALLOWED_HTML, which the public form applies to
// this label, without `style` and `class` attributes (a label must not restyle the editor)
// and MathML. filterHtml() also keeps any data-* attribute on links.
const labelHtml: AllowedHtml = {
  a: ['href', 'title', 'data-id', 'data-type', 'target', 'rel'],
  br: [],
  code: [],
  em: [],
  img: ['src', 'alt'],
  kbd: [],
  mark: [],
  s: [],
  span: ['data-font'],
  strong: [],
  sub: [],
  sup: [],
};

type Props = {
  label: string;
};

export function CheckboxLabel({ label }: Props): JSX.Element {
  return (
    // eslint-disable-next-line react/no-danger -- the label is filtered to the allowed markup above
    <span dangerouslySetInnerHTML={{ __html: filterHtml(label, labelHtml) }} />
  );
}
