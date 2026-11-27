import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Modal } from '@wordpress/components';
import { DataForm } from '@wordpress/dataviews';
import type { Field } from '@wordpress/dataviews';
import { useCopyToClipboard } from '@wordpress/compose';
import { useSelector } from 'settings/store/hooks';
import { buildShortcode } from '../../pages/basics/build-shortcode';
import { SettingBlock } from './parts';

type Filters = {
  segments: string[];
  lastNDays: number | undefined;
  startDate: string;
  endDate: string;
  subjectContains: string;
  limit: number | undefined;
};

const NO_FILTERS: Filters = {
  segments: [],
  lastNDays: undefined,
  startDate: '',
  endDate: '',
  subjectContains: '',
  limit: undefined,
};

type Props = {
  name: 'mailpoet_archive' | 'mailpoet_subscribers_count';
  label: string;
  help: string;
  filtersLabel: string;
};

function toDate(value: string): Date | null {
  return value ? new Date(`${value}T00:00:00`) : null;
}

function filtersSummary(filters: Filters, segmentNames: Map<string, string>) {
  const lists = filters.segments.length
    ? filters.segments.map((id) => segmentNames.get(id) ?? id).join(', ')
    : __('All lists', 'mailpoet');
  return filters.limit
    ? sprintf(
        // translators: %1$s is a list of lists, %2$d the number of emails shown.
        __('%1$s · max %2$d', 'mailpoet'),
        lists,
        filters.limit,
      )
    : lists;
}

// The filters only build the shortcode to copy; they are not settings.
export function ShortcodeControl({ name, label, help, filtersLabel }: Props) {
  const segments = useSelector('getSegments');
  const [filters, setFilters] = useState<Filters>(NO_FILTERS);
  const [draft, setDraft] = useState<Filters | null>(null);
  const [copied, setCopied] = useState(false);
  const isArchive = name === 'mailpoet_archive';

  const shortcode = buildShortcode({
    name,
    segments: filters.segments,
    startDate: toDate(filters.startDate),
    endDate: toDate(filters.endDate),
    lastNDays: filters.lastNDays ? `${filters.lastNDays}` : '',
    subjectContains: filters.subjectContains,
    limit: filters.limit ? `${filters.limit}` : '',
  });
  const copyRef = useCopyToClipboard<HTMLButtonElement>(shortcode, () => {
    setCopied(true);
    setTimeout(() => setCopied(false), 2000);
  });

  const fields: Field<Filters>[] = [
    {
      id: 'segments',
      label: __('Lists', 'mailpoet'),
      type: 'array',
      elements: segments.map((segment) => ({
        value: segment.id,
        label: segment.name,
      })),
      description: isArchive
        ? __('Leave empty to include every list.', 'mailpoet')
        : __('Leave empty to count every list.', 'mailpoet'),
    },
    {
      id: 'lastNDays',
      label: __('Sent in the last … days', 'mailpoet'),
      type: 'integer',
      isValid: { min: 1, max: 365000 },
      description: __('Overrides the dates below.', 'mailpoet'),
    },
    {
      id: 'startDate',
      label: __('Sent after', 'mailpoet'),
      type: 'date',
      isDisabled: ({ item }) => !!item.lastNDays,
    },
    {
      id: 'endDate',
      label: __('Sent before', 'mailpoet'),
      type: 'date',
      isDisabled: ({ item }) => !!item.lastNDays,
    },
    {
      id: 'subjectContains',
      label: __('Subject contains', 'mailpoet'),
      type: 'text',
    },
    {
      id: 'limit',
      label: __('Show at most', 'mailpoet'),
      type: 'integer',
      isValid: { min: 1, max: 1000 },
    },
  ];

  return (
    <SettingBlock label={label}>
      <div className="mailpoet-settings-inline-row">
        <code id={`${name}-shortcode`} className="mailpoet-settings-shortcode">
          {shortcode}
        </code>
        <Button variant="secondary" ref={copyRef} __next40pxDefaultSize>
          {copied ? __('Copied', 'mailpoet') : __('Copy', 'mailpoet')}
        </Button>
      </div>
      <p className="mailpoet-settings-field-help">{help}</p>
      <div className="mailpoet-settings-inline-row">
        <span>
          {filtersLabel}:{' '}
          <strong>
            {filtersSummary(
              filters,
              new Map(segments.map((segment) => [segment.id, segment.name])),
            )}
          </strong>
        </span>
        <Button
          variant="tertiary"
          size="compact"
          onClick={() => setDraft(filters)}
          aria-label={sprintf(
            // translators: %s is the name of a group of filters, for example "Archive filters".
            __('Edit %s', 'mailpoet'),
            filtersLabel,
          )}
        >
          {__('Edit', 'mailpoet')}
        </Button>
      </div>
      {draft && (
        <Modal title={filtersLabel} onRequestClose={() => setDraft(null)}>
          <DataForm<Filters>
            data={draft}
            fields={fields}
            form={{
              fields: isArchive
                ? fields.map((field) => field.id)
                : ['segments'],
            }}
            onChange={(edits) => {
              const next = { ...draft, ...edits };
              // A number of days replaces the dates.
              if (edits.lastNDays) {
                next.startDate = '';
                next.endDate = '';
              }
              setDraft(next);
            }}
          />
          <div className="mailpoet-settings-modal-footer">
            <Button variant="tertiary" onClick={() => setDraft(null)}>
              {__('Cancel', 'mailpoet')}
            </Button>
            <Button
              variant="primary"
              onClick={() => {
                setFilters(draft);
                setDraft(null);
              }}
            >
              {__('Apply', 'mailpoet')}
            </Button>
          </div>
        </Modal>
      )}
    </SettingBlock>
  );
}
