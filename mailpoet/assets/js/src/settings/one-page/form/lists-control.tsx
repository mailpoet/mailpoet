import { get } from 'lodash';
import { __ } from '@wordpress/i18n';
import type { DataFormControlProps } from '@wordpress/dataviews';
import { SearchableChipSelectControl } from '@wordpress/ui';
import { useSelector } from 'settings/store/hooks';
import type { Settings } from 'settings/store/types';

// Picks existing lists by name and stores their ids. Typed text that
// matches no list can't become a value.
export function ListsControl({
  data,
  field,
  onChange,
}: DataFormControlProps<Settings>) {
  const items = useSelector('getDefaultSegments').map((segment) => ({
    value: segment.id,
    label: segment.name,
  }));
  const ids = (get(data, field.id) as string[] | undefined) ?? [];
  return (
    <SearchableChipSelectControl
      label={field.label}
      description={
        typeof field.description === 'string' ? field.description : undefined
      }
      items={items}
      value={items.filter((item) => ids.includes(item.value))}
      onValueChange={(selected) =>
        onChange(
          field.setValue({
            item: data,
            value: (selected ?? []).map((item) => item.value),
          }),
        )
      }
      emptyContent={__('No lists found', 'mailpoet')}
    />
  );
}
