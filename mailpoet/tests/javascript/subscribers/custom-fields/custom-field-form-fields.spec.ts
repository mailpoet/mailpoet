import { getCustomFieldFormDataFromCustomField } from '../../../../assets/js/src/subscribers/custom-fields/custom-field-form-fields';

const getFormData = (type: string, value: string) =>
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

describe('getCustomFieldFormDataFromCustomField', () => {
  it('shows "&amp;" in the checkbox value as "&"', () => {
    expect(
      getFormData('checkbox', 'Terms &amp; conditions, R&amp;D').checkboxValue,
    ).to.equal('Terms & conditions, R&D');
  });

  it('keeps encoded angle brackets in the checkbox value', () => {
    expect(
      getFormData('checkbox', 'Contact &lt;me@example.com&gt;').checkboxValue,
    ).to.equal('Contact &lt;me@example.com&gt;');
  });

  it('keeps "&amp;" that would become part of another entity', () => {
    expect(
      getFormData('checkbox', '&amp;lt;b&amp;gt; &amp;#60;').checkboxValue,
    ).to.equal('&amp;lt;b&amp;gt; &amp;#60;');
  });

  it('keeps radio options as stored', () => {
    expect(
      getFormData('radio', 'Terms &amp; conditions').options[0].value,
    ).to.equal('Terms &amp; conditions');
  });
});
