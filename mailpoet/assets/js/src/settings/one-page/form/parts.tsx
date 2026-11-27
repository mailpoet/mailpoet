import { ComponentProps, ReactNode } from 'react';
import { get } from 'lodash';
import { __ } from '@wordpress/i18n';
import { Badge, Field, Stack } from '@wordpress/ui';
import { useSelector } from 'settings/store/hooks';

export function StatusBadge({
  intent,
  children,
}: {
  intent: ComponentProps<typeof Badge>['intent'];
  children: string;
}) {
  return (
    <span className="mailpoet-settings-card-summary">
      <Badge intent={intent}>{children}</Badge>
    </span>
  );
}

export function SummaryValue({ children }: { children: ReactNode }) {
  if (!children) {
    return null;
  }
  return (
    <span className="mailpoet-settings-card-summary mailpoet-settings-card-value">
      {children}
    </span>
  );
}

export function OnOffBadge({
  on,
  onLabel = __('On', 'mailpoet'),
  offLabel = __('Off', 'mailpoet'),
}: {
  on: boolean;
  onLabel?: string;
  offLabel?: string;
}) {
  return (
    <StatusBadge intent={on ? 'stable' : 'none'}>
      {on ? onLabel : offLabel}
    </StatusBadge>
  );
}

export function ExternalLink({
  href,
  children,
}: {
  href: string;
  children: ReactNode;
}) {
  return (
    <a
      className="mailpoet-link"
      href={href}
      target="_blank"
      rel="noopener noreferrer"
      // Links also sit in card headers, which open and close on click.
      onClick={(event) => event.stopPropagation()}
    >
      {children}
      <span aria-hidden="true"> ↗</span>
    </a>
  );
}

export function ReadMore({ href }: { href: string }) {
  return <ExternalLink href={href}>{__('Read more', 'mailpoet')}</ExternalLink>;
}

// Text followed by a link, for field descriptions.
export function WithLink({
  text,
  href,
  link,
}: {
  text: string;
  href: string;
  link?: string;
}) {
  return (
    <>
      {text}{' '}
      {link ? (
        <ExternalLink href={href}>{link}</ExternalLink>
      ) : (
        <ReadMore href={href} />
      )}
    </>
  );
}

type PreviewType =
  | 'manage'
  | 'unsubscribe'
  | 'confirm'
  | 'confirm_unsubscribe'
  | 're_engagement'
  | 'captcha';

// The preview link follows the page that is selected right now.
export function PagePreview({
  id,
  preview,
}: {
  id: string;
  preview: PreviewType;
}) {
  const pages = useSelector('getPages');
  const pageId = get(useSelector('getSettings'), id) as string | number;
  const page =
    pages.find((option) => `${option.id}` === `${pageId}`) ?? pages[0];
  if (!page) {
    return null;
  }
  return (
    <ExternalLink href={page.url[preview]}>
      {__('Preview page', 'mailpoet')}
    </ExternalLink>
  );
}

export function WithPreview({
  text,
  ...props
}: {
  text?: ReactNode;
  id: string;
  preview: PreviewType;
}) {
  return (
    <>
      {text && <>{text} </>}
      <PagePreview {...props} />
    </>
  );
}

// A label, a control and help text, for settings that are actions or
// read-only values rather than one input.
export function SettingBlock({
  label,
  help,
  children,
}: {
  label: string;
  help?: ReactNode;
  children: ReactNode;
}) {
  return (
    <Stack direction="column" gap="sm" className="mailpoet-settings-block">
      <Field.VisualLabel>{label}</Field.VisualLabel>
      {children}
      {help && <p className="mailpoet-settings-field-help">{help}</p>}
    </Stack>
  );
}
