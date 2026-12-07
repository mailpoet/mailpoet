import { expect } from 'chai';
import { JSDOM } from 'jsdom';
import NodeModule from 'module';

type ModuleLoader = (
  request: string,
  parent: unknown,
  isMain: boolean,
) => unknown;
type ModuleWithLoader = Record<string, ModuleLoader>;
type TestRequire = ((path: string) => unknown) & {
  cache: Record<string, unknown>;
};
type TrackingModule = {
  trackPremiumActivatedFromUrl: (win: Window) => void;
};

const moduleLoadProperty = '_load';
const testRequire = (
  NodeModule as unknown as { createRequire: (path: string) => TestRequire }
).createRequire(`${process.cwd()}/package.json`);

let trackedEvents: string[] = [];
let trackingModule: TrackingModule;

const purgePremiumModules = () => {
  Object.keys(testRequire.cache)
    .filter((key) => key.includes('/common/premium-modal/'))
    .forEach((key) => delete testRequire.cache[key]);
};

const windowAt = (url: string) =>
  new JSDOM('<!doctype html><html><body></body></html>', { url })
    .window as unknown as Window;

describe('Premium activated tracking', () => {
  before(() => {
    const moduleWithLoader = NodeModule as unknown as ModuleWithLoader;
    const originalModuleLoad = moduleWithLoader[moduleLoadProperty];
    moduleWithLoader[moduleLoadProperty] = function loadModule(
      request: string,
      parent: unknown,
      isMain: boolean,
    ) {
      if (request === 'mailpoet') {
        return {
          MailPoet: {
            MailPoetComUrlFactory: {},
            trackEvent: (name: string) => trackedEvents.push(name),
          },
        };
      }
      return originalModuleLoad.apply(this, [request, parent, isMain]);
    };
    purgePremiumModules();
    trackingModule = testRequire(
      './assets/js/src/common/premium-modal/track-activation.ts',
    ) as TrackingModule;
    moduleWithLoader[moduleLoadProperty] = originalModuleLoad;
  });

  beforeEach(() => {
    trackedEvents = [];
  });

  after(() => {
    purgePremiumModules();
  });

  it('counts the activation once and removes the marker from the address', () => {
    const win = windowAt(
      'https://example.com/wp-admin/admin.php?page=mailpoet-settings&mailpoet_premium_activated=1#/premium',
    );

    trackingModule.trackPremiumActivatedFromUrl(win);
    trackingModule.trackPremiumActivatedFromUrl(win);

    expect(trackedEvents).to.deep.equal(['Premium activated']);
    expect(win.location.href).to.equal(
      'https://example.com/wp-admin/admin.php?page=mailpoet-settings#/premium',
    );
  });

  it('counts nothing without the marker', () => {
    const win = windowAt(
      'https://example.com/wp-admin/admin.php?page=mailpoet-settings#/premium',
    );

    trackingModule.trackPremiumActivatedFromUrl(win);

    expect(trackedEvents).to.deep.equal([]);
  });
});
