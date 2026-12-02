import { JSDOM } from 'jsdom';
import { getCustomFieldFormDataFromCustomField } from '../../../../assets/js/src/subscribers/custom-fields/custom-field-form-fields';

const getFormData = (type: string) =>
  getCustomFieldFormDataFromCustomField(
    {
      id: 1,
      name: 'Consent',
      label: 'Consent',
      type,
      params: { values: [{ value: 'Terms &amp; conditions' }] },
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

describe('getCustomFieldFormDataFromCustomField', () => {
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
});
