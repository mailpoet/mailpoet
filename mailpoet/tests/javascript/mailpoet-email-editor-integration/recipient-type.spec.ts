import { getRecipientType } from '../../../assets/js/src/mailpoet-email-editor-integration/shared/recipient-type';

const WOO_ID = '5';

describe('getRecipientType', () => {
  it('shows "all customers" for a campaign sent only to the customers list', () => {
    expect(getRecipientType([WOO_ID], WOO_ID, null)).to.equal('all_customers');
  });

  it('shows the segment field when the customers list is combined with another list', () => {
    expect(getRecipientType([WOO_ID, '3'], WOO_ID, null)).to.equal('segment');
    expect(getRecipientType(['3', WOO_ID], WOO_ID, null)).to.equal('segment');
    expect(getRecipientType([WOO_ID, '3'], WOO_ID, 'all_customers')).to.equal(
      'segment',
    );
  });

  it('keeps the segment field when the customers list is the first token picked there', () => {
    expect(getRecipientType([WOO_ID], WOO_ID, 'segment')).to.equal('segment');
  });

  it('uses the segment field without WooCommerce', () => {
    expect(getRecipientType([], undefined, null)).to.equal('segment');
    expect(getRecipientType(['3'], undefined, null)).to.equal('segment');
  });
});
