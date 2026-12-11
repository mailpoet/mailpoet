import {
  applyFieldsChange,
  getHiddenEmptyFieldIds,
  hasActiveFilter,
  hasSeveralLists,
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

  it('puts an empty column the merchant turns on back where it was', () => {
    // DataViews adds a column turned on in the view options at the end.
    const result = applyFieldsChange({
      storedFields: ['segments', 'type'],
      nextFields: ['type', 'segments'],
      emptyFieldIds: ['segments'],
      shownFieldIds: [],
    });
    expect(result).to.deep.equal({
      fields: ['segments', 'type'],
      shownFieldIds: ['segments'],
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

  it('counts the different lists across rows', () => {
    expect(hasSeveralLists([[1], ['1'], []])).to.equal(false);
    expect(hasSeveralLists([[1], [2]])).to.equal(true);
  });

  it('treats a list filter as active unless it holds only ignored values', () => {
    const filter = (value: unknown) => [
      { field: 'segments', operator: 'isAny' as const, value },
    ];
    expect(
      hasActiveFilter(filter(['without-list']), 'segments', ['without-list']),
    ).to.equal(false);
    expect(
      hasActiveFilter(filter(['without-list', '3']), 'segments', [
        'without-list',
      ]),
    ).to.equal(true);
    expect(hasActiveFilter(filter([]), 'segments')).to.equal(false);
    // "Is none of: Without a list" shows people who are in lists.
    expect(
      hasActiveFilter(
        [{ field: 'segments', operator: 'isNone', value: ['without-list'] }],
        'segments',
        ['without-list'],
      ),
    ).to.equal(true);
  });
});
