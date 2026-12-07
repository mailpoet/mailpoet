import { expect } from 'chai';
import { JSDOM } from 'jsdom';
import NodeModule from 'module';
import React from 'react';
import { createRoot } from 'react-dom/client';

type MessagesModule = {
  PremiumMessages: React.ComponentType<{ canUseSuccessClass: boolean }>;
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
  isPremiumPluginInstalled: false,
  premiumActive: false,
  premiumPluginActivationUrl: '',
  premiumPluginVersion: null as string | null,
  premiumPluginOutOfDate: false,
  premiumInstallBlocker: null as string | null,
  isDotcom: false,
  premiumManagedByPlatform: false,
  MailPoetComUrlFactory: {
    getPurchasePlanUrl: () => 'https://account.mailpoet.com/',
    getUpgradeUrl: () => 'https://account.mailpoet.com/upgrade',
  },
  capabilities: {},
  trackEvent: () => undefined,
  Ajax: { post: () => Promise.resolve({ data: {} }) },
};
const mailpoet = { ...baseMailpoet };
let premiumStatus: number;

let dom: JSDOM;
let originalModuleLoad: ModuleLoader;
let messagesModule: MessagesModule;
let PremiumStatus: Record<string, number>;
let root: ReturnType<typeof createRoot>;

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
        key.includes('/settings/store/'),
    )
    .forEach((key) => delete testRequire.cache[key]);
};

const setupWindow = () => {
  savedGlobals = {};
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
  onClick,
}: {
  children?: React.ReactNode;
  href?: string;
  onClick?: () => void;
}): JSX.Element {
  if (href) {
    return React.createElement('a', { href, onClick }, children);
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

const installModuleMocks = () => {
  const moduleWithLoader = NodeModule as unknown as ModuleWithLoader;
  originalModuleLoad = moduleWithLoader[moduleLoadProperty];
  moduleWithLoader[moduleLoadProperty] = function loadModule(
    request: string,
    parent: unknown,
    isMain: boolean,
  ) {
    if (request === '@wordpress/components') {
      return { Button: FakeButton, Modal: FakeModal, Icon: () => null };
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
    if (request === 'settings/store/hooks') {
      return {
        useSelector: () => ({ premiumStatus }),
      };
    }
    return originalModuleLoad.apply(this, [request, parent, isMain]);
  };
};

const render = async (status: string) => {
  premiumStatus = PremiumStatus[status];
  const container = document.createElement('div');
  document.body.appendChild(container);
  root = createRoot(container);
  await React.act(async () => {
    root.render(
      React.createElement(messagesModule.PremiumMessages, {
        canUseSuccessClass: true,
      }),
    );
  });
};

const findByText = (selector: string, text: string) =>
  Array.from(document.querySelectorAll<HTMLElement>(selector)).find(
    (element) => element.textContent === text,
  );

const errorLine = () =>
  document.querySelector('.mailpoet_install_premium_message')?.textContent;

const buttonLabels = () =>
  Array.from(document.querySelectorAll('button')).map((b) => b.textContent);

const clickButton = async () => {
  await React.act(async () => {
    document.querySelector('button').click();
    await Promise.resolve();
  });
};

describe('Key Activation premium messages', function premiumKeyMessages() {
  this.timeout(20000);

  before(() => {
    setupWindow();
    installModuleMocks();
    purgeModules();
    messagesModule = testRequire(
      './assets/js/src/common/premium-key/key-messages/premium-messages.tsx',
    ) as MessagesModule;
    ({ PremiumStatus } = testRequire(
      './assets/js/src/settings/store/types.ts',
    ) as { PremiumStatus: Record<string, number> });
    (NodeModule as unknown as ModuleWithLoader)[moduleLoadProperty] =
      originalModuleLoad;
  });

  beforeEach(() => {
    Object.assign(mailpoet, baseMailpoet);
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
    purgeModules();
    dom.window.close();
    restoreGlobals();
  });

  it('offers to install Premium when it is not installed', async () => {
    await render('VALID_PREMIUM_PLUGIN_NOT_INSTALLED');

    expect(errorLine()).to.equal('MailPoet Premium isn’t installed yet.');
    expect(buttonLabels()).to.deep.equal(['Install MailPoet Premium']);

    await clickButton();
    expect(findByText('h1', 'Install MailPoet Premium')).to.not.equal(
      undefined,
    );
    expect(document.body.textContent).to.contain(
      'Your plan includes MailPoet Premium. Install it in three steps.',
    );
    expect(document.body.textContent).to.not.contain(
      'Your current MailPoet plan includes advanced features',
    );
  });

  it('offers to update Premium when it is out of date', async () => {
    mailpoet.isPremiumPluginInstalled = true;
    mailpoet.premiumPluginVersion = '5.38.2';
    mailpoet.premiumPluginOutOfDate = true;
    await render('VALID_PREMIUM_PLUGIN_OUT_OF_DATE');

    expect(errorLine()).to.equal(
      'MailPoet Premium 5.38 is older than MailPoet 5.47.',
    );
    expect(buttonLabels()).to.deep.equal(['Update MailPoet Premium']);

    await clickButton();
    expect(findByText('h1', 'Update MailPoet Premium')).to.not.equal(undefined);
    expect(document.body.textContent).to.not.contain(
      'Your current MailPoet plan includes advanced features',
    );
  });

  it('tells a user without permission to ask the site admin', async () => {
    mailpoet.premiumInstallBlocker = 'no_permission';
    await render('VALID_PREMIUM_PLUGIN_NOT_INSTALLED');

    expect(errorLine()).to.equal(
      'MailPoet Premium isn’t installed, and your account can’t install plugins.',
    );
    expect(buttonLabels()).to.deep.equal(['Ask your site admin']);

    await clickButton();
    expect(findByText('h1', 'Ask your site admin')).to.not.equal(undefined);
  });

  it('tells a blocked site to ask the developer or host', async () => {
    mailpoet.premiumInstallBlocker = 'host_blocked';
    await render('VALID_PREMIUM_PLUGIN_NOT_INSTALLED');

    expect(errorLine()).to.equal(
      'MailPoet Premium isn’t installed, and plugin uploads are turned off on this site.',
    );
    expect(buttonLabels()).to.deep.equal(['Ask your developer or host']);

    await clickButton();
    expect(findByText('h1', 'Ask your developer or host')).to.not.equal(
      undefined,
    );
  });

  it('keeps the out of date line and asks when updating is blocked', async () => {
    mailpoet.isPremiumPluginInstalled = true;
    mailpoet.premiumPluginVersion = '5.38.2';
    mailpoet.premiumPluginOutOfDate = true;
    mailpoet.premiumInstallBlocker = 'host_blocked';
    await render('VALID_PREMIUM_PLUGIN_OUT_OF_DATE');

    expect(errorLine()).to.equal(
      'MailPoet Premium 5.38 is older than MailPoet 5.47.',
    );
    expect(buttonLabels()).to.deep.equal(['Ask your developer or host']);

    await clickButton();
    expect(findByText('h1', 'Ask your developer or host')).to.not.equal(
      undefined,
    );
  });

  it('asks the site admin when the platform manages Premium and the user cannot activate it', async () => {
    mailpoet.premiumManagedByPlatform = true;
    mailpoet.isPremiumPluginInstalled = true;
    mailpoet.premiumInstallBlocker = 'no_permission';
    await render('VALID_PREMIUM_PLUGIN_NOT_ACTIVE');

    expect(buttonLabels()).to.deep.equal(['Ask your site admin']);

    await clickButton();
    expect(findByText('h1', 'Ask your site admin')).to.not.equal(undefined);
    expect(document.body.textContent).to.contain(
      'MailPoet Premium is installed, but your WordPress account can’t activate plugins.',
    );
  });

  it('keeps the install text on a managed site even with a stale blocker', async () => {
    mailpoet.premiumManagedByPlatform = true;
    mailpoet.premiumInstallBlocker = 'no_permission';
    await render('VALID_PREMIUM_PLUGIN_NOT_INSTALLED');

    expect(errorLine()).to.equal('MailPoet Premium isn’t installed yet.');
    expect(buttonLabels()).to.deep.equal(['Install MailPoet Premium']);
  });

  it('asks the host on WordPress.com without a link when uploads are blocked', async () => {
    mailpoet.isDotcom = true;
    mailpoet.premiumInstallBlocker = 'host_blocked';
    await render('VALID_PREMIUM_PLUGIN_NOT_INSTALLED');

    expect(errorLine()).to.equal(
      'MailPoet Premium isn’t installed, and plugin uploads are turned off on this site.',
    );
    expect(buttonLabels()).to.deep.equal(['Ask your developer or host']);
  });

  it('offers the normal install on WordPress.com without a link', async () => {
    mailpoet.isDotcom = true;
    await render('VALID_PREMIUM_PLUGIN_NOT_INSTALLED');

    expect(errorLine()).to.equal('MailPoet Premium isn’t installed yet.');
    expect(buttonLabels()).to.deep.equal(['Install MailPoet Premium']);
  });

  it('keeps the trunk text when Premium is installed but not active', async () => {
    mailpoet.isPremiumPluginInstalled = true;
    await render('VALID_PREMIUM_PLUGIN_NOT_ACTIVE');

    expect(errorLine()).to.equal(
      'MailPoet Premium is installed but not activated.',
    );
    expect(buttonLabels()).to.deep.equal(['Activate MailPoet Premium plugin']);

    await clickButton();
    expect(findByText('h1', 'Install MailPoet Premium')).to.not.equal(
      undefined,
    );
    expect(document.body.textContent).to.not.contain(
      'Your current MailPoet plan includes advanced features',
    );
  });

  it('opens only Activate when the platform manages an inactive Premium', async () => {
    mailpoet.premiumManagedByPlatform = true;
    mailpoet.isPremiumPluginInstalled = true;
    mailpoet.premiumPluginActivationUrl = 'https://example.com/activate';
    await render('VALID_PREMIUM_PLUGIN_NOT_ACTIVE');

    expect(buttonLabels()).to.deep.equal(['Activate MailPoet Premium plugin']);

    await clickButton();
    expect(findByText('h1', 'Activate MailPoet Premium')).to.not.equal(
      undefined,
    );
    expect(document.body.textContent).to.contain(
      'MailPoet Premium is installed. Activate it to turn on your Premium features.',
    );
    expect(document.body.textContent).to.not.contain('three steps');
    expect(document.querySelector('.mailpoet-premium-download-form')).to.equal(
      null,
    );
    expect(findByText('a', 'Activate MailPoet Premium')).to.not.equal(
      undefined,
    );
  });

  it('asks the site admin when the user cannot activate the installed Premium', async () => {
    mailpoet.isPremiumPluginInstalled = true;
    mailpoet.premiumInstallBlocker = 'no_permission';
    await render('VALID_PREMIUM_PLUGIN_NOT_ACTIVE');

    expect(errorLine()).to.equal(
      'MailPoet Premium is installed but not activated.',
    );
    expect(buttonLabels()).to.deep.equal(['Ask your site admin']);

    await clickButton();
    expect(findByText('h1', 'Ask your site admin')).to.not.equal(undefined);
  });

  it('keeps the trunk text when Premium is active', async () => {
    await render('VALID_PREMIUM_PLUGIN_ACTIVE');

    expect(document.body.textContent).to.equal('MailPoet Premium is active');
    expect(buttonLabels()).to.deep.equal([]);
  });
});
