import { expect } from 'chai';
import NodeModule from 'module';

type Step = { type?: string; [key: string]: unknown };
type StepGenerator = Generator<Step, unknown, unknown>;
type StateModule = {
  getPremiumStatus: (
    keyValid: boolean,
    premiumInstalled: boolean,
    data: unknown,
  ) => number;
};
type ActionsModule = {
  verifyPremiumKey: (key: string) => StepGenerator;
};
type ModuleLoader = (
  request: string,
  parent: unknown,
  isMain: boolean,
) => unknown;
type ModuleWithLoader = Record<string, ModuleLoader>;
type TestRequire = ((path: string) => unknown) & {
  resolve: (path: string) => string;
  cache: Record<string, unknown>;
};

const moduleLoadProperty = '_load';
const testRequire = (
  NodeModule as unknown as { createRequire: (path: string) => TestRequire }
).createRequire(`${process.cwd()}/package.json`);

const storePath = './assets/js/src/settings/store';
const mailpoet = {
  premiumVersion: undefined as string | undefined,
  premiumPluginOutOfDate: false,
  isDotcom: false,
  premiumManagedByPlatform: false,
  trackEvent: () => undefined,
};

let state: StateModule;
let actions: ActionsModule;
let PremiumStatus: Record<string, number>;
let originalModuleLoad: ModuleLoader;

const installModuleMocks = () => {
  const moduleWithLoader = NodeModule as unknown as ModuleWithLoader;
  originalModuleLoad = moduleWithLoader[moduleLoadProperty];
  moduleWithLoader[moduleLoadProperty] = function loadModule(
    request: string,
    parent: unknown,
    isMain: boolean,
  ) {
    if (request === '@wordpress/data') {
      return { select: () => ({ getSettings: () => ({}) }) };
    }
    if (request === 'mailpoet') {
      return { MailPoet: mailpoet };
    }
    if (request === 'common') {
      return { t: () => undefined, isTruthy: () => true };
    }
    if (request === 'wp-js-hooks') {
      return { Hooks: { doAction: () => undefined } };
    }
    return originalModuleLoad.apply(this, [request, parent, isMain]);
  };
};

const run = (generator: StepGenerator, apiResults: unknown[]) => {
  const steps: Step[] = [];
  const results = [...apiResults];
  let step = generator.next();
  while (!step.done) {
    const value = step.value as Step;
    steps.push(value);
    step = generator.next(value.type === 'CALL_API' ? results.shift() : null);
  }
  return steps;
};

const checkResult = (premiumPluginActive: boolean) => ({
  success: true,
  error: [],
  res: {
    data: { state: 'valid', result: {} },
    meta: {
      premium_plugin_active: premiumPluginActive,
      premium_plugin_installed: true,
      code: 200,
    },
  },
});

const statusAfterKeyCheck = (premiumPluginActive: boolean) => {
  const steps = run(actions.verifyPremiumKey('key'), [
    checkResult(premiumPluginActive),
  ]);
  const update = steps.find(
    (step) => step.type === 'UPDATE_KEY_ACTIVATION_STATE',
  );
  return (update.fields as { premiumStatus: number }).premiumStatus;
};

describe('Premium status in the settings store', () => {
  before(() => {
    installModuleMocks();
    Object.keys(testRequire.cache)
      .filter((key) => key.includes('/settings/store/'))
      .forEach((key) => delete testRequire.cache[key]);
    state = testRequire(`${storePath}/make-default-state.ts`) as StateModule;
    actions = testRequire(
      `${storePath}/actions/mss-and-premium.ts`,
    ) as ActionsModule;
    ({ PremiumStatus } = testRequire(`${storePath}/types.ts`) as {
      PremiumStatus: Record<string, number>;
    });
    (NodeModule as unknown as ModuleWithLoader)[moduleLoadProperty] =
      originalModuleLoad;
  });

  after(() => {
    Object.keys(testRequire.cache)
      .filter((key) => key.includes('/settings/store/'))
      .forEach((key) => delete testRequire.cache[key]);
  });

  beforeEach(() => {
    mailpoet.premiumVersion = undefined;
    mailpoet.premiumPluginOutOfDate = false;
    mailpoet.isDotcom = false;
    mailpoet.premiumManagedByPlatform = false;
  });

  describe('on page load', () => {
    it('is out of date when the installed Premium is older than MailPoet', () => {
      mailpoet.premiumPluginOutOfDate = true;
      expect(state.getPremiumStatus(true, true, {})).to.equal(
        PremiumStatus.VALID_PREMIUM_PLUGIN_OUT_OF_DATE,
      );
    });

    it('is out of date even when the old Premium is loaded', () => {
      mailpoet.premiumVersion = '5.38.0';
      mailpoet.premiumPluginOutOfDate = true;
      expect(state.getPremiumStatus(true, true, {})).to.equal(
        PremiumStatus.VALID_PREMIUM_PLUGIN_OUT_OF_DATE,
      );
    });

    it('is not out of date when the platform manages Premium', () => {
      mailpoet.premiumPluginOutOfDate = true;
      mailpoet.premiumManagedByPlatform = true;
      expect(state.getPremiumStatus(true, true, {})).to.equal(
        PremiumStatus.VALID_PREMIUM_PLUGIN_NOT_ACTIVE,
      );
    });

    it('is out of date on WordPress.com without a link', () => {
      mailpoet.premiumPluginOutOfDate = true;
      mailpoet.isDotcom = true;
      expect(state.getPremiumStatus(true, true, {})).to.equal(
        PremiumStatus.VALID_PREMIUM_PLUGIN_OUT_OF_DATE,
      );
    });

    it('is invalid for an invalid key even if Premium is old', () => {
      mailpoet.premiumPluginOutOfDate = true;
      expect(
        state.getPremiumStatus(false, true, { premium: {}, mta: {} }),
      ).to.equal(PremiumStatus.INVALID);
    });

    it('keeps the other states', () => {
      expect(state.getPremiumStatus(true, false, {})).to.equal(
        PremiumStatus.VALID_PREMIUM_PLUGIN_NOT_INSTALLED,
      );
      expect(state.getPremiumStatus(true, true, {})).to.equal(
        PremiumStatus.VALID_PREMIUM_PLUGIN_NOT_ACTIVE,
      );
      mailpoet.premiumVersion = '5.47.0';
      expect(state.getPremiumStatus(true, true, {})).to.equal(
        PremiumStatus.VALID_PREMIUM_PLUGIN_ACTIVE,
      );
    });
  });

  describe('after a key check', () => {
    it('is out of date when the installed Premium is older', () => {
      mailpoet.premiumPluginOutOfDate = true;
      expect(statusAfterKeyCheck(false)).to.equal(
        PremiumStatus.VALID_PREMIUM_PLUGIN_OUT_OF_DATE,
      );
    });

    it('is not out of date when the platform manages Premium', () => {
      mailpoet.premiumPluginOutOfDate = true;
      mailpoet.premiumManagedByPlatform = true;
      expect(statusAfterKeyCheck(false)).to.equal(
        PremiumStatus.VALID_PREMIUM_PLUGIN_NOT_ACTIVE,
      );
    });

    it('is out of date on WordPress.com without a link', () => {
      mailpoet.premiumPluginOutOfDate = true;
      mailpoet.isDotcom = true;
      expect(statusAfterKeyCheck(false)).to.equal(
        PremiumStatus.VALID_PREMIUM_PLUGIN_OUT_OF_DATE,
      );
    });

    it('is active when Premium is active and up to date', () => {
      expect(statusAfterKeyCheck(true)).to.equal(
        PremiumStatus.VALID_PREMIUM_PLUGIN_ACTIVE,
      );
    });
  });
});
