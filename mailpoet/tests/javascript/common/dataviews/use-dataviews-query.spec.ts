import {
  getClampedPage,
  getColumnMetaKey,
  mergeListingMeta,
} from '../../../../assets/js/src/common/dataviews/use-dataviews-query';

describe('useDataViewsQuery getClampedPage', () => {
  it('returns null when the requested page exists', () => {
    expect(getClampedPage(1, 3)).to.equal(null);
    expect(getClampedPage(3, 3)).to.equal(null);
    expect(getClampedPage(1, 0)).to.equal(null);
  });

  it('returns the last valid page when the request is beyond it', () => {
    expect(getClampedPage(5, 1)).to.equal(1);
    expect(getClampedPage(4, 3)).to.equal(3);
    expect(getClampedPage(2, 0)).to.equal(1);
  });
});

describe('useDataViewsQuery mergeListingMeta', () => {
  it('keeps the column checks when a page change does not send them', () => {
    expect(
      mergeListingMeta(
        { count: 40, pages: 2, has_tags: true, has_several_lists: false },
        { count: 40, pages: 2 },
      ),
    ).to.deep.equal({
      count: 40,
      pages: 2,
      has_tags: true,
      has_several_lists: false,
    });
  });

  it('corrects an outdated column check when the loaded rows prove it wrong', () => {
    // E.g. an automation tagged a subscriber after the page was opened.
    expect(
      mergeListingMeta(
        { count: 40, pages: 2, has_tags: false, has_several_lists: false },
        { count: 1, pages: 1 },
        { has_tags: true, has_several_lists: true },
      ),
    ).to.deep.equal({
      count: 1,
      pages: 1,
      has_tags: true,
      has_several_lists: true,
    });
  });

  it('keeps a column shown when the loaded rows have nothing in it', () => {
    expect(
      mergeListingMeta(
        { count: 40, pages: 2, has_tags: true, has_several_lists: true },
        { count: 1, pages: 1 },
        { has_tags: false, has_several_lists: false },
      ),
    ).to.deep.equal({
      count: 1,
      pages: 1,
      has_tags: true,
      has_several_lists: true,
    });
  });

  it('takes new column checks when a filter change sends them', () => {
    expect(
      mergeListingMeta(
        { count: 40, pages: 2, has_tags: true, has_several_lists: true },
        { count: 3, pages: 1, has_tags: false, has_several_lists: false },
      ),
    ).to.deep.equal({
      count: 3,
      pages: 1,
      has_tags: false,
      has_several_lists: false,
    });
  });
});

describe('useDataViewsQuery getColumnMetaKey', () => {
  it('changes with the filters but not with the sort', () => {
    const filter = { status: ['subscribed'] };
    expect(getColumnMetaKey({ filter, orderby: 'email' }, 0)).to.equal(
      getColumnMetaKey({ filter, orderby: 'created_at' }, 0),
    );
    expect(getColumnMetaKey({ filter }, 0)).not.to.equal(
      getColumnMetaKey({ filter: { status: ['bounced'] } }, 0),
    );
    expect(getColumnMetaKey({ filter }, 0)).not.to.equal(
      getColumnMetaKey({ filter }, 1),
    );
  });
});
