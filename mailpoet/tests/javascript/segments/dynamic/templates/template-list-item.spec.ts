import { expect } from 'chai';
import { JSDOM } from 'jsdom';
import NodeModule from 'module';
import React from 'react';
import type { createRoot as CreateRoot } from 'react-dom/client';
import sinon from 'sinon';

type Template = {
  name: string;
  slug: string;
  description: string;
  category: string;
  isEssential: boolean;
  filters: Record<string, string>[];
};

type TemplateListItemModule = {
  TemplateListItem: React.ComponentType<{
    template: Template;
    onSelect: () => void;
  }>;
};

type ModuleLoader = (
  request: string,
  parent: unknown,
  isMain: boolean,
) => unknown;
type ModuleWithLoader = Record<string, ModuleLoader>;
type TestRequire = ((path: string) => unknown) & {
  cache: Record<string, unknown>;
};

type Plan = {
  hasValidPremiumKey: boolean;
  premiumActive: boolean;
  segmentFiltersLimit: number;
};

const moduleLoadProperty = '_load';
const testRequire = (
  NodeModule as unknown as { createRequire: (path: string) => TestRequire }
).createRequire(`${process.cwd()}/package.json`);

const freePlan: Plan = {
  hasValidPremiumKey: false,
  premiumActive: false,
  segmentFiltersLimit: 0,
};
const paidPlan: Plan = {
  hasValidPremiumKey: true,
  premiumActive: true,
  segmentFiltersLimit: 0,
};

const filter = { segmentType: 'userRole', action: 'subscribedDate' };
const multipleConditions: Template = {
  name: 'Unengaged Subscribers',
  slug: 'unengaged-subscribers',
  description: 'Contacts who have not interacted with your emails.',
  category: 'engagement',
  isEssential: true,
  filters: [filter, filter, filter],
};
const singleCondition: Template = {
  ...multipleConditions,
  name: 'Recently Subscribed',
  slug: 'recently-subscribed',
  filters: [filter],
};

const patchedGlobals = [
  'window',
  'document',
  'navigator',
  'HTMLElement',
  'Element',
  'Node',
  'IS_REACT_ACT_ENVIRONMENT',
] as const;

let dom: JSDOM;
let root: ReturnType<typeof CreateRoot>;
let savedGlobals: Record<string, PropertyDescriptor | undefined> = {};

const setupWindow = () => {
  patchedGlobals.forEach((key) => {
    savedGlobals[key] = Object.getOwnPropertyDescriptor(global, key);
  });
  dom = new JSDOM('<!doctype html><html><body></body></html>', {
    url: 'https://example.com/wp-admin/admin.php',
  });
  global.window = dom.window as unknown as Window & typeof globalThis;
  global.document = dom.window.document;
  Object.defineProperty(global, 'navigator', {
    configurable: true,
    value: dom.window.navigator,
  });
  global.HTMLElement = dom.window.HTMLElement;
  global.Element = dom.window.Element;
  global.Node = dom.window.Node;
  global.IS_REACT_ACT_ENVIRONMENT = true;
};

const restoreGlobals = () => {
  patchedGlobals.forEach((key) => {
    const saved = savedGlobals[key];
    if (saved) {
      Object.defineProperty(global, key, saved);
    } else {
      Reflect.deleteProperty(global, key);
    }
  });
  savedGlobals = {};
};

function FakeItem({
  name,
  badge,
  onClick,
}: {
  name: string;
  badge?: string;
  onClick: () => void;
}): JSX.Element {
  return React.createElement(
    'button',
    { type: 'button', 'data-badge': badge, onClick },
    name,
  );
}

function FakeModal({ children }: { children?: React.ReactNode }): JSX.Element {
  return React.createElement('div', { role: 'dialog' }, children);
}

function FakeButton({
  children,
  href,
}: {
  children?: React.ReactNode;
  href?: string;
}): JSX.Element {
  return React.createElement('a', { href }, children);
}

const purgeModules = () => {
  Object.keys(testRequire.cache)
    .filter(
      (key) =>
        key.includes('/common/premium-modal/') ||
        key.includes('/segments/dynamic/templates/'),
    )
    .forEach((key) => delete testRequire.cache[key]);
};

const loadModule = (plan: Plan): TemplateListItemModule => {
  const moduleWithLoader = NodeModule as unknown as ModuleWithLoader;
  const originalModuleLoad = moduleWithLoader[moduleLoadProperty];
  const mocks: Record<string, unknown> = {
    '@wordpress/components': {
      Button: FakeButton,
      Modal: FakeModal,
      Icon: () => null,
    },
    '@wordpress/ui': { VisuallyHidden: () => null },
    '../../ajax': { isErrorResponse: () => false },
    'common/templates': { Item: FakeItem },
    './templates': { getCategoryNameBySlug: (slug: string) => slug },
    mailpoet: {
      MailPoet: {
        version: '5.48.0',
        hasValidPremiumKey: plan.hasValidPremiumKey,
        hasValidApiKey: plan.hasValidPremiumKey,
        subscribersLimitReached: false,
        isPremiumPluginInstalled: plan.premiumActive,
        premiumActive: plan.premiumActive,
        premiumPluginOutOfDate: false,
        premiumInstallBlocker: null,
        premiumManagedByPlatform: false,
        MailPoetComUrlFactory: {
          getPurchasePlanUrl: () => 'https://account.mailpoet.com/purchase',
          getUpgradeUrl: () => 'https://account.mailpoet.com/upgrade',
        },
        capabilities: {
          segmentFilters: {
            isRestricted: plan.segmentFiltersLimit > 0,
            value: plan.segmentFiltersLimit,
          },
        },
        trackEvent: () => undefined,
      },
    },
  };
  purgeModules();
  moduleWithLoader[moduleLoadProperty] = function load(
    request: string,
    parent: unknown,
    isMain: boolean,
  ) {
    return (
      mocks[request] ??
      originalModuleLoad.apply(this, [request, parent, isMain])
    );
  };
  try {
    return testRequire(
      './assets/js/src/segments/dynamic/templates/template-list-item.tsx',
    ) as TemplateListItemModule;
  } finally {
    moduleWithLoader[moduleLoadProperty] = originalModuleLoad;
  }
};

const renderAndClick = async (plan: Plan, template: Template) => {
  const { TemplateListItem } = loadModule(plan);
  const { createRoot } = testRequire('react-dom/client') as {
    createRoot: typeof CreateRoot;
  };
  const onSelect = sinon.spy();
  const container = document.createElement('div');
  document.body.appendChild(container);
  root = createRoot(container);
  await React.act(async () => {
    root.render(React.createElement(TemplateListItem, { template, onSelect }));
  });
  const card = document.querySelector('button');
  const badge = card.getAttribute('data-badge');
  await React.act(async () => {
    card.dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
  });
  return {
    badge,
    selected: onSelect.callCount,
    upgradeUrl: document
      .querySelector('[role="dialog"] a[href]')
      ?.getAttribute('href'),
  };
};

describe('segment template list item', function templateListItem() {
  this.timeout(20000);

  beforeEach(setupWindow);

  afterEach(async () => {
    await React.act(async () => {
      root?.unmount();
    });
    purgeModules();
    dom.window.close();
    restoreGlobals();
  });

  it('offers a plan instead of creating a segment with several conditions on the free plan', async () => {
    expect(await renderAndClick(freePlan, multipleConditions)).to.deep.equal({
      badge: 'premium',
      selected: 0,
      upgradeUrl: 'https://account.mailpoet.com/purchase',
    });
  });

  it('offers an upgrade when the template has more conditions than the plan allows', async () => {
    const limitedPlan = { ...paidPlan, segmentFiltersLimit: 1 };

    expect(await renderAndClick(limitedPlan, multipleConditions)).to.deep.equal(
      {
        badge: 'premium',
        selected: 0,
        upgradeUrl: 'https://account.mailpoet.com/upgrade',
      },
    );
  });

  it('creates segments the plan allows', async () => {
    const created = {
      badge: 'essential',
      selected: 1,
      upgradeUrl: undefined,
    };

    expect(await renderAndClick(freePlan, singleCondition)).to.deep.equal(
      created,
    );
    await React.act(async () => {
      root.unmount();
    });
    document.body.innerHTML = '';
    expect(await renderAndClick(paidPlan, multipleConditions)).to.deep.equal(
      created,
    );
  });
});
