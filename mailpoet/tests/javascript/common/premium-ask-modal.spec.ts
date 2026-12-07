import { expect } from 'chai';
import { JSDOM } from 'jsdom';
import NodeModule from 'module';
import React from 'react';
import type { createRoot as CreateRoot } from 'react-dom/client';
import sinon from 'sinon';

type ModalModule = {
  PremiumModal: React.ComponentType<{
    data?: Record<string, unknown>;
    onRequestClose: () => void;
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

const moduleLoadProperty = '_load';
const testRequire = (
  NodeModule as unknown as { createRequire: (path: string) => TestRequire }
).createRequire(`${process.cwd()}/package.json`);

let dom: JSDOM;
let originalModuleLoad: ModuleLoader;
let modalModule: ModalModule;
let createRoot: typeof CreateRoot;
let root: ReturnType<typeof CreateRoot>;
let ajaxActions: string[] = [];
let closed = 0;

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

const purgePremiumModules = () => {
  Object.keys(testRequire.cache)
    .filter((key) => key.includes('/common/premium-modal/'))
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
  type,
  disabled,
}: {
  children?: React.ReactNode;
  href?: string;
  onClick?: () => void;
  type?: 'submit' | 'button';
  disabled?: boolean;
}): JSX.Element {
  if (href) {
    return React.createElement('a', { href, onClick }, children);
  }
  return React.createElement(
    'button',
    { type: type === 'submit' ? 'submit' : 'button', onClick, disabled },
    children,
  );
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
      return {
        MailPoet: {
          apiVersion: 'v1',
          version: '5.47.1',
          hasValidPremiumKey: true,
          hasValidApiKey: true,
          subscribersLimitReached: false,
          isPremiumPluginInstalled: false,
          premiumActive: false,
          premiumPluginActivationUrl: '',
          premiumPluginVersion: null,
          premiumPluginOutOfDate: false,
          premiumInstallBlocker: null,
          premiumManagedByPlatform: false,
          MailPoetComUrlFactory: {
            getPurchasePlanUrl: () => 'https://account.mailpoet.com/',
            getUpgradeUrl: () => 'https://account.mailpoet.com/upgrade',
          },
          capabilities: {},
          trackEvent: () => undefined,
          Ajax: {
            post: ({ action }: { action: string }) => {
              ajaxActions.push(action);
              return Promise.resolve({ data: {} });
            },
          },
        },
      };
    }
    return originalModuleLoad.apply(this, [request, parent, isMain]);
  };
};

const restoreModuleMocks = () => {
  (NodeModule as unknown as ModuleWithLoader)[moduleLoadProperty] =
    originalModuleLoad;
};

const blockedData = (
  blocker: 'no_permission' | 'host_blocked',
  outOfDate: boolean,
) => ({
  hasValidPremiumKey: true,
  hasValidApiKey: true,
  subscribersLimitReached: false,
  premiumManagedByPlatform: false,
  premiumInstalled: outOfDate,
  premiumActive: outOfDate,
  premiumOutOfDate: outOfDate,
  premiumVersion: outOfDate ? '5.38.2' : null,
  premiumInstallBlocker: blocker,
  freeVersion: '5.47.1',
});

const renderModal = async (
  blocker: 'no_permission' | 'host_blocked',
  outOfDate = false,
) => {
  const container = document.createElement('div');
  document.body.appendChild(container);
  root = createRoot(container);
  await React.act(async () => {
    root.render(
      React.createElement(modalModule.PremiumModal, {
        data: blockedData(blocker, outOfDate),
        onRequestClose: () => {
          closed += 1;
        },
      }),
    );
  });
};

const findByText = (selector: string, text: string) =>
  Array.from(document.querySelectorAll<HTMLElement>(selector)).find(
    (element) => element.textContent === text,
  );

const textarea = () => document.querySelector('textarea');

const click = async (element: HTMLElement) => {
  await React.act(async () => {
    element.click();
    await Promise.resolve();
  });
};

const type = (value: string) => {
  textarea().value = value;
};

const setClipboard = (clipboard: unknown) => {
  Object.defineProperty(dom.window.navigator, 'clipboard', {
    configurable: true,
    value: clipboard,
  });
};

describe('Premium ask modals', function premiumAskModals() {
  this.timeout(20000);

  before(() => {
    setupWindow();
    ({ createRoot } = testRequire('react-dom/client') as {
      createRoot: typeof CreateRoot;
    });
    installModuleMocks();
    purgePremiumModules();
    modalModule = testRequire(
      './assets/js/src/common/premium-modal/index.tsx',
    ) as ModalModule;
    restoreModuleMocks();
  });

  beforeEach(() => {
    ajaxActions = [];
    closed = 0;
  });

  afterEach(async () => {
    sinon.restore();
    if (root) {
      await React.act(async () => {
        root.unmount();
      });
      root = undefined;
    }
    document.body.innerHTML = '';
    setClipboard(undefined);
  });

  after(() => {
    purgePremiumModules();
    dom.window.close();
    restoreGlobals();
  });

  it('asks the site admin when the user cannot install plugins', async () => {
    await renderModal('no_permission');

    expect(findByText('h1', 'Ask your site admin')).to.not.equal(undefined);
    expect(document.body.textContent).to.contain(
      'Your plan includes MailPoet Premium, but your WordPress account can’t install plugins. Ask a site administrator to install and activate it.',
    );
    expect(document.querySelector('label').textContent).to.equal(
      'Message for your site administrator',
    );
    expect(textarea().value).to.equal(
      'Our MailPoet plan includes MailPoet Premium, but I can’t install plugins. Could you install and activate it? Open MailPoet in WordPress and follow the steps to install MailPoet Premium.',
    );
    expect(document.body.textContent).to.contain(
      'You can edit it before copying.',
    );
    expect(findByText('button', 'Close')).to.not.equal(undefined);
    expect(findByText('button', 'Copy message')).to.not.equal(undefined);
  });

  it('asks the developer or host when the site blocks file changes', async () => {
    await renderModal('host_blocked');

    expect(findByText('h1', 'Ask your developer or host')).to.not.equal(
      undefined,
    );
    expect(document.body.textContent).to.contain(
      'Your plan includes MailPoet Premium, but this site doesn’t allow plugin uploads in WordPress. Ask whoever manages your site’s code, usually your developer or host, to add and activate it.',
    );
    expect(document.querySelector('label').textContent).to.equal(
      'Message for your developer or host',
    );
    expect(textarea().value).to.equal(
      'Our MailPoet plan includes MailPoet Premium, but our site doesn’t allow plugin uploads in WordPress. Could you add MailPoet Premium to the site’s plugins and activate it? It needs to be version 5.47 to match our MailPoet. You can download it from our MailPoet account, or ask MailPoet support for the file.',
    );
  });

  it('asks the site admin to update an out of date Premium', async () => {
    await renderModal('no_permission', true);

    expect(findByText('h1', 'Ask your site admin')).to.not.equal(undefined);
    expect(document.body.textContent).to.contain(
      'Your plan includes MailPoet Premium, but it needs an update and your WordPress account can’t install plugins. Ask a site administrator to update it.',
    );
    expect(textarea().value).to.equal(
      'Our MailPoet plan includes MailPoet Premium, but our version is out of date and I can’t install plugins. Could you update MailPoet Premium to version 5.47? Open MailPoet in WordPress and follow the steps to update MailPoet Premium.',
    );
  });

  it('asks the developer or host to update an out of date Premium', async () => {
    await renderModal('host_blocked', true);

    expect(findByText('h1', 'Ask your developer or host')).to.not.equal(
      undefined,
    );
    expect(document.body.textContent).to.contain(
      'Your plan includes MailPoet Premium, but it needs an update and this site doesn’t allow plugin uploads in WordPress. Ask whoever manages your site’s code, usually your developer or host, to update it.',
    );
    expect(textarea().value).to.equal(
      'Our MailPoet plan includes MailPoet Premium, but our version is out of date and our site doesn’t allow plugin uploads in WordPress. Could you update MailPoet Premium to version 5.47 to match our MailPoet? You can download it from our MailPoet account, or ask MailPoet support for the file.',
    );
  });

  it('asks the site admin to activate an installed Premium', async () => {
    const container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    await React.act(async () => {
      root.render(
        React.createElement(modalModule.PremiumModal, {
          data: {
            ...blockedData('no_permission', false),
            premiumInstalled: true,
          },
          onRequestClose: () => undefined,
        }),
      );
    });

    expect(findByText('h1', 'Ask your site admin')).to.not.equal(undefined);
    expect(document.body.textContent).to.contain(
      'MailPoet Premium is installed, but your WordPress account can’t activate plugins. Ask a site administrator to activate it.',
    );
    expect(textarea().value).to.equal(
      'Our MailPoet plan includes MailPoet Premium. It’s installed, but I can’t activate plugins. Could you activate MailPoet Premium on the Plugins screen?',
    );
  });

  it('never asks the server for the download form', async () => {
    await renderModal('host_blocked');

    expect(textarea()).to.not.equal(null);
    expect(ajaxActions).to.not.include('getDownloadForm');
    expect(document.querySelector('form')).to.equal(null);
    expect(findByText('button', 'Cancel')).to.equal(undefined);
  });

  it('copies the edited text and shows Copied for 2 seconds', async () => {
    const clock = sinon.useFakeTimers({
      toFake: ['setTimeout', 'clearTimeout'],
    });
    const written: string[] = [];
    setClipboard({
      writeText: (text: string) => {
        written.push(text);
        return Promise.resolve();
      },
    });
    await renderModal('no_permission');
    type('Please install Premium for us.');

    await click(findByText('button', 'Copy message'));

    expect(written).to.deep.equal(['Please install Premium for us.']);
    expect(findByText('button', 'Copied')).to.not.equal(undefined);

    await React.act(async () => {
      clock.tick(2000);
    });
    expect(findByText('button', 'Copy message')).to.not.equal(undefined);
  });

  it('selects the text when the Clipboard API is missing', async () => {
    setClipboard(undefined);
    await renderModal('no_permission');
    type('Edited note');

    await click(findByText('button', 'Copy message'));

    const field = textarea();
    expect(field.selectionStart).to.equal(0);
    expect(field.selectionEnd).to.equal('Edited note'.length);
    expect(findByText('button', 'Copy message')).to.not.equal(undefined);
  });

  it('selects the text when the Clipboard API rejects', async () => {
    setClipboard({ writeText: () => Promise.reject(new Error('denied')) });
    await renderModal('host_blocked');

    await click(findByText('button', 'Copy message'));

    const field = textarea();
    expect(field.selectionStart).to.equal(0);
    expect(field.selectionEnd).to.equal(field.value.length);
    expect(findByText('button', 'Copy message')).to.not.equal(undefined);
  });

  it('focuses the textarea when it falls back to selecting', async () => {
    setClipboard(undefined);
    await renderModal('no_permission');

    await click(findByText('button', 'Copy message'));

    expect(document.activeElement).to.equal(textarea());
  });

  it('announces Copied in a polite live region and stays quiet on fallback', async () => {
    setClipboard({ writeText: () => Promise.resolve() });
    await renderModal('no_permission');
    const status = document.querySelector('[aria-live="polite"]');
    expect(status.textContent).to.equal('');

    await click(findByText('button', 'Copy message'));
    expect(status.textContent).to.equal('Copied');

    setClipboard(undefined);
    await React.act(async () => {
      root.unmount();
    });
    document.body.innerHTML = '';
    await renderModal('host_blocked');
    await click(findByText('button', 'Copy message'));
    expect(document.querySelector('[aria-live="polite"]').textContent).to.equal(
      '',
    );
  });

  it('links the help line to the textarea', async () => {
    await renderModal('no_permission');

    const helpId = textarea().getAttribute('aria-describedby');
    expect(helpId).to.not.equal(null);
    expect(document.getElementById(helpId).textContent).to.equal(
      'You can edit it before copying.',
    );
    expect(document.querySelector('label').getAttribute('for')).to.equal(
      textarea().id,
    );
  });

  it('does nothing after unmount when the copy finishes late', async () => {
    const clock = sinon.useFakeTimers({
      toFake: ['setTimeout', 'clearTimeout'],
    });
    let finishCopy: () => void;
    setClipboard({
      writeText: () =>
        new Promise<void>((resolve) => {
          finishCopy = resolve;
        }),
    });
    await renderModal('no_permission');
    await click(findByText('button', 'Copy message'));
    await React.act(async () => {
      root.unmount();
    });
    root = undefined;

    await React.act(async () => {
      finishCopy();
      await Promise.resolve();
    });

    expect(clock.countTimers()).to.equal(0);
  });

  it('closes the modal from the Close button', async () => {
    await renderModal('no_permission');

    await click(findByText('button', 'Close'));

    expect(closed).to.equal(1);
  });
});
