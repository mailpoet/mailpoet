import { changedSettingPaths } from '../../../../assets/js/src/settings/store/changed-setting-paths';

describe('changed setting paths', () => {
  it('names only the settings whose value changed', () => {
    expect(
      changedSettingPaths(
        {
          sender: { name: 'Jane', address: 'jane@example.com' },
          tracking: { level: 'full' },
          subscribe: { on_comment: { segments: ['1'] } },
          woocommerce: { segments: ['2'] },
        },
        {
          sender: { name: 'Joe', address: 'jane@example.com' },
          tracking: { level: 'full' },
          subscribe: { on_comment: { segments: ['1', '3'] } },
          woocommerce: { segments: ['2'] },
        },
      ),
    ).to.deep.equal(['sender.name', 'subscribe.on_comment.segments']);
  });

  it('names settings that were added or removed', () => {
    expect(
      changedSettingPaths(
        { captcha: { type: 'built-in' } },
        { captcha: {}, bounce: { address: 'bounce@example.com' } },
      ),
    ).to.deep.equal(['bounce.address', 'captcha.type']);
  });
});
