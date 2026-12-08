import { expect } from 'chai';
import { JSDOM } from 'jsdom';
import NodeModule from 'module';
import sinon from 'sinon';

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

const eventIn = (win: Window, type: string) =>
  new (win as unknown as { Event: typeof Event }).Event(type);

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

  describe('with Mixpanel on the page', () => {
    type MixpanelWindow = Window & {
      mixpanel?: unknown;
      mixpanelIsLoaded?: boolean;
      mailpoetTracks?: { flushQueue: () => void };
    };
    const cleanUrl =
      'https://example.com/wp-admin/admin.php?page=mailpoet-settings';
    let clock: sinon.SinonFakeTimers;

    beforeEach(() => {
      clock = sinon.useFakeTimers();
    });

    afterEach(() => {
      clock.restore();
    });

    const markedWindow = (isLoaded?: boolean) => {
      const win = windowAt(
        `${cleanUrl}&mailpoet_premium_activated=1`,
      ) as MixpanelWindow;
      if (isLoaded !== undefined) {
        win.mixpanel = {};
        win.mixpanelIsLoaded = isLoaded;
      }
      return win;
    };

    it('sends at once when Mixpanel is already loaded', () => {
      const win = markedWindow(true);

      trackingModule.trackPremiumActivatedFromUrl(win);

      expect(trackedEvents).to.deep.equal(['Premium activated']);
      expect(win.location.href).to.equal(cleanUrl);
    });

    it('sends at once when Mixpanel is absent', () => {
      const win = markedWindow();

      trackingModule.trackPremiumActivatedFromUrl(win);

      expect(trackedEvents).to.deep.equal(['Premium activated']);
      expect(win.location.href).to.equal(cleanUrl);
    });

    it('waits for Mixpanel to load, then sends once', () => {
      const win = markedWindow(false);

      trackingModule.trackPremiumActivatedFromUrl(win);
      expect(trackedEvents).to.deep.equal([]);
      expect(win.location.href).to.equal(cleanUrl);

      clock.tick(1000);
      expect(trackedEvents).to.deep.equal([]);

      win.mixpanelIsLoaded = true;
      clock.tick(1000);
      clock.tick(10000);

      expect(trackedEvents).to.deep.equal(['Premium activated']);
      expect(clock.countTimers()).to.equal(0);
    });

    it('sends once after the limit when Mixpanel never loads', () => {
      const win = markedWindow(false);

      trackingModule.trackPremiumActivatedFromUrl(win);
      expect(win.location.href).to.equal(cleanUrl);
      clock.tick(4000);
      expect(trackedEvents).to.deep.equal([]);

      clock.tick(1000);
      clock.tick(10000);

      expect(trackedEvents).to.deep.equal(['Premium activated']);
      expect(clock.countTimers()).to.equal(0);
    });

    it('ignores changes to the system clock while waiting', () => {
      const win = markedWindow(false);

      trackingModule.trackPremiumActivatedFromUrl(win);
      clock.tick(200);
      clock.setSystemTime(Date.now() + 60000);
      clock.tick(200);
      clock.setSystemTime(Date.now() - 120000);
      clock.tick(1000);
      expect(trackedEvents).to.deep.equal([]);

      clock.tick(3500);
      expect(trackedEvents).to.deep.equal([]);

      clock.tick(100);
      expect(trackedEvents).to.deep.equal(['Premium activated']);
      expect(clock.countTimers()).to.equal(0);
    });

    it('sends at the first tick after the limit when timers are delayed', () => {
      const win = markedWindow(false);

      trackingModule.trackPremiumActivatedFromUrl(win);
      clock.tick(200);
      const delayedNow = performance.now() + 6000;
      const nowStub = sinon.stub(performance, 'now').returns(delayedNow);
      try {
        expect(trackedEvents).to.deep.equal([]);

        clock.tick(100);

        expect(trackedEvents).to.deep.equal(['Premium activated']);
        expect(clock.countTimers()).to.equal(0);
      } finally {
        nowStub.restore();
      }
    });

    it('sends and flushes Tracks at once when the page is left during the wait', () => {
      const win = markedWindow(false);
      let sentBeforeFlush: string[] = [];
      const flushQueue = sinon.spy(() => {
        sentBeforeFlush = [...trackedEvents];
      });
      win.mailpoetTracks = { flushQueue };

      trackingModule.trackPremiumActivatedFromUrl(win);
      clock.tick(1000);
      win.dispatchEvent(eventIn(win, 'pagehide'));

      expect(trackedEvents).to.deep.equal(['Premium activated']);
      expect(flushQueue.callCount).to.equal(1);
      expect(sentBeforeFlush).to.deep.equal(['Premium activated']);

      win.dispatchEvent(eventIn(win, 'pagehide'));
      clock.tick(10000);

      expect(trackedEvents).to.deep.equal(['Premium activated']);
      expect(flushQueue.callCount).to.equal(1);
      expect(clock.countTimers()).to.equal(0);
    });

    it('sends when the page is left and Tracks is not on the page', () => {
      const win = markedWindow(false);

      trackingModule.trackPremiumActivatedFromUrl(win);
      win.dispatchEvent(eventIn(win, 'pagehide'));

      expect(trackedEvents).to.deep.equal(['Premium activated']);
    });

    it('does not send again or flush on pagehide after Mixpanel loaded', () => {
      const win = markedWindow(false);
      const flushQueue = sinon.spy();
      win.mailpoetTracks = { flushQueue };

      trackingModule.trackPremiumActivatedFromUrl(win);
      win.mixpanelIsLoaded = true;
      clock.tick(1000);
      win.dispatchEvent(eventIn(win, 'pagehide'));

      expect(trackedEvents).to.deep.equal(['Premium activated']);
      expect(flushQueue.callCount).to.equal(0);
    });

    it('does not send again or flush on pagehide after the limit', () => {
      const win = markedWindow(false);
      const flushQueue = sinon.spy();
      win.mailpoetTracks = { flushQueue };

      trackingModule.trackPremiumActivatedFromUrl(win);
      clock.tick(5000);
      win.dispatchEvent(eventIn(win, 'pagehide'));

      expect(trackedEvents).to.deep.equal(['Premium activated']);
      expect(flushQueue.callCount).to.equal(0);
    });
  });

  it('counts nothing without the marker', () => {
    const win = windowAt(
      'https://example.com/wp-admin/admin.php?page=mailpoet-settings#/premium',
    );

    trackingModule.trackPremiumActivatedFromUrl(win);

    expect(trackedEvents).to.deep.equal([]);
  });
});
