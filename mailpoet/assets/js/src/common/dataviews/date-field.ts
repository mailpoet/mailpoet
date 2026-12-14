import type { Field } from '@wordpress/dataviews';
import { MailPoetDate } from '../../date';

// For date fields with a filter: filter chips then show days in the same short
// format as the column.
export const compactDateFormat: Pick<Field<unknown>, 'getValueFormatted'> = {
  getValueFormatted: ({ item, field }) => {
    const value: unknown = field.getValue({ item });
    return typeof value === 'string' && value
      ? MailPoetDate.compactDay(value)
      : '';
  },
};
