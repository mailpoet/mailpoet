import type { NormalizedField } from '@wordpress/dataviews';
import { compactDateFormat } from '../../../../assets/js/src/common/dataviews/date-field';

describe('compactDateFormat', () => {
  const globals = global as unknown as { window?: unknown };
  const originalWindow = globals.window;

  beforeEach(() => {
    globals.window = { document: { documentElement: { lang: 'en-US' } } };
  });

  afterEach(() => {
    globals.window = originalWindow;
  });

  it('formats the day of a filter chip and keeps an empty value empty', () => {
    const format = (value: unknown) =>
      compactDateFormat.getValueFormatted({
        item: {},
        field: { getValue: () => value } as unknown as NormalizedField<unknown>,
      });

    expect(format('2020-12-01')).to.equal('Dec 1, 2020');
    expect(format(undefined)).to.equal('');
  });
});
