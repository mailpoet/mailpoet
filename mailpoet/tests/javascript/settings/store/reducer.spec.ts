import NodeModule from 'module';
import { isTruthy } from 'common/utils';

type Reducer = (
  state: unknown,
  action: { type: string } & Record<string, unknown>,
) => { flags: { error: boolean }; save: { hasUnsavedChanges: boolean } };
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

const createReducerPath = './assets/js/src/settings/store/create-reducer.ts';
// Loaded by the reducer with the stubbed `common`; drop it so other specs
// load their own copy.
const normalizeSettingsPath =
  './assets/js/src/settings/store/normalize-settings.ts';
const moduleLoadProperty = '_load';
const testRequire = (
  NodeModule as unknown as { createRequire: (path: string) => TestRequire }
).createRequire(`${process.cwd()}/package.json`);

let reducer: Reducer;

const loadReducerWithMockedCommon = () => {
  const moduleWithLoader = NodeModule as unknown as ModuleWithLoader;
  const originalModuleLoad = moduleWithLoader[moduleLoadProperty];
  moduleWithLoader[moduleLoadProperty] = function loadModule(
    request: string,
    parent: unknown,
    isMain: boolean,
  ) {
    if (request === 'common') {
      return { t: (key: string) => key, isTruthy };
    }
    return originalModuleLoad.apply(this, [request, parent, isMain]);
  };
  const { createReducer } = testRequire(createReducerPath) as {
    createReducer: (defaultState: unknown) => Reducer;
  };
  reducer = createReducer({ flags: { error: false } });
  moduleWithLoader[moduleLoadProperty] = originalModuleLoad;
};

const setError = (state: unknown, source: string, value: boolean) =>
  reducer(state, { type: 'SET_ERROR_FLAG', value, source });

describe('settings error flag', () => {
  before(loadReducerWithMockedCommon);

  after(() => {
    delete testRequire.cache[testRequire.resolve(createReducerPath)];
    delete testRequire.cache[testRequire.resolve(normalizeSettingsPath)];
  });

  it('keeps the error while another setting reports no error', () => {
    const state = setError(
      setError(undefined, 'sender', true),
      'captcha',
      false,
    );
    expect(state.flags.error).to.equal(true);
  });

  it('clears the error once the setting that reported it is valid', () => {
    const state = setError(
      setError(undefined, 'sender', true),
      'sender',
      false,
    );
    expect(state.flags.error).to.equal(false);
  });
});

describe('settings unsaved changes', () => {
  before(loadReducerWithMockedCommon);

  after(() => {
    delete testRequire.cache[testRequire.resolve(createReducerPath)];
    delete testRequire.cache[testRequire.resolve(normalizeSettingsPath)];
  });

  it('compares changes with the last saved settings', () => {
    const loaded = {
      data: { logging: 'errors' },
      originalData: { logging: 'errors' },
      save: { inProgress: false, error: null, hasUnsavedChanges: false },
    };
    const changed = reducer(loaded, {
      type: 'SET_SETTING',
      path: ['logging'],
      value: 'everything',
    });
    const saved = reducer(changed, { type: 'SAVE_DONE' });
    const changedBack = reducer(saved, {
      type: 'SET_SETTING',
      path: ['logging'],
      value: 'errors',
    });
    expect(changedBack.save.hasUnsavedChanges).to.equal(true);
  });

  it('marks only the given settings saved when something else saved them', () => {
    const edited = setLogging(
      reducer(loaded, {
        type: 'SET_SETTING',
        path: ['sender', 'address'],
        value: 'shop@example.com',
      }),
      'everything',
    );
    const saved = reducer(edited, {
      type: 'SETTINGS_SAVED',
      paths: [['sender', 'address']],
    });
    expect(saved.save.hasUnsavedChanges).to.equal(true);
  });
});
