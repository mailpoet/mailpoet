import { expect } from 'chai';
import { JSDOM, VirtualConsole } from 'jsdom';
import NodeModule from 'module';
import React from 'react';
import { createRoot } from 'react-dom/client';

type ModuleLoader = (
  request: string,
  parent: unknown,
  isMain: boolean,
) => unknown;
type ModuleWithLoader = Record<string, ModuleLoader>;
type TestRequire = ((path: string) => unknown) & {
  cache: Record<string, unknown>;
};

const moduleLoadProperty = '_load';
const testRequire = (
  NodeModule as unknown as { createRequire: (path: string) => TestRequire }
).createRequire(`${process.cwd()}/package.json`);

const baseMailpoet = {
  apiVersion: 'v1',
  version: '5.47.1',
  hasValidPremiumKey: true,
  hasValidApiKey: true,
  subscribersLimitReached: false,
  subscribersCount: 10,
  subscribersLimit: 1000,
  isPremiumPluginInstalled: false,
  premiumActive: false,
  premiumPluginActivationUrl: '',
  premiumPluginVersion: null as string | null,
  premiumPluginOutOfDate: false,
  premiumInstallBlocker: null as string | null,
  isDotcom: false,
  premiumManagedByPlatform: false,
  pluginPartialKey: 'abc',
  currentWpUserEmail: 'a@example.com',
  MailPoetComUrlFactory: {
    getPurchasePlanUrl: () => 'https://account.mailpoet.com/',
    getUpgradeUrl: () => 'https://account.mailpoet.com/upgrade',
  },
  capabilities: {} as Record<string, { isRestricted: boolean }>,
  trackEvent: () => undefined,
  Ajax: { post: () => Promise.resolve({ data: {} }) },
};
const mailpoet = { ...baseMailpoet };

let dom: JSDOM;
let originalModuleLoad: ModuleLoader;
let root: ReturnType<typeof createRoot>;
let reloads = 0;

const patchedGlobals = [
  'window',
  'document',
  'navigator',
  'HTMLElement',
  'HTMLTextAreaElement',
  'Element',
  'Node',
  'IS_REACT_ACT_ENVIRONMENT',
] as const;
let savedGlobals: Record<string, PropertyDescriptor | undefined> = {};

const purgeModules = () => {
  Object.keys(testRequire.cache)
    .filter(
      (key) =>
        key.includes('/common/premium-modal/') ||
        key.includes('/common/premium-key/') ||
        key.includes('/common/premium-banner-with-upgrade/') ||
        key.includes('/analytics/components/tabs/orders/'),
    )
    .forEach((key) => delete testRequire.cache[key]);
};

const setupWindow = () => {
  savedGlobals = {};
  patchedGlobals.forEach((key) => {
    savedGlobals[key] = Object.getOwnPropertyDescriptor(global, key);
  });
  const virtualConsole = new VirtualConsole();
  virtualConsole.on('jsdomError', (error: Error) => {
    if (error.message.includes('navigation')) {
      reloads += 1;
    }
  });
  dom = new JSDOM('<!doctype html><html><body></body></html>', {
    url: 'https://example.com/wp-admin/admin.php',
    virtualConsole,
  });
  global.window = dom.window as unknown as Window & typeof globalThis;
  global.document = dom.window.document;
  Object.defineProperty(global, 'navigator', {
    configurable: true,
    value: dom.window.navigator,
  });
  global.HTMLElement = dom.window.HTMLElement;
  global.HTMLTextAreaElement = dom.window.HTMLTextAreaElement;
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
      delete global[key];
    }
  });
  savedGlobals = {};
};

function FakeButton({
  children,
  href,
  target,
  onClick,
}: {
  children?: React.ReactNode;
  href?: string;
  target?: string;
  onClick?: () => void;
}): JSX.Element {
  if (href) {
    return React.createElement('a', { href, target, onClick }, children);
  }
  return React.createElement('button', { type: 'button', onClick }, children);
}

function FakeModal({
  title,
  children,
}: {
  title: string;
  children?: React.ReactNode;
}): JSX.Element {
  return React.createElement(
    'div',
    { className: 'fake-modal' },
    React.createElement('h1', null, title),
    children,
  );
}

function FakeNotice({ children }: { children?: React.ReactNode }): JSX.Element {
  return React.createElement('div', { className: 'fake-notice' }, children);
}

const installModuleMocks = () => {
  const moduleWithLoader = NodeModule as unknown as ModuleWithLoader;
  originalModuleLoad = moduleWithLoader[moduleLoadProperty];
  moduleWithLoader[moduleLoadProperty] = function loadModule(
    request: string,
    parent: unknown,
    isMain: boolean,
  ) {
    if (request === '@wordpress/components') {
      return {
        Button: FakeButton,
        Modal: FakeModal,
        Notice: FakeNotice,
        Icon: () => null,
      };
    }
    if (request === '@wordpress/ui') {
      return { VisuallyHidden: () => null };
    }
    if (request === '../../ajax') {
      return { isErrorResponse: () => false };
    }
    if (request === 'mailpoet') {
      return { MailPoet: mailpoet };
    }
    if (request === 'common/button/button') {
      return { Button: FakeButton };
    }
    if (request === 'common/premium-required/premium-required') {
      return {
        PremiumRequired: ({
          message,
          actionButton,
        }: {
          message: React.ReactNode;
          actionButton: React.ReactNode;
        }) => React.createElement('div', null, message, actionButton),
      };
    }
    if (request === 'common/premium-modal') {
      return testRequire('./assets/js/src/common/premium-modal/index.tsx');
    }
    if (request === 'common/premium-key/key-messages') {
      return testRequire(
        './assets/js/src/common/premium-key/key-messages/premium-messages.tsx',
      );
    }
    if (request === 'settings/store/hooks') {
      return { useSelector: () => ({}) };
    }
    return originalModuleLoad.apply(this, [request, parent, isMain]);
  };
};

const renderModule = async (path: string, exportName: string) => {
  purgeModules();
  const module = testRequire(path) as Record<
    string,
    React.ComponentType<Record<string, unknown>>
  >;
  const container = document.createElement('div');
  document.body.appendChild(container);
  root = createRoot(container);
  await React.act(async () => {
    root.render(
      React.createElement(module[exportName], {
        message: 'Sample message',
        actionButton: React.createElement('a', null, 'Provided action'),
        capabilities: {},
      }),
    );
  });
};

const renderBanner = () =>
  renderModule(
    './assets/js/src/common/premium-banner-with-upgrade/premium-banner-with-upgrade.tsx',
    'PremiumBannerWithUpgrade',
  );

const renderOrdersUpgrade = () =>
  renderModule(
    './assets/js/src/automation/integrations/mailpoet/analytics/components/tabs/orders/upgrade.tsx',
    'Upgrade',
  );

const buttonLabels = () =>
  Array.from(document.querySelectorAll('button, a')).map((b) => b.textContent);

const clickFirstButton = async () => {
  await React.act(async () => {
    document.querySelector('button').click();
    await Promise.resolve();
  });
};

const hasModalTitle = (title: string) =>
  Array.from(document.querySelectorAll('h1')).some(
    (h) => h.textContent === title,
  );

describe('Premium entry points', function premiumEntryPoints() {
  this.timeout(20000);

  before(() => {
    setupWindow();
    installModuleMocks();
  });

  beforeEach(() => {
    Object.assign(mailpoet, baseMailpoet);
    reloads = 0;
  });

  afterEach(async () => {
    if (root) {
      await React.act(async () => {
        root.unmount();
      });
      root = undefined;
    }
    document.body.innerHTML = '';
  });

  after(() => {
    (NodeModule as unknown as ModuleWithLoader)[moduleLoadProperty] =
      originalModuleLoad;
    purgeModules();
    dom.window.close();
    restoreGlobals();
  });

  describe('premium banner', () => {
    it('offers to install Premium when it is not installed', async () => {
      await renderBanner();
      expect(buttonLabels()).to.include('Install MailPoet Premium');
      expect(buttonLabels()).to.not.include('Download MailPoet Premium plugin');

      await clickFirstButton();
      expect(hasModalTitle('Install MailPoet Premium')).to.equal(true);
      expect(document.querySelector('.fake-modal').textContent).to.not.contain(
        'Your current MailPoet plan includes advanced features',
      );
    });

    it('keeps the plan line in the modal when the plan must be upgraded', async () => {
      mailpoet.subscribersLimitReached = true;
      await renderModule(
        './assets/js/src/common/premium-key/key-messages/premium-messages.tsx',
        'PremiumMessageWithModal',
      );

      await clickFirstButton();
      expect(hasModalTitle('Subscribers limit reached')).to.equal(true);
      expect(document.querySelector('.fake-modal').textContent).to.contain(
        'Your current MailPoet plan includes advanced features',
      );
    });

    it('offers to update Premium when it is out of date', async () => {
      mailpoet.isPremiumPluginInstalled = true;
      mailpoet.premiumActive = true;
      mailpoet.premiumPluginVersion = '5.38.2';
      mailpoet.premiumPluginOutOfDate = true;
      await renderBanner();
      expect(buttonLabels()).to.include('Update MailPoet Premium');
      expect(buttonLabels()).to.not.include('Provided action');
      expect(document.body.textContent).to.contain(
        'MailPoet Premium needs an update to work with this version of MailPoet.',
      );
      expect(document.body.textContent).to.not.contain(
        'require the MailPoet Premium plugin to be installed and activated',
      );

      await clickFirstButton();
      expect(hasModalTitle('Update MailPoet Premium')).to.equal(true);
    });

    it('asks the developer or host when an out of date Premium cannot be updated', async () => {
      mailpoet.isPremiumPluginInstalled = true;
      mailpoet.premiumActive = true;
      mailpoet.premiumPluginVersion = '5.38.2';
      mailpoet.premiumPluginOutOfDate = true;
      mailpoet.premiumInstallBlocker = 'host_blocked';
      await renderBanner();
      expect(buttonLabels()).to.include('Ask your developer or host');
    });

    it('keeps the provided action for an out of date Premium the platform manages', async () => {
      mailpoet.premiumManagedByPlatform = true;
      mailpoet.isPremiumPluginInstalled = true;
      mailpoet.premiumActive = true;
      mailpoet.premiumPluginOutOfDate = true;
      await renderBanner();
      expect(buttonLabels()).to.deep.equal(['Provided action']);
    });

    it('offers the update for an out of date Premium on WordPress.com without a link', async () => {
      mailpoet.isDotcom = true;
      mailpoet.isPremiumPluginInstalled = true;
      mailpoet.premiumActive = true;
      mailpoet.premiumPluginVersion = '5.38.2';
      mailpoet.premiumPluginOutOfDate = true;
      await renderBanner();
      expect(buttonLabels()).to.include('Update MailPoet Premium');
      expect(buttonLabels()).to.not.include('Provided action');
      expect(document.body.textContent).to.contain(
        'MailPoet Premium needs an update to work with this version of MailPoet.',
      );
    });

    it('asks the site admin when the user cannot install plugins', async () => {
      mailpoet.premiumInstallBlocker = 'no_permission';
      await renderBanner();
      expect(buttonLabels()).to.include('Ask your site admin');

      await clickFirstButton();
      expect(hasModalTitle('Ask your site admin')).to.equal(true);
    });

    it('asks the developer or host when uploads are blocked', async () => {
      mailpoet.premiumInstallBlocker = 'host_blocked';
      await renderBanner();
      expect(buttonLabels()).to.include('Ask your developer or host');

      await clickFirstButton();
      expect(hasModalTitle('Ask your developer or host')).to.equal(true);
    });

    it('keeps the trunk Activate label when Premium is installed', async () => {
      mailpoet.isPremiumPluginInstalled = true;
      await renderBanner();
      expect(buttonLabels()).to.deep.equal([
        'Activate MailPoet Premium plugin',
      ]);
    });

    it('asks the site admin when the user cannot activate the installed Premium', async () => {
      mailpoet.isPremiumPluginInstalled = true;
      mailpoet.premiumInstallBlocker = 'no_permission';
      await renderBanner();
      expect(buttonLabels()).to.deep.equal(['Ask your site admin']);
    });

    it('uses the Activate label when the platform manages an inactive Premium', async () => {
      mailpoet.premiumManagedByPlatform = true;
      mailpoet.isPremiumPluginInstalled = true;
      mailpoet.premiumPluginOutOfDate = true;
      await renderBanner();
      expect(buttonLabels()).to.deep.equal([
        'Activate MailPoet Premium plugin',
      ]);
    });

    it('asks the site admin when the platform manages Premium and the user cannot activate it', async () => {
      mailpoet.premiumManagedByPlatform = true;
      mailpoet.isPremiumPluginInstalled = true;
      mailpoet.premiumInstallBlocker = 'no_permission';
      await renderBanner();
      expect(buttonLabels()).to.deep.equal(['Ask your site admin']);

      await clickFirstButton();
      expect(hasModalTitle('Ask your site admin')).to.equal(true);
    });

    it('uses the normal install label on WordPress.com without a link', async () => {
      mailpoet.isDotcom = true;
      await renderBanner();
      expect(buttonLabels()).to.include('Install MailPoet Premium');
      expect(buttonLabels()).to.not.include('Add MailPoet Premium');
    });
  });

  describe('automation analytics sample data banner', () => {
    it('opens the install modal when Premium is not installed', async () => {
      await renderOrdersUpgrade();
      expect(buttonLabels()).to.include('Install MailPoet Premium');

      await clickFirstButton();
      expect(hasModalTitle('Install MailPoet Premium')).to.equal(true);
    });

    it('opens the ask modal when the user cannot install plugins', async () => {
      mailpoet.premiumInstallBlocker = 'no_permission';
      await renderOrdersUpgrade();
      expect(buttonLabels()).to.include('Ask your site admin');

      await clickFirstButton();
      expect(hasModalTitle('Ask your site admin')).to.equal(true);
    });

    it('offers only Activate when the platform manages an inactive Premium', async () => {
      mailpoet.premiumManagedByPlatform = true;
      mailpoet.isPremiumPluginInstalled = true;
      await renderOrdersUpgrade();
      expect(document.body.textContent).to.contain(
        'MailPoet Premium is installed. Activate it to turn on your Premium features.',
      );
      expect(document.body.textContent).to.not.contain('three steps');
      expect(buttonLabels()).to.deep.equal(['Activate MailPoet Premium']);

      await clickFirstButton();
      expect(hasModalTitle('Activate MailPoet Premium')).to.equal(true);
      expect(hasModalTitle('Install MailPoet Premium')).to.equal(false);
      expect(
        document.querySelector('.mailpoet-premium-download-form'),
      ).to.equal(null);
      expect(buttonLabels()).to.include('Activate MailPoet Premium');
    });

    it('asks the site admin when the platform manages Premium and the user cannot activate it', async () => {
      mailpoet.premiumManagedByPlatform = true;
      mailpoet.isPremiumPluginInstalled = true;
      mailpoet.premiumInstallBlocker = 'no_permission';
      await renderOrdersUpgrade();
      expect(document.body.textContent).to.contain(
        'MailPoet Premium is installed, but your WordPress account can’t activate plugins.',
      );
      expect(buttonLabels()).to.deep.equal(['Ask your site admin']);

      await clickFirstButton();
      expect(hasModalTitle('Ask your site admin')).to.equal(true);
    });

    it('reloads the page straight away when Premium is already active', async () => {
      mailpoet.isPremiumPluginInstalled = true;
      mailpoet.premiumActive = true;
      await renderOrdersUpgrade();
      expect(buttonLabels()).to.include('Reload the page');

      await clickFirstButton();
      expect(reloads).to.equal(1);
      expect(document.querySelector('.fake-modal')).to.equal(null);
    });

    it('opens the upgrade link in a new tab when the plan needs upgrading', async () => {
      mailpoet.hasValidPremiumKey = false;
      await renderOrdersUpgrade();
      const link = document.querySelector('a');
      expect(link.getAttribute('href')).to.equal(
        'https://account.mailpoet.com/upgrade',
      );
      expect(link.getAttribute('target')).to.equal('_blank');
    });
  });
});
