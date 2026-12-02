import { __ } from '@wordpress/i18n';
import type { Field } from '@wordpress/dataviews';
import { Badge } from '@wordpress/ui';
import { MailPoet } from 'mailpoet';
import { isSavedPreset, type ListedPreset } from './api';
import { getPreviewCacheKey, PresetThumbnail } from './thumbnail';

export const SOURCE_FIELD = 'source';

export const presetFields: Field<ListedPreset>[] = [
  {
    id: 'title',
    label: __('Name', 'mailpoet'),
    type: 'text',
    enableSorting: true,
    enableHiding: false,
    // The server filters by source only.
    filterBy: false,
    // DataViews makes the title and preview open the preset (onClickItem).
    render: ({ item }) => (
      <span className="mailpoet-listing-title">{item.title}</span>
    ),
  },
  {
    id: 'thumbnail',
    label: __('Preview', 'mailpoet'),
    enableSorting: false,
    // Without it, the grid shows an empty grey box on every card.
    enableHiding: false,
    render: ({ item }) => (
      <PresetThumbnail
        key={getPreviewCacheKey(item)}
        id={item.id}
        cacheKey={getPreviewCacheKey(item)}
        title={item.title}
      />
    ),
  },
  {
    id: 'description',
    label: __('Description', 'mailpoet'),
    enableSorting: false,
    render: ({ item }) => <span>{item.description}</span>,
  },
  {
    id: SOURCE_FIELD,
    label: __('Source', 'mailpoet'),
    enableSorting: false,
    getValue: ({ item }) => item.source,
    elements: [
      { value: 'mailpoet', label: __('MailPoet', 'mailpoet') },
      { value: 'saved', label: __('Yours', 'mailpoet') },
    ],
    filterBy: { operators: ['isAny'], isPrimary: true },
    render: ({ item }) =>
      isSavedPreset(item) ? (
        <Badge intent="stable">{__('Yours', 'mailpoet')}</Badge>
      ) : (
        <Badge>{__('MailPoet', 'mailpoet')}</Badge>
      ),
  },
  {
    id: 'category',
    label: __('Category', 'mailpoet'),
    enableSorting: false,
    render: ({ item }) =>
      isSavedPreset(item) ? null : <span>{item.category}</span>,
  },
  {
    id: 'author',
    label: __('Author', 'mailpoet'),
    enableSorting: false,
    render: ({ item }) =>
      isSavedPreset(item) ? <span>{item.author}</span> : null,
  },
  {
    id: 'updated_at',
    label: __('Last modified', 'mailpoet'),
    type: 'datetime',
    enableSorting: true,
    filterBy: false,
    // Built-in presets change with plugin updates.
    getValue: ({ item }) => (isSavedPreset(item) ? item.updated_at : null),
    render: ({ item }) =>
      isSavedPreset(item) && item.updated_at ? (
        <span>{MailPoet.Date.short(item.updated_at)}</span>
      ) : (
        <span>—</span>
      ),
  },
];
