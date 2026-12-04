import { JSDOM } from 'jsdom';
import NodeModule from 'module';
import React from 'react';
import { createRoot } from 'react-dom/client';
import sinon from 'sinon';

type PageModule = { CampaignStatsPage: React.ComponentType };
type ModuleLoader = (
  request: string,
  parent: unknown,
  isMain: boolean,
) => unknown;
type ModuleWithLoader = Record<string, ModuleLoader>;
type TestRequire = {
  (path: string): unknown;
  cache: Record<string, unknown>;
  resolve: (path: string) => string;
};
type AjaxChain = {
  always: (callback: () => void) => AjaxChain;
  done: (callback: (response: unknown) => void) => AjaxChain;
  fail: (callback: (response: unknown) => void) => AjaxChain;
};

const pagePath = './assets/js/src/newsletters/campaign-stats/page.tsx';
const moduleLoadProperty = '_load';
const testRequire = (
  NodeModule as unknown as { createRequire: (path: string) => TestRequire }
).createRequire(`${process.cwd()}/package.json`);

// Stop answering after a few calls, so a reload loop ends and the test can
// count the calls.
const maxAnsweredCalls = 3;

let dom: JSDOM;
let pageModule: PageModule;
let originalModuleLoad: ModuleLoader;
let routeParams: Record<string, string> = {};
const ajaxPost = sinon.spy((): AjaxChain => {
  const answered = ajaxPost.callCount <= maxAnsweredCalls;
  const response = {
    data: { id: '1', subject: 'Hello', queue: null, statistics: {} },
  };
  const chain: AjaxChain = {
    always: (callback) => {
      if (answered) void Promise.resolve().then(callback);
      return chain;
    },
    done: (callback) => {
      if (answered) void Promise.resolve().then(() => callback(response));
      return chain;
    },
    fail: () => chain,
  };
  return chain;
});

const navigateCalls: unknown[][] = [];
const navigate = (...args: unknown[]) => {
  navigateCalls.push(args);
};
const wrapper = ({ children }: { children?: React.ReactNode }) =>
  React.createElement('div', null, children);

const setupWindow = () => {
  dom = new JSDOM('<!doctype html><html><body></body></html>', {
    url: 'https://example.com/wp-admin/admin.php',
  });
  global.window = dom.window as unknown as Window & typeof globalThis;
  global.document = dom.window.document;
  global.HTMLElement = dom.window.HTMLElement;
  global.Element = dom.window.Element;
  global.Node = dom.window.Node;
  global.IS_REACT_ACT_ENVIRONMENT = true;
  window.scrollTo = () => undefined;
  (
    window as { mailpoet_display_detailed_stats?: boolean }
  ).mailpoet_display_detailed_stats = true;
};

const stubs: Record<string, unknown> = {
  mailpoet: {
    MailPoet: {
      Ajax: { post: ajaxPost },
      Modal: { loading: () => undefined },
      Notice: { showApiErrorNotice: () => undefined },
      apiVersion: 'v1',
      isWoocommerceActive: false,
    },
  },
  'wp-js-hooks': { Hooks: { applyFilters: () => null } },
  'react-router-dom': {
    useParams: () => routeParams,
    useLocation: () => ({ pathname: '/', search: '' }),
    useNavigate: () => navigate,
  },
  'common/top-bar/top-bar': { TopBarWithBoundary: () => null },
  'common/remove-wrap-margin/remove-wrap-margin': {
    RemoveWrapMargin: () => null,
  },
  'common/tabs/tabs': { Tabs: wrapper },
  'common/tabs/tab': { Tab: wrapper },
  common: { ErrorBoundary: wrapper },
  'newsletters/timezone-campaign': { isTimezoneCampaignQueue: () => false },
  './newsletter-general-stats': { NewsletterGeneralStats: () => null },
  './newsletter-stats-info': { NewsletterStatsInfo: () => null },
  './premium-banner': { PremiumBanner: () => null },
  './timezone-schedule': { TimezoneSchedule: () => null },
};

const installModuleMocks = () => {
  const moduleWithLoader = NodeModule as unknown as ModuleWithLoader;
  originalModuleLoad = moduleWithLoader[moduleLoadProperty];
  moduleWithLoader[moduleLoadProperty] = function loadModule(
    request: string,
    parent: unknown,
    isMain: boolean,
  ) {
    if (request in stubs) {
      return stubs[request];
    }
    return originalModuleLoad.apply(this, [request, parent, isMain]);
  };
};

const restoreModuleMocks = () => {
  (NodeModule as unknown as ModuleWithLoader)[moduleLoadProperty] =
    originalModuleLoad;
};

// Each round lets one answered request finish and start the next one.
const settleRequests = async (rounds: number): Promise<void> => {
  if (rounds === 0) return;
  await React.act(async () => {
    await new Promise((resolve) => {
      setTimeout(resolve, 0);
    });
  });
  await settleRequests(rounds - 1);
};

const renderPage = async (id: string) => {
  routeParams = { id, '*': 'bounces' };
  const rootElement = document.createElement('div');
  document.body.appendChild(rootElement);
  const root = createRoot(rootElement);
  await React.act(async () => {
    root.render(React.createElement(pageModule.CampaignStatsPage));
  });
  await settleRequests(maxAnsweredCalls + 1);
  const text = rootElement.textContent;
  await React.act(async () => {
    root.unmount();
  });
  rootElement.remove();
  return text;
};

describe('CampaignStatsPage', function campaignStatsPageSuite() {
  this.timeout(20000);

  before(() => {
    setupWindow();
    installModuleMocks();
    pageModule = testRequire(pagePath) as PageModule;
    restoreModuleMocks();
  });

  beforeEach(() => {
    ajaxPost.resetHistory();
    navigateCalls.length = 0;
  });

  after(() => {
    delete testRequire.cache[testRequire.resolve(pagePath)];
    dom.window.close();
    delete (global as { document?: unknown }).document;
    delete (global as { window?: unknown }).window;
    delete (global as { Element?: unknown }).Element;
    delete (global as { HTMLElement?: unknown }).HTMLElement;
    delete (global as { Node?: unknown }).Node;
  });

  ['1?x=1', '0x10', '1e3', ' 1'].forEach((id) => {
    it(`loads nothing for the email ID "${id}"`, async () => {
      const text = await renderPage(id);

      expect(ajaxPost.callCount).to.equal(0);
      expect(text).to.contain('This email does not exist.');
    });
  });

  it('loads the email once when the ID has a leading zero', async () => {
    await renderPage('01');

    expect(ajaxPost.callCount).to.equal(1);
    expect(ajaxPost.firstCall.args[0]).to.deep.include({
      endpoint: 'stats',
      data: { id: 1, accept: 'all' },
    });
  });

  it('keeps the requested tab while another email loads', async () => {
    routeParams = { id: '1', '*': 'bounces' };
    const rootElement = document.createElement('div');
    document.body.appendChild(rootElement);
    const root = createRoot(rootElement);
    await React.act(async () => {
      root.render(React.createElement(pageModule.CampaignStatsPage));
    });
    await settleRequests(1);
    navigateCalls.length = 0;

    routeParams = { id: '2', '*': 'timezones' };
    await React.act(async () => {
      root.render(React.createElement(pageModule.CampaignStatsPage));
    });

    expect(navigateCalls).to.deep.equal([]);
    await React.act(async () => {
      root.unmount();
    });
    rootElement.remove();
  });

  it('stays on the error when the ID changes to one that is not a whole number', async () => {
    routeParams = { id: '1', '*': 'bounces' };
    const rootElement = document.createElement('div');
    document.body.appendChild(rootElement);
    const root = createRoot(rootElement);
    await React.act(async () => {
      root.render(React.createElement(pageModule.CampaignStatsPage));
    });
    await settleRequests(1);
    navigateCalls.length = 0;

    routeParams = { id: 'abc', '*': 'timezones' };
    await React.act(async () => {
      root.render(React.createElement(pageModule.CampaignStatsPage));
    });

    expect(navigateCalls).to.deep.equal([]);
    expect(rootElement.textContent).to.contain('This email does not exist.');
    await React.act(async () => {
      root.unmount();
    });
    rootElement.remove();
  });
});
