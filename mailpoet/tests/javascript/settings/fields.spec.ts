import NodeModule from 'module';
import type { Settings } from '../../../assets/js/src/settings/store/types';

type FieldsModule =
  typeof import('../../../assets/js/src/settings/one-page/form/fields');
type ModuleLoader = (
  request: string,
  parent: unknown,
  isMain: boolean,
) => unknown;
type TestRequire = {
  (path: string): unknown;
  cache: Record<string, unknown>;
  resolve: (path: string) => string;
};

const fieldsPath = './assets/js/src/settings/one-page/form/fields.ts';
const isEmailPath = './assets/js/src/common/functions/is-email.ts';
const moduleLoadProperty = '_load';
const testRequire = (
  NodeModule as unknown as { createRequire: (path: string) => TestRequire }
).createRequire(`${process.cwd()}/package.json`);

// MailPoet's email rule comes from the server; the test uses a simple one.
const loadFields = (): FieldsModule => {
  const moduleWithLoader = NodeModule as unknown as Record<
    string,
    ModuleLoader
  >;
  const originalModuleLoad = moduleWithLoader[moduleLoadProperty];
  moduleWithLoader[moduleLoadProperty] = function loadModule(
    request: string,
    parent: unknown,
    isMain: boolean,
  ) {
    if (request === 'mailpoet') {
      return { MailPoet: { emailRegex: /^[^\s@]+@[^\s@]+\.[^\s@]+$/ } };
    }
    return originalModuleLoad.apply(this, [request, parent, isMain]);
  };
  const fields = testRequire(fieldsPath) as FieldsModule;
  moduleWithLoader[moduleLoadProperty] = originalModuleLoad;
  return fields;
};

describe('settings text fields', () => {
  let validate: (address: string) => string | null | Promise<string | null>;

  before(() => {
    const statsField = loadFields().textField(
      'stats.address',
      'Send stats to',
      {
        type: 'email',
        validate: (settings) =>
          (settings as unknown as { stats: { address: string } }).stats.address
            ? null
            : 'Enter the address to send stats to.',
      },
    );
    validate = (address: string) =>
      statsField.isValid.custom(
        { stats: { address } } as unknown as Settings,
        undefined,
      );
  });

  after(() => {
    delete testRequire.cache[testRequire.resolve(fieldsPath)];
    delete testRequire.cache[testRequire.resolve(isEmailPath)];
  });

  it('rejects text that is not an email address, even with its own check', () => {
    expect(validate('not-an-email')).to.be.a('string');
  });

  it('runs its own check on a valid address', () => {
    expect(validate('')).to.equal('Enter the address to send stats to.');
    expect(validate('me@example.com')).to.equal(null);
  });

  // Saving trims text, so spaces alone would save an empty required value
  it('rejects only spaces in a required field', () => {
    const siteKey = loadFields().textField('captcha.site', 'Site key', {
      required: true,
    });
    const check = (site: string) =>
      siteKey.isValid.custom(
        { captcha: { site } } as unknown as Settings,
        undefined,
      );
    expect(check('   ')).to.be.a('string');
    expect(check('key')).to.equal(null);
  });

  it('checks the format of an email field without its own check', () => {
    const replyTo = loadFields().textField('reply.address', 'Reply-to email', {
      type: 'email',
    });
    expect(
      replyTo.isValid.custom(
        { reply: { address: 'not-an-email' } } as unknown as Settings,
        undefined,
      ),
    ).to.be.a('string');
  });
});
