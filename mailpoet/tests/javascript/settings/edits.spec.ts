import { editsToSettingChanges } from '../../../assets/js/src/settings/one-page/form/edits';

describe('settings form edits', () => {
  it('turns a nested edit into the path of the changed setting', () => {
    expect(editsToSettingChanges({ sender: { name: 'Jane' } })).to.deep.equal([
      [['sender', 'name'], 'Jane'],
    ]);
  });

  it('keeps a list as one value instead of walking into it', () => {
    expect(
      editsToSettingChanges({
        subscribe: { on_comment: { segments: ['1', '3'] } },
      }),
    ).to.deep.equal([
      [
        ['subscribe', 'on_comment', 'segments'],
        ['1', '3'],
      ],
    ]);
  });

  it('returns every setting changed in one edit', () => {
    expect(
      editsToSettingChanges({
        mta: { method: 'SMTP', port: '587' },
        mta_group: 'smtp',
      }),
    ).to.deep.equal([
      [['mta', 'method'], 'SMTP'],
      [['mta', 'port'], '587'],
      [['mta_group'], 'smtp'],
    ]);
  });
});
