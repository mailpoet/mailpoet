import { JSDOM } from 'jsdom';
import {
  buildCustomFieldPayload,
  getCustomFieldFormDataFromCustomField,
} from '../../../../assets/js/src/subscribers/custom-fields/custom-field-form-fields';

const getFormData = (type: string, value = 'Terms &amp; conditions') =>
  getCustomFieldFormDataFromCustomField(
    {
      id: 1,
      name: 'Consent',
      label: 'Consent',
      type,
      params: { values: [{ value }] },
      required: false,
      subscribers_count: 0,
      forms_count: 0,
      dynamic_segments_count: 0,
      created_at: null,
      updated_at: null,
      deleted_at: null,
    },
    { dateTypes: [], dateFormats: {} },
  );

describe('custom field form data', () => {
  let dom: JSDOM;

  before(() => {
    dom = new JSDOM('<!doctype html><html><body></body></html>');
    global.document = dom.window.document;
  });

  after(() => {
    dom.window.close();
    delete (global as { document?: unknown }).document;
  });

  it('shows the checkbox value as text, not as HTML entities', () => {
    expect(getFormData('checkbox').checkboxValue).to.equal(
      'Terms & conditions',
    );
  });

  it('keeps radio options as stored', () => {
    expect(getFormData('radio').options[0].value).to.equal(
      'Terms &amp; conditions',
    );
  });

  it('saves the stored checkbox value when its text is not changed', () => {
    const data = getFormData('checkbox', 'Contact &lt;me@example.com&gt;');

    const { params } = buildCustomFieldPayload({ ...data, name: 'New name' });

    expect(params.values).to.deep.equal([
      { value: 'Contact &lt;me@example.com&gt;', is_checked: '' },
    ]);
  });

  it('saves the new checkbox value when its text is changed', () => {
    const data = getFormData('checkbox');

    const { params } = buildCustomFieldPayload({
      ...data,
      checkboxValue: 'Terms & privacy',
    });

    expect(params.values).to.deep.equal([
      { value: 'Terms & privacy', is_checked: '' },
    ]);
  });
});
