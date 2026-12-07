import {
  applyFieldsChange,
  getHiddenEmptyFieldIds,
} from '../../../../assets/js/src/common/dataviews/empty-fields';

describe('DataViews columns hidden while empty', () => {
  it('hides an empty column the merchant has not turned on', () => {
    expect(
      getHiddenEmptyFieldIds(['status', 'tags', 'segments'], ['tags'], []),
    ).to.deep.equal(['tags']);
    expect(
      getHiddenEmptyFieldIds(['status', 'tags'], ['tags'], ['tags']),
    ).to.deep.equal([]);
  });

  it('keeps a hidden column in the saved columns when the view changes', () => {
    // The merchant moved "created_at" before "status" without seeing "tags".
    const result = applyFieldsChange({
      storedFields: ['status', 'tags', 'created_at'],
      nextFields: ['created_at', 'status'],
      emptyFieldIds: ['tags'],
      shownFieldIds: [],
    });
    expect(result).to.deep.equal({
      fields: ['created_at', 'status', 'tags'],
      shownFieldIds: [],
    });
  });

  it('remembers an empty column the merchant turns on', () => {
    const result = applyFieldsChange({
      storedFields: ['status', 'tags'],
      nextFields: ['status', 'tags'],
      emptyFieldIds: ['tags'],
      shownFieldIds: [],
    });
    expect(result).to.deep.equal({
      fields: ['status', 'tags'],
      shownFieldIds: ['tags'],
    });
  });

  it('forgets a column the merchant turns off again', () => {
    const result = applyFieldsChange({
      storedFields: ['status', 'tags'],
      nextFields: ['status'],
      emptyFieldIds: ['tags'],
      shownFieldIds: ['tags'],
    });
    expect(result).to.deep.equal({ fields: ['status'], shownFieldIds: [] });
  });
});
