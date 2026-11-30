import { expect } from 'chai';
import { JSDOM } from 'jsdom';
import NodeModule from 'module';
import React from 'react';
import { createPortal } from 'react-dom';
import { createRoot } from 'react-dom/client';

type PremiumPluginStatus = {
  premium_plugin_installed: boolean;
  premium_plugin_active: boolean;
  premium_plugin_activation_url: string;
};
type DownloadAction = {
  type: 'download';
  onInstalled: (status: PremiumPluginStatus) => void;
};
type UpgradeInfo = {
  action: string | DownloadAction;
  clickEvent?: string;
};
type UpgradeInfoModule = {
  getUpgradeInfo: (
    data: Record<string, unknown>,
    utm?: unknown,
    onInstalled?: (status: PremiumPluginStatus) => void,
  ) => UpgradeInfo;
};
type StepsModule = {
  PremiumDownloadSteps: React.ComponentType<{ action: DownloadAction }>;
};

type ModuleLoader = (
  request: string,
  parent: unknown,
  isMain: boolean,
) => unknown;
type ModuleWithLoader = Record<string, ModuleLoader>;
type TestRequire = (path: string) => unknown;

const moduleLoadProperty = '_load';
const testRequire = (
  NodeModule as unknown as { createRequire: (path: string) => TestRequire }
).createRequire(`${process.cwd()}/package.json`);

let dom: JSDOM;
let originalModuleLoad: ModuleLoader;
let upgradeInfoModule: UpgradeInfoModule;
let stepsModule: StepsModule;
let root: ReturnType<typeof createRoot>;
let ajaxActions: string[] = [];
let trackedEvents: string[] = [];
let isDotcom = false;
let status: PremiumPluginStatus;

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
    return React.createElement(
      'a',
      {
        href,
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

const installModuleMocks = () => {
  const moduleWithLoader = NodeModule as unknown as ModuleWithLoader;
  originalModuleLoad = moduleWithLoader[moduleLoadProperty];
  moduleWithLoader[moduleLoadProperty] = function loadModule(
    request: string,
    parent: unknown,
    isMain: boolean,
  ) {
    if (request === '@wordpress/components') {
      return { Button: FakeButton };
    }
    if (request === '@wordpress/i18n') {
      return { __: (text: string) => text };
    }
    if (request === '@wordpress/element') {
      const actual = originalModuleLoad.apply(this, [
        request,
        parent,
        isMain,
      ]) as Record<string, unknown>;
      return { ...actual, createInterpolateElement: (text: string) => text };
    }
    if (request === '../../ajax') {
      return { isErrorResponse: () => false };
    }
    if (request === 'mailpoet') {
      return {
        MailPoet: {
          apiVersion: 'v1',
          premiumPluginActivationUrl:
            'https://example.com/wp-admin/plugins.php?action=activate',
          MailPoetComUrlFactory: {
            getPurchasePlanUrl: () => 'https://account.mailpoet.com/',
            getUpgradeUrl: () => 'https://account.mailpoet.com/upgrade',
          },
          capabilities: {},
          trackEvent: (name: string) => trackedEvents.push(name),
          Ajax: {
            post: ({ action }: { action: string }) => {
              ajaxActions.push(action);
              if (action === 'getDownloadForm') {
                return Promise.resolve({
                  data: {
                    url: 'https://release.mailpoet.com/downloads/mailpoet-premium/5.47.0/mailpoet-premium.zip',
                    api_key: 'premium-key',
                    upload_url:
                      'https://example.com/wp-admin/plugin-install.php?tab=upload',
                    is_dotcom: isDotcom,
                  },
                });
              }
              return Promise.resolve({ data: status });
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
};

const renderSteps = async (action: DownloadAction) => {
  const element = document.createElement('div');
  document.body.appendChild(element);
  root = createRoot(element);
  await React.act(async () => {
    root.render(
      React.createElement(stepsModule.PremiumDownloadSteps, { action }),
    );
  });
};

const findByText = (selector: string, text: string) =>
  Array.from(document.querySelectorAll<HTMLElement>(selector)).find(
    (element) => element.textContent === text,
  );

describe('Premium download steps', function premiumDownloadSteps() {
  this.timeout(20000);

  before(() => {
    setupWindow();
    installModuleMocks();
    upgradeInfoModule = testRequire(
      './assets/js/src/common/premium-modal/upgrade-info.ts',
    ) as UpgradeInfoModule;
    stepsModule = testRequire(
      './assets/js/src/common/premium-modal/download-steps.tsx',
    ) as StepsModule;
    restoreModuleMocks();
  });

  beforeEach(() => {
    ajaxActions = [];
    trackedEvents = [];
    isDotcom = false;
    status = {
      premium_plugin_installed: false,
      premium_plugin_active: false,
      premium_plugin_activation_url:
        'https://example.com/wp-admin/plugins.php?action=activate&fresh=1',
    };
  });

  afterEach(async () => {
    if (root) {
      await React.act(async () => {
        root.unmount();
      });
    }
    document.body.innerHTML = '';
  });

  after(() => {
    dom.window.close();
    restoreGlobals();
  });

  it('offers the zip download, not a server install, when Premium is missing', () => {
    const info = upgradeInfoModule.getUpgradeInfo({
      ...eligible,
      premiumInstalled: false,
      premiumActive: false,
    });

    expect(typeof info.action).to.equal('object');
    expect((info.action as DownloadAction).type).to.equal('download');
  });

  it('offers the WordPress activate link when Premium is installed', () => {
    const info = upgradeInfoModule.getUpgradeInfo({
      ...eligible,
      premiumInstalled: true,
      premiumActive: false,
      premiumActivationUrl: 'https://example.com/activate',
    });

    expect(info.action).to.equal('https://example.com/activate');
    expect(info.clickEvent).to.equal('Premium activate clicked');
  });

  it('keeps the download submit away from a form the modal sits in', async () => {
    let outerSubmitted = false;
    const element = document.createElement('div');
    document.body.appendChild(element);
    root = createRoot(element);
    await React.act(async () => {
      root.render(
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
              action: { type: 'download', onInstalled: () => undefined },
            }),
            document.body,
          ),
        ),
      );
    });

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
    await renderSteps({ type: 'download', onInstalled: () => undefined });

    const form = document.querySelector('form');
    expect(form.getAttribute('method')).to.equal('post');
    expect(form.getAttribute('target')).to.equal('_blank');
    expect(form.getAttribute('action')).to.equal(
      'https://release.mailpoet.com/downloads/mailpoet-premium/5.47.0/mailpoet-premium.zip',
    );
    expect(form.getAttribute('action')).to.not.contain('premium-key');
    expect(
      form.querySelector('input[name="api_key"]').getAttribute('value'),
    ).to.equal('premium-key');
    expect(
      findByText('a', 'Open the upload screen').getAttribute('href'),
    ).to.equal('https://example.com/wp-admin/plugin-install.php?tab=upload');
    expect(findByText('button', 'Add MailPoet Premium')).to.equal(undefined);
    expect(ajaxActions).to.have.members(['getDownloadForm', 'getStatus']);
  });

  it('goes straight to Activate when Premium was installed before the modal opened', async () => {
    status.premium_plugin_installed = true;
    const received: PremiumPluginStatus[] = [];

    await renderSteps({
      type: 'download',
      onInstalled: (s) => received.push(s),
    });

    expect(received).to.deep.equal([status]);
  });

  it('tracks download clicks and upload screen opens', async () => {
    await renderSteps({ type: 'download', onInstalled: () => undefined });

    await React.act(async () => {
      document
        .querySelector('form')
        .dispatchEvent(
          new window.Event('submit', { bubbles: true, cancelable: true }),
        );
      findByText('a', 'Open the upload screen').dispatchEvent(
        new window.MouseEvent('click', { bubbles: true, cancelable: true }),
      );
    });

    expect(trackedEvents).to.deep.equal([
      'Premium download clicked',
      'Premium upload screen opened',
    ]);
  });

  it('switches to Activate once Premium is installed when the merchant comes back', async () => {
    const received: PremiumPluginStatus[] = [];
    await renderSteps({
      type: 'download',
      onInstalled: (s) => received.push(s),
    });

    await React.act(async () => {
      window.dispatchEvent(new window.Event('focus'));
      await Promise.resolve();
    });
    expect(received).to.deep.equal([]);

    status.premium_plugin_installed = true;
    await React.act(async () => {
      window.dispatchEvent(new window.Event('focus'));
      await Promise.resolve();
    });
    expect(received).to.deep.equal([status]);
    expect(ajaxActions).to.not.include('installPlugin');
  });

  it('offers the platform link on WordPress.com only', async () => {
    isDotcom = true;
    await renderSteps({ type: 'download', onInstalled: () => undefined });

    await React.act(async () => {
      findByText('button', 'Add MailPoet Premium').click();
      await Promise.resolve();
    });

    expect(ajaxActions).to.include('installPlugin');
  });
});
