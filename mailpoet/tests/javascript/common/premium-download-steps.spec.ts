import { expect } from 'chai';
import { JSDOM, VirtualConsole } from 'jsdom';
import NodeModule from 'module';
import React from 'react';
import { createPortal } from 'react-dom';
import { createRoot } from 'react-dom/client';

type PremiumPluginStatus = {
  premium_plugin_installed: boolean;
  premium_plugin_active: boolean;
  premium_plugin_activation_url: string;
  premium_plugin_version: string | null;
  premium_plugin_out_of_date: boolean;
};
type DownloadAction = {
  type: 'download';
  variant: 'install' | 'update';
  startStep: 1 | 3;
  canDownload: boolean;
  activationUrl: string;
  onStatus: (status: PremiumPluginStatus) => void;
  onForbidden: () => void;
};
type DotcomAction = {
  type: 'dotcom';
  installed: boolean;
  activationUrl: string;
  onStatus: (status: PremiumPluginStatus) => void;
};
type UpgradeInfo = {
  title: string;
  info: string;
  action:
    | string
    | DownloadAction
    | DotcomAction
    | { type: 'ask'; who: 'admin' | 'host' }
    | { type: 'reload' };
};
type UpgradeInfoModule = {
  getUpgradeInfo: (data: Record<string, unknown>) => UpgradeInfo;
};
type StepsModule = {
  PremiumDownloadSteps: React.ComponentType<{ action: DownloadAction }>;
  PremiumDotcomInstall: React.ComponentType<{ action: DotcomAction }>;
};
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

const purgePremiumModules = () => {
  Object.keys(testRequire.cache)
    .filter((key) => key.includes('/common/premium-modal/'))
    .forEach((key) => delete testRequire.cache[key]);
};

let dom: JSDOM;
let originalModuleLoad: ModuleLoader;
let upgradeInfoModule: UpgradeInfoModule;
let stepsModule: StepsModule;
let modalModule: ModalModule;
let root: ReturnType<typeof createRoot>;
let ajaxActions: string[] = [];
let trackedEvents: string[] = [];
let jsdomErrors: string[] = [];
let downloadFormErrors: string[] = [];
let formIsDotcom = false;
let status: PremiumPluginStatus;
let currentPage: string | undefined;
let mailpoetCapabilities: Record<string, { isRestricted: boolean }> = {};

const patchedGlobals = [
  'window',
  'document',
  'navigator',
  'HTMLElement',
  'Element',
  'Node',
  'IS_REACT_ACT_ENVIRONMENT',
] as const;
let savedGlobals: Record<string, PropertyDescriptor | undefined> = {};

const setupWindow = () => {
  savedGlobals = {};
  patchedGlobals.forEach((key) => {
    savedGlobals[key] = Object.getOwnPropertyDescriptor(global, key);
  });
  const virtualConsole = new VirtualConsole();
  virtualConsole.on('jsdomError', (error: Error) =>
    jsdomErrors.push(error.message),
  );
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
  target,
  rel,
}: {
  children?: React.ReactNode;
  href?: string;
  onClick?: () => void;
  type?: 'submit' | 'button';
  disabled?: boolean;
  target?: string;
  rel?: string;
}): JSX.Element {
  if (href) {
    return React.createElement(
      'a',
      {
        href,
        target,
        rel,
        onClick: (event: MouseEvent) => {
          event.preventDefault();
          onClick?.();
        },
      },
      children,
    );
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

function FakeVisuallyHidden({
  children,
}: {
  children?: React.ReactNode;
}): JSX.Element {
  return React.createElement('span', { className: 'sr-only' }, children);
}

function FakeIcon(): JSX.Element {
  return React.createElement('svg');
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
        Icon: FakeIcon,
      };
    }
    if (request === '@wordpress/ui') {
      return { VisuallyHidden: FakeVisuallyHidden };
    }
    if (request === '../../ajax') {
      return {
        isErrorResponse: (error: { errors?: unknown }) =>
          Array.isArray(error?.errors),
      };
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
          premiumPluginActivationUrl:
            'https://example.com/wp-admin/plugins.php?action=activate',
          premiumPluginVersion: null,
          premiumPluginOutOfDate: false,
          premiumInstallBlocker: null,
          isDotcom: false,
          get currentPage() {
            return currentPage;
          },
          MailPoetComUrlFactory: {
            getPurchasePlanUrl: () => 'https://account.mailpoet.com/',
            getUpgradeUrl: () => 'https://account.mailpoet.com/upgrade',
          },
          get capabilities() {
            return mailpoetCapabilities;
          },
          trackEvent: (name: string) => trackedEvents.push(name),
          Ajax: {
            post: ({ action }: { action: string }) => {
              ajaxActions.push(action);
              if (action === 'getDownloadForm' && downloadFormErrors.length) {
                return Promise.reject(
                  Object.assign(new Error('request failed'), {
                    errors: [
                      { error: downloadFormErrors.shift(), message: '' },
                    ],
                  }),
                );
              }
              if (action === 'getDownloadForm') {
                return Promise.resolve({
                  data: {
                    url: 'https://release.mailpoet.com/downloads/mailpoet-premium/5.47.0/mailpoet-premium.zip',
                    api_key: 'premium-key',
                    upload_url:
                      'https://example.com/wp-admin/plugin-install.php?tab=upload',
                    plugins_url: 'https://example.com/wp-admin/plugins.php',
                    is_dotcom: formIsDotcom,
                  },
                });
              }
              if (action === 'installPlugin') {
                return Promise.resolve({ data: null });
              }
              return Promise.resolve({ data: { ...status } });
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

const eligible = {
  hasValidPremiumKey: true,
  hasValidApiKey: true,
  subscribersLimitReached: false,
  isDotcom: false,
  premiumInstallBlocker: null,
  premiumOutOfDate: false,
  premiumVersion: null,
  freeVersion: '5.47.1',
};

const downloadAction = (
  overrides: Partial<DownloadAction> = {},
): DownloadAction => ({
  type: 'download',
  variant: 'install',
  startStep: 1,
  canDownload: true,
  activationUrl: 'https://example.com/wp-admin/plugins.php?action=activate',
  onStatus: () => undefined,
  onForbidden: () => undefined,
  ...overrides,
});

const render = async (element: React.ReactElement) => {
  const container = document.createElement('div');
  document.body.appendChild(container);
  root = createRoot(container);
  await React.act(async () => {
    root.render(element);
  });
};

const renderSteps = (action: DownloadAction) =>
  render(React.createElement(stepsModule.PremiumDownloadSteps, { action }));

const findByText = (selector: string, text: string) =>
  Array.from(document.querySelectorAll<HTMLElement>(selector)).find(
    (element) => element.textContent === text,
  );

const stepStates = () =>
  Array.from(document.querySelectorAll('.sr-only'))
    .map((element) => element.textContent)
    .filter((text) => text.startsWith('Step '));

const focusWindow = async () => {
  await React.act(async () => {
    window.dispatchEvent(new window.Event('focus'));
    await Promise.resolve();
  });
};

const submitDownloadForm = async () => {
  await React.act(async () => {
    document
      .querySelector('.mailpoet-premium-download-form')
      .dispatchEvent(
        new window.Event('submit', { bubbles: true, cancelable: true }),
      );
  });
};

const click = async (element: HTMLElement) => {
  await React.act(async () => {
    element.click();
    await Promise.resolve();
  });
};

describe('Premium download steps', function premiumDownloadSteps() {
  this.timeout(20000);

  before(() => {
    setupWindow();
    installModuleMocks();
    purgePremiumModules();
    upgradeInfoModule = testRequire(
      './assets/js/src/common/premium-modal/upgrade-info.ts',
    ) as UpgradeInfoModule;
    stepsModule = testRequire(
      './assets/js/src/common/premium-modal/download-steps.tsx',
    ) as StepsModule;
    modalModule = testRequire(
      './assets/js/src/common/premium-modal/index.tsx',
    ) as ModalModule;
    restoreModuleMocks();
  });

  beforeEach(() => {
    ajaxActions = [];
    trackedEvents = [];
    jsdomErrors = [];
    downloadFormErrors = [];
    formIsDotcom = false;
    currentPage = 'mailpoet-settings';
    mailpoetCapabilities = {};
    status = {
      premium_plugin_installed: false,
      premium_plugin_active: false,
      premium_plugin_activation_url:
        'https://example.com/wp-admin/plugins.php?action=activate&fresh=1',
      premium_plugin_version: null,
      premium_plugin_out_of_date: false,
    };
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
    purgePremiumModules();
    dom.window.close();
    restoreGlobals();
  });

  describe('getUpgradeInfo', () => {
    it('offers the install steps from step 1 when Premium is missing', () => {
      const info = upgradeInfoModule.getUpgradeInfo({
        ...eligible,
        premiumInstalled: false,
        premiumActive: false,
      });

      expect(info.title).to.equal('Install MailPoet Premium');
      expect(info.action).to.include({
        type: 'download',
        variant: 'install',
        startStep: 1,
      });
    });

    it('starts at the Activate step when Premium is installed but not active', () => {
      const info = upgradeInfoModule.getUpgradeInfo({
        ...eligible,
        premiumInstalled: true,
        premiumActive: false,
        premiumActivationUrl: 'https://example.com/activate',
      });

      expect(info.action).to.include({
        type: 'download',
        variant: 'install',
        startStep: 3,
        canDownload: true,
        activationUrl: 'https://example.com/activate',
      });
    });

    it('starts at Activate without the download when the host blocks uploads and Premium is installed', () => {
      const info = upgradeInfoModule.getUpgradeInfo({
        ...eligible,
        premiumInstalled: true,
        premiumActive: false,
        premiumInstallBlocker: 'host_blocked',
      });

      expect(info.action).to.include({
        type: 'download',
        startStep: 3,
        canDownload: false,
      });
    });

    it('asks the site admin when the user cannot activate the installed Premium', () => {
      const info = upgradeInfoModule.getUpgradeInfo({
        ...eligible,
        premiumInstalled: true,
        premiumActive: false,
        premiumInstallBlocker: 'no_permission',
      });

      expect(info.title).to.equal('Ask your site admin');
      expect(info.action).to.include({
        type: 'ask',
        who: 'admin',
        reason: 'activate',
      });
    });

    it('offers the update steps with both versions when Premium is out of date', () => {
      const info = upgradeInfoModule.getUpgradeInfo({
        ...eligible,
        premiumInstalled: true,
        premiumActive: true,
        premiumOutOfDate: true,
        premiumVersion: '5.38.2',
      });

      expect(info.title).to.equal('Update MailPoet Premium');
      expect(info.info).to.equal(
        'Your MailPoet Premium (5.38) is older than MailPoet (5.47), so its features are paused. Install the matching version in three steps.',
      );
      expect(info.action).to.include({
        type: 'download',
        variant: 'update',
        startStep: 1,
      });
    });

    it('sends blocked users to the ask modal before the steps', () => {
      const noPermission = upgradeInfoModule.getUpgradeInfo({
        ...eligible,
        premiumInstalled: false,
        premiumInstallBlocker: 'no_permission',
      });
      const hostBlocked = upgradeInfoModule.getUpgradeInfo({
        ...eligible,
        premiumInstalled: true,
        premiumActive: true,
        premiumOutOfDate: true,
        premiumInstallBlocker: 'host_blocked',
      });

      expect(noPermission.action).to.deep.equal({
        type: 'ask',
        who: 'admin',
        reason: 'install',
      });
      expect(hostBlocked.action).to.deep.equal({
        type: 'ask',
        who: 'host',
        reason: 'update',
      });
    });

    it('keeps WordPress.com on the platform install, even with a blocker', () => {
      const info = upgradeInfoModule.getUpgradeInfo({
        ...eligible,
        isDotcom: true,
        premiumInstalled: false,
        premiumInstallBlocker: 'host_blocked',
      });

      expect(info.action).to.include({ type: 'dotcom', installed: false });
    });

    it('reloads the page when Premium is already active', () => {
      const info = upgradeInfoModule.getUpgradeInfo({
        ...eligible,
        premiumInstalled: true,
        premiumActive: true,
      });

      expect(info.title).to.equal('MailPoet Premium is active');
      expect(info.action).to.deep.equal({ type: 'reload' });
    });
  });

  it('keeps the download submit away from a form the modal sits in', async () => {
    let outerSubmitted = false;
    await render(
      React.createElement(
        'form',
        {
          onSubmit: (event: SubmitEvent) => {
            event.preventDefault();
            outerSubmitted = true;
          },
        },
        createPortal(
          React.createElement(stepsModule.PremiumDownloadSteps, {
            action: downloadAction(),
          }),
          document.body,
        ),
      ),
    );

    const submit = new window.Event('submit', {
      bubbles: true,
      cancelable: true,
    });
    await React.act(async () => {
      document
        .querySelector('.mailpoet-premium-download-form')
        .dispatchEvent(submit);
    });

    expect(outerSubmitted).to.equal(false);
    expect(submit.defaultPrevented).to.equal(false);
  });

  it('posts the key in a form body to a new tab and never asks the server to install', async () => {
    await renderSteps(downloadAction());

    const form = document.querySelector('form');
    expect(form.getAttribute('method')).to.equal('post');
    expect(form.getAttribute('target')).to.equal('_blank');
    expect(form.getAttribute('action')).to.equal(
      'https://release.mailpoet.com/downloads/mailpoet-premium/5.47.0/mailpoet-premium.zip',
    );
    expect(
      form.querySelector('input[name="api_key"]').getAttribute('value'),
    ).to.equal('premium-key');
    expect(ajaxActions).to.have.members(['getDownloadForm', 'getStatus']);
  });

  it('moves to the upload step after the download, without the Replace note', async () => {
    await renderSteps(downloadAction());

    expect(stepStates()).to.deep.equal([
      'Step 1, current step',
      'Step 2, not started',
      'Step 3, not started',
    ]);
    expect(document.querySelector('a[href*="plugin-install.php"]')).to.equal(
      null,
    );

    await submitDownloadForm();

    expect(stepStates()).to.deep.equal([
      'Step 1, done',
      'Step 2, current step',
      'Step 3, not started',
    ]);
    const upload = document.querySelector<HTMLElement>(
      'a[href="https://example.com/wp-admin/plugin-install.php?tab=upload"]',
    );
    expect(upload.getAttribute('target')).to.equal('_blank');
    expect(document.body.textContent).to.not.contain(
      'Replace current with uploaded',
    );

    await click(upload);
    expect(trackedEvents).to.deep.equal([
      'Premium download clicked',
      'Premium upload screen opened',
    ]);
  });

  it('keeps the zip steps and one status check per focus when the form reports WordPress.com', async () => {
    formIsDotcom = true;
    await renderSteps(downloadAction());
    await focusWindow();

    expect(findByText('button', 'Add MailPoet Premium')).to.equal(undefined);
    expect(
      document.querySelector('.mailpoet-premium-download-form'),
    ).to.not.equal(null);
    expect(
      ajaxActions.filter((action) => action === 'getStatus'),
    ).to.have.length(2);
  });

  it('skips the download request when a blocked user starts at Activate', async () => {
    status.premium_plugin_installed = true;
    await renderSteps(downloadAction({ startStep: 3, canDownload: false }));

    expect(ajaxActions).to.not.include('getDownloadForm');
    expect(stepStates()).to.deep.equal([
      'Step 1, done',
      'Step 2, done',
      'Step 3, current step',
    ]);
    expect(findByText('a', 'Activate MailPoet Premium')).to.not.equal(
      undefined,
    );
  });

  it('opens Activate in a new tab outside MailPoet Settings', async () => {
    currentPage = 'mailpoet-newsletters';
    status.premium_plugin_installed = true;
    await renderSteps(downloadAction({ startStep: 3 }));

    const activate = document.querySelector<HTMLElement>(
      'a[href="https://example.com/wp-admin/plugins.php?action=activate&fresh=1"]',
    );
    expect(activate.getAttribute('target')).to.equal('_blank');
    expect(activate.getAttribute('rel')).to.equal('noopener noreferrer');
    expect(activate.textContent).to.equal(
      'Activate MailPoet Premium (opens in a new tab)',
    );
  });

  it('opens the WordPress.com Activate in a new tab outside MailPoet Settings', async () => {
    currentPage = undefined;
    await render(
      React.createElement(stepsModule.PremiumDotcomInstall, {
        action: {
          type: 'dotcom',
          installed: true,
          activationUrl: 'https://example.com/activate',
          onStatus: () => undefined,
        },
      }),
    );

    const activate = document.querySelector<HTMLElement>(
      'a[href="https://example.com/activate"]',
    );
    expect(activate.getAttribute('target')).to.equal('_blank');
    expect(activate.getAttribute('rel')).to.equal('noopener noreferrer');
  });

  it('opens the WordPress.com Activate in the same tab on MailPoet Settings', async () => {
    await render(
      React.createElement(stepsModule.PremiumDotcomInstall, {
        action: {
          type: 'dotcom',
          installed: true,
          activationUrl: 'https://example.com/activate',
          onStatus: () => undefined,
        },
      }),
    );

    expect(
      findByText('a', 'Activate MailPoet Premium').hasAttribute('target'),
    ).to.equal(false);
  });

  it('shows a same-tab Activate link on MailPoet Settings once the status check finds Premium installed', async () => {
    await renderSteps(downloadAction());
    await submitDownloadForm();

    status.premium_plugin_installed = true;
    await focusWindow();

    expect(stepStates()).to.deep.equal([
      'Step 1, done',
      'Step 2, done',
      'Step 3, current step',
    ]);
    const activate = findByText('a', 'Activate MailPoet Premium');
    expect(activate.getAttribute('href')).to.equal(
      'https://example.com/wp-admin/plugins.php?action=activate&fresh=1',
    );
    expect(activate.hasAttribute('target')).to.equal(false);

    await click(activate);
    expect(trackedEvents).to.include('Premium activate clicked');
  });

  it('keeps checking the status on focus while the Activate step shows', async () => {
    status.premium_plugin_installed = true;
    const received: PremiumPluginStatus[] = [];
    await renderSteps(
      downloadAction({ startStep: 3, onStatus: (s) => received.push(s) }),
    );

    expect(findByText('a', 'Activate MailPoet Premium')).to.not.equal(
      undefined,
    );
    status.premium_plugin_active = true;
    await focusWindow();
    await focusWindow();

    expect(
      ajaxActions.filter((action) => action === 'getStatus'),
    ).to.have.length(3);
    expect(received[received.length - 1].premium_plugin_active).to.equal(true);
  });

  it('checks the status when the tab becomes visible, once when focus fires too', async () => {
    Object.defineProperty(document, 'visibilityState', {
      configurable: true,
      get: () => 'visible',
    });
    await renderSteps(downloadAction());
    const statusChecks = () =>
      ajaxActions.filter((action) => action === 'getStatus').length;
    expect(statusChecks()).to.equal(1);

    await React.act(async () => {
      document.dispatchEvent(new window.Event('visibilitychange'));
      await Promise.resolve();
    });
    expect(statusChecks()).to.equal(2);

    await React.act(async () => {
      document.dispatchEvent(new window.Event('visibilitychange'));
      window.dispatchEvent(new window.Event('focus'));
      await Promise.resolve();
    });
    expect(statusChecks()).to.equal(3);

    await React.act(async () => {
      root.unmount();
    });
    root = undefined;
    document.dispatchEvent(new window.Event('visibilitychange'));
    expect(statusChecks()).to.equal(3);
    delete (document as unknown as Record<string, unknown>).visibilityState;
  });

  it('links the update steps to the Plugins screen in a new tab until the update is done', async () => {
    status.premium_plugin_installed = true;
    status.premium_plugin_active = true;
    status.premium_plugin_out_of_date = true;
    await renderSteps(downloadAction({ variant: 'update' }));

    const pluginsLink = () =>
      document.querySelector<HTMLAnchorElement>(
        'a[href="https://example.com/wp-admin/plugins.php"]',
      );
    expect(pluginsLink().closest('p').textContent).to.equal(
      'You can also update it on the Plugins screen (opens in a new tab).',
    );
    expect(pluginsLink().getAttribute('target')).to.equal('_blank');
    expect(pluginsLink().getAttribute('rel')).to.equal('noopener noreferrer');

    status.premium_plugin_out_of_date = false;
    await focusWindow();

    expect(pluginsLink()).to.equal(null);
  });

  it('keeps the update steps open when the old Premium was deleted', async () => {
    status.premium_plugin_installed = true;
    status.premium_plugin_active = true;
    status.premium_plugin_out_of_date = true;
    await render(
      React.createElement(modalModule.PremiumModal, {
        data: {
          ...eligible,
          premiumInstalled: true,
          premiumActive: true,
          premiumOutOfDate: true,
          premiumVersion: '5.38.2',
        },
        onRequestClose: () => undefined,
      }),
    );
    await submitDownloadForm();

    status.premium_plugin_installed = false;
    status.premium_plugin_active = false;
    status.premium_plugin_out_of_date = false;
    await focusWindow();

    expect(stepStates()).to.deep.equal([
      'Step 1, done',
      'Step 2, current step',
      'Step 3, not started',
    ]);
    expect(document.body.textContent).to.not.contain(
      'Activate MailPoet Premium',
    );
    expect(document.body.textContent).to.contain('is older than MailPoet');
    expect(
      document.querySelector(
        'a[href="https://example.com/wp-admin/plugins.php"]',
      ),
    ).to.not.equal(null);
  });

  it('does not link the install steps to the Plugins screen', async () => {
    await renderSteps(downloadAction());

    expect(document.querySelector('a[href*="plugins.php"]')).to.equal(null);
    expect(document.body.textContent).to.not.contain('You can also update it');
  });

  it('drops the older-version intro once the update steps show the update done', async () => {
    status.premium_plugin_installed = true;
    status.premium_plugin_active = true;
    status.premium_plugin_out_of_date = true;
    await render(
      React.createElement(modalModule.PremiumModal, {
        data: {
          ...eligible,
          premiumInstalled: true,
          premiumActive: true,
          premiumOutOfDate: true,
          premiumVersion: '5.38.2',
        },
        onRequestClose: () => undefined,
      }),
    );
    expect(document.body.textContent).to.contain(
      'Your MailPoet Premium (5.38) is older than MailPoet (5.47)',
    );

    status.premium_plugin_out_of_date = false;
    await focusWindow();

    expect(document.body.textContent).to.contain(
      'MailPoet Premium is up to date. Reload this page to turn its features back on.',
    );
    expect(document.body.textContent).to.not.contain('is older than MailPoet');
  });

  it('shows the Replace note and a same-tab reload in the update steps', async () => {
    status.premium_plugin_installed = true;
    status.premium_plugin_active = true;
    status.premium_plugin_out_of_date = true;
    await renderSteps(downloadAction({ variant: 'update' }));
    await submitDownloadForm();

    expect(document.body.textContent).to.contain(
      'When WordPress asks, choose Replace current with uploaded.',
    );

    status.premium_plugin_out_of_date = false;
    await focusWindow();

    expect(document.body.textContent).to.contain(
      'MailPoet Premium is up to date. Reload this page to turn its features back on.',
    );
    await click(findByText('button', 'Reload the page'));
    expect(jsdomErrors).to.deep.equal([
      'Not implemented: navigation (except hash changes)',
    ]);
  });

  it('shows an error box with retry and support when the download cannot start', async () => {
    downloadFormErrors = ['bad_request'];
    await renderSteps(downloadAction());

    expect(document.body.textContent).to.contain(
      'The download couldn’t start.',
    );
    expect(findByText('a', 'Contact support').getAttribute('href')).to.equal(
      'https://www.mailpoet.com/support/',
    );
    expect(document.body.innerHTML).to.not.contain('account.mailpoet.com');
    expect(document.querySelector('form')).to.equal(null);

    await click(findByText('button', 'Try again'));

    expect(
      ajaxActions.filter((action) => action === 'getDownloadForm'),
    ).to.have.length(2);
    expect(document.querySelector('form')).to.not.equal(null);
    expect(document.body.textContent).to.not.contain(
      'The download couldn’t start.',
    );
  });

  it('offers only the platform install on WordPress.com, without the zip steps', async () => {
    await render(
      React.createElement(stepsModule.PremiumDotcomInstall, {
        action: {
          type: 'dotcom',
          installed: false,
          activationUrl: 'https://example.com/activate',
          onStatus: () => undefined,
        },
      }),
    );

    expect(document.querySelector('form')).to.equal(null);
    expect(document.body.textContent).to.not.contain('upload');
    expect(ajaxActions).to.not.include('getDownloadForm');

    await click(findByText('button', 'Add MailPoet Premium'));

    expect(ajaxActions).to.include('installPlugin');
  });

  it('reloads the current tab from the Premium is active modal', async () => {
    await render(
      React.createElement(modalModule.PremiumModal, {
        data: { ...eligible, premiumInstalled: true, premiumActive: true },
        onRequestClose: () => undefined,
      }),
    );

    expect(document.body.textContent).to.contain(
      'MailPoet Premium is active. Reload this page to use its features.',
    );
    const reload = findByText('button', 'Reload the page');
    expect(reload).to.not.equal(undefined);
    await click(reload);

    expect(jsdomErrors).to.deep.equal([
      'Not implemented: navigation (except hash changes)',
    ]);
  });

  it('switches the modal to Ask your site admin when the download form is forbidden', async () => {
    downloadFormErrors = ['forbidden'];
    await render(
      React.createElement(modalModule.PremiumModal, {
        data: { ...eligible, premiumInstalled: false, premiumActive: false },
        onRequestClose: () => undefined,
      }),
    );

    expect(findByText('h1', 'Ask your site admin')).to.not.equal(undefined);
    expect(document.querySelector('textarea').value).to.contain(
      'Could you install and activate it?',
    );
    expect(document.querySelector('.mailpoet-premium-download-form')).to.equal(
      null,
    );
  });

  it('keeps the Activate step when only the download again is forbidden', async () => {
    downloadFormErrors = ['forbidden'];
    status.premium_plugin_installed = true;
    await render(
      React.createElement(modalModule.PremiumModal, {
        data: { ...eligible, premiumInstalled: true, premiumActive: false },
        onRequestClose: () => undefined,
      }),
    );

    expect(findByText('h1', 'Install MailPoet Premium')).to.not.equal(
      undefined,
    );
    expect(findByText('a', 'Activate MailPoet Premium')).to.not.equal(
      undefined,
    );
  });

  it('offers the reload when another tab activated Premium, even with capabilities restricted at page load', async () => {
    mailpoetCapabilities = { detailedAnalytics: { isRestricted: true } };
    status.premium_plugin_installed = true;
    status.premium_plugin_active = true;
    await render(
      React.createElement(modalModule.PremiumModal, {
        data: {
          ...eligible,
          premiumInstalled: true,
          premiumActive: false,
          capabilities: { detailedAnalytics: true },
        },
        onRequestClose: () => undefined,
      }),
    );

    expect(findByText('h1', 'MailPoet Premium is active')).to.not.equal(
      undefined,
    );
    expect(findByText('button', 'Reload the page')).to.not.equal(undefined);
  });

  it('switches the modal to Premium is active when another tab activated it', async () => {
    status.premium_plugin_installed = true;
    status.premium_plugin_active = true;
    await render(
      React.createElement(modalModule.PremiumModal, {
        data: { ...eligible, premiumInstalled: true, premiumActive: false },
        onRequestClose: () => undefined,
      }),
    );

    expect(findByText('h1', 'MailPoet Premium is active')).to.not.equal(
      undefined,
    );
  });
});
