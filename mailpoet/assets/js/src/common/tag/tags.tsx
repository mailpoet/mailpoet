import { ComponentProps, Fragment, ReactNode } from 'react';
import { __ } from '@wordpress/i18n';
import { Badge } from '@wordpress/ui';
import { Tooltip } from '../tooltip/tooltip';
import { NewsLetter } from '../newsletter';
import { NewsletterType } from '../../newsletters/campaign-stats/newsletter-type';

type SharedTagProps = {
  children?: ReactNode;
};

type TagData = {
  name: string;
  target?: string;
  tooltip?: string;
};

type TagProps = SharedTagProps & {
  tags: TagData[];
  intent?: ComponentProps<typeof Badge>['intent'];
};

type StringTagsProps = SharedTagProps & {
  strings: string[];
};

type Segment = {
  name: string;
  id?: string;
};

type SegmentTagsProps = SharedTagProps & {
  segments: Segment[];
};

type FilterSegmentTagProps = SharedTagProps & {
  newsletter: NewsLetter | NewsletterType;
};

type SubscriberTag = {
  id: string;
  name: string;
  subscriber_id: string;
  tag_id: string;
};

type SubscriberTagsProps = SharedTagProps & {
  subscribers: SubscriberTag[];
};

function Tags({ children, tags, intent }: TagProps) {
  return (
    <div className="mailpoet-tags">
      {children}
      {tags.map((item) => {
        const badge = (
          <Badge className="mailpoet-tags-badge" intent={intent}>
            {item.name}
          </Badge>
        );
        if (!item.tooltip) {
          return <Fragment key={item.name}>{badge}</Fragment>;
        }

        const randomId = Math.random().toString(36).substring(2, 15);
        const tooltipId = `tag-tooltip-${randomId}`;

        return (
          <div className="mailpoet-tags-item" key={randomId}>
            <Tooltip id={tooltipId} place="top">
              {/* The badge cuts off long names. */}
              <div>{item.name}</div>
              {item.tooltip}
            </Tooltip>
            {item.target ? (
              <a data-tip="" data-tooltip-id={tooltipId} href={item.target}>
                {badge}
              </a>
            ) : (
              <span data-tip="" data-tooltip-id={tooltipId}>
                {badge}
              </span>
            )}
          </div>
        );
      })}
    </div>
  );
}

Tags.displayName = 'Tags';

function StringTags({ children, strings }: StringTagsProps) {
  const tags: TagData[] = strings.map((item) => ({
    name: item,
  }));
  return <Tags tags={tags}>{children}</Tags>;
}

StringTags.displayName = 'StringTags';

function SegmentTags({ children, segments }: SegmentTagsProps) {
  const tags: TagData[] = segments.map((segment) => ({
    name: segment.name,
    target: segment.id
      ? `admin.php?page=mailpoet-subscribers#/filter[segment=${segment.id}]`
      : undefined,
    tooltip: __('View subscribers', 'mailpoet'),
  }));
  return <Tags tags={tags}>{children}</Tags>;
}

SegmentTags.displayName = 'SegmentTags';

function SubscriberTags({ children, subscribers }: SubscriberTagsProps) {
  const tags: TagData[] = subscribers.map((item) => ({
    name: item.name,
    target: `admin.php?page=mailpoet-subscribers#/filter[tag=${item.tag_id}]`,
    tooltip: __('View subscribers', 'mailpoet'),
  }));
  return (
    <Tags tags={tags} intent="informational">
      {children}
    </Tags>
  );
}

function FilterSegmentTag({ children, newsletter }: FilterSegmentTagProps) {
  if (newsletter.queue?.meta?.filterSegment?.name) {
    const tagData = {
      name: newsletter.queue?.meta?.filterSegment?.name,
      tooltip: __('Segment filter', 'mailpoet'),
    };
    return (
      <Tags tags={[tagData]} intent="informational">
        {children}
      </Tags>
    );
  }

  // Premium stats don't send filterSegmentId in options, but that's ok because sent
  // newsletters have a queue
  if ('options' in newsletter && newsletter.options?.filterSegmentId) {
    const segment = window.mailpoet_segments.find(
      (windowSegment) =>
        windowSegment.id === newsletter.options?.filterSegmentId,
    );
    if (segment) {
      const tagData = {
        name: segment.name,
        tooltip: __('Segment filter', 'mailpoet'),
      };
      return (
        <Tags tags={[tagData]} intent="informational">
          {children}
        </Tags>
      );
    }
  }

  return null;
}

SubscriberTags.displayName = 'SubscriberTags';
export { SegmentTags, StringTags, SubscriberTags, FilterSegmentTag };
