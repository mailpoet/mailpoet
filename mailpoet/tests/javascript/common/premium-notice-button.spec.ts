import { expect } from 'chai';
import { JSDOM } from 'jsdom';
import NodeModule from 'module';
import React from 'react';

type NoticeButtonModule = {
  listenForPremiumNoticeButtons: (doc: Document) => void;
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
let savedGlobals: Record<string, PropertyDescriptor | undefined> = {};
let originalModuleLoad: ModuleLoader;
let noticeButtonModule: NoticeButtonModule;

function FakePremiumModal({
  onRequestClose,
}: {
  onRequestClose: () => void;
}): JSX.Element {
  return React.createElement(
    'div',
    { className: 'fake-premium-modal' },
    React.createElement(
      'button',
      { type: 'button', className: 'fake-close', onClick: onRequestClose },
      'Cancel',
    ),
  );
}

const setupWindow = () => {
  savedGlobals = {};
  patchedGlobals.forEach((key) => {
    savedGlobals[key] = Object.getOwnPropertyDescriptor(global, key);
  });
  dom = new JSDOM(
    '<!doctype html><html><body><div class="notice"><p>' +
      '<button type="button" class="button mailpoet-premium-notice-open-modal">Install MailPoet Premium</button>' +
      '</p><button type="button" class="other-button">Other</button></div></body></html>',
    { url: 'https://example.com/wp-admin/admin.php?page=mailpoet-homepage' },
  );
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

const installModuleMocks = () => {
  const moduleWithLoader = NodeModule as unknown as ModuleWithLoader;
  originalModuleLoad = moduleWithLoader[moduleLoadProperty];
  moduleWithLoader[moduleLoadProperty] = function loadModule(
    request: string,
    parent: unknown,
    isMain: boolean,
  ) {
    if (request === './index') {
      return { PremiumModal: FakePremiumModal };
    }
    return originalModuleLoad.apply(this, [request, parent, isMain]);
  };
};

const restoreModuleMocks = () => {
  (NodeModule as unknown as ModuleWithLoader)[moduleLoadProperty] =
    originalModuleLoad;
};

const purgeNoticeButtonModule = () => {
  Object.keys(testRequire.cache)
    .filter((key) => key.includes('/common/premium-modal/notice-button'))
    .forEach((key) => delete testRequire.cache[key]);
};

const click = async (selector: string) => {
  await React.act(async () => {
    document.querySelector<HTMLElement>(selector)?.click();
  });
};

describe('Premium notice button', () => {
  beforeEach(() => {
    setupWindow();
    installModuleMocks();
    purgeNoticeButtonModule();
    noticeButtonModule = testRequire(
      './assets/js/src/common/premium-modal/notice-button.tsx',
    ) as NoticeButtonModule;
    noticeButtonModule.listenForPremiumNoticeButtons(document);
  });

  afterEach(() => {
    restoreModuleMocks();
    purgeNoticeButtonModule();
    dom.window.close();
    restoreGlobals();
  });

  it('opens the Premium modal in a new container on the body', async () => {
    await click('.mailpoet-premium-notice-open-modal');

    const modal = document.querySelector('.fake-premium-modal');
    expect(modal).to.not.equal(null);
    expect(modal?.parentElement?.parentElement).to.equal(document.body);
  });

  it('removes the modal and its container when the modal closes', async () => {
    const bodyChildren = document.body.children.length;
    await click('.mailpoet-premium-notice-open-modal');
    expect(document.body.children.length).to.equal(bodyChildren + 1);

    await click('.fake-close');

    expect(document.querySelector('.fake-premium-modal')).to.equal(null);
    expect(document.body.children.length).to.equal(bodyChildren);
  });

  it('ignores clicks on other buttons', async () => {
    await click('.other-button');

    expect(document.querySelector('.fake-premium-modal')).to.equal(null);
  });
});
