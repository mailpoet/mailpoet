import { expect } from 'chai';
import NodeModule from 'module';

type ModuleLoader = (
  request: string,
  parent: unknown,
  isMain: boolean,
) => unknown;
type ModuleWithLoader = Record<string, ModuleLoader>;
type TestRequire = ((path: string) => unknown) & {
  resolve: (path: string) => string;
  cache: Record<string, unknown>;
};
type ControlsModule = {
  TRACK_SETTINGS_SAVED: (action: { changedSettings: string[] }) => void;
};

const moduleLoadProperty = '_load';
const testRequire = (
  NodeModule as unknown as { createRequire: (path: string) => TestRequire }
).createRequire(`${process.cwd()}/package.json`);
const controlsPath = testRequire.resolve(
  './assets/js/src/settings/store/controls.ts',
);
const layoutPath = testRequire.resolve('./assets/js/src/settings/layout.ts');
// Other specs may have loaded these with their own mocks
const clearModuleCache = () => {
  delete testRequire.cache[controlsPath];
  delete testRequire.cache[layoutPath];
};

const tracked: [string, Record<string, unknown>][] = [];
let isOnePage = false;
let settings: Record<string, unknown> = {};
const sharing = {
  analytics: { enabled: '1' },
  '3rd_party_libs': { enabled: '1' },
};

describe('Tracking a Settings save', () => {
  let controls: ControlsModule;

  before(() => {
    clearModuleCache();
    const moduleWithLoader = NodeModule as unknown as ModuleWithLoader;
    const originalModuleLoad = moduleWithLoader[moduleLoadProperty];
    moduleWithLoader[moduleLoadProperty] = function loadModule(
      request: string,
      parent: unknown,
      isMain: boolean,
    ) {
      if (request === '@wordpress/data') {
        return { select: () => ({ getSettings: () => settings }) };
      }
      if (request === 'mailpoet') {
        return {
          MailPoet: {
            trackEvent: (name: string, data: Record<string, unknown>) =>
              tracked.push([name, data]),
            FeaturesController: {
              FEATURE_SETTINGS_ONE_PAGE: 'settings_one_page',
              isSupported: () => isOnePage,
            },
          },
        };
      }
      if (request === 'common/controls/call-api') {
        return { callApi: () => undefined };
      }
      if (request === 'wp-js-hooks') {
        return { Hooks: { doAction: () => undefined } };
      }
      return originalModuleLoad.apply(this, [request, parent, isMain]);
    };
    controls = testRequire(controlsPath) as ControlsModule;
    moduleWithLoader[moduleLoadProperty] = originalModuleLoad;
  });

  after(clearModuleCache);

  beforeEach(() => {
    tracked.length = 0;
    settings = sharing;
  });

  it('sends the layout and the names of the changed settings', () => {
    isOnePage = true;
    controls.TRACK_SETTINGS_SAVED({ changedSettings: ['sender.name'] });
    isOnePage = false;
    controls.TRACK_SETTINGS_SAVED({ changedSettings: [] });

    expect(
      tracked.map(([name, data]) => [
        name,
        data.Layout,
        data['Changed settings'],
      ]),
    ).to.deep.equal([
      ['User has saved Settings', 'one page', ['sender.name']],
      ['User has saved Settings', 'tabs', []],
    ]);
  });

  it('sends nothing once the merchant saved with usage data turned off', () => {
    settings = { ...sharing, analytics: { enabled: '' } };
    controls.TRACK_SETTINGS_SAVED({ changedSettings: ['analytics.enabled'] });

    expect(tracked).to.deep.equal([]);
  });
});
