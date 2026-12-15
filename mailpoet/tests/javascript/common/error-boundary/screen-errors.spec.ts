import { JSDOM } from 'jsdom';
import {
  getLastScreenError,
  getMailPoetScriptsUrl,
  keepScriptErrors,
  saveScreenError,
} from '../../../../assets/js/src/common/error-boundary/screen-errors';

const scriptsUrl =
  'https://example.com/wp-content/plugins/mailpoet/assets/dist/js/';

describe('screen errors', () => {
  let dom: JSDOM;
  let win: Window;

  beforeEach(() => {
    dom = new JSDOM('<!doctype html><body></body>', {
      url: 'https://example.com/wp-admin/admin.php?page=mailpoet-newsletters&id=5',
    });
    win = dom.window as unknown as Window;
  });

  afterEach(() => {
    dom.window.close();
  });

  it('masks email addresses in the kept error', () => {
    saveScreenError('Error: could not save jane.doe@example.com', win);

    const lastError = getLastScreenError(win);
    expect(lastError).to.contain('could not save j***@e***.com');
    expect(lastError).not.to.contain('jane.doe');
  });

  it('keeps the last error with the page it happened on', () => {
    saveScreenError('TypeError: first', win);
    saveScreenError('TypeError: second', win);

    const lastError = getLastScreenError(win);
    expect(lastError).to.match(
      /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} UTC on mailpoet-newsletters: TypeError: second$/,
    );
    expect(lastError).not.to.contain('id=5');
  });

  it('keeps errors from MailPoet scripts only', () => {
    keepScriptErrors(scriptsUrl, win);
    const JsdomErrorEvent = dom.window.ErrorEvent as typeof ErrorEvent;
    const dispatch = (filename: string, message: string) =>
      win.dispatchEvent(
        new JsdomErrorEvent('error', { filename, message, lineno: 7 }),
      );

    dispatch(
      `${scriptsUrl}admin.js?ver=5.48.0`,
      'ReferenceError: x is not defined',
    );
    dispatch('chrome-extension://abc/content.js', 'Extension error');

    const lastError = getLastScreenError(win);
    expect(lastError).to.contain('ReferenceError: x is not defined');
    expect(lastError).to.contain('admin.js?ver=5.48.0:7');
  });

  it('finds the MailPoet scripts folder from any of its scripts', () => {
    const plugin = 'https://example.com/wp-content/plugins/mailpoet';
    expect(
      getMailPoetScriptsUrl(
        `${plugin}/assets/dist/js/email_editor_integration/email_editor_integration.js?ver=1`,
      ),
    ).to.equal(scriptsUrl);
    expect(
      getMailPoetScriptsUrl(`${plugin}/assets/dist/js/mailpoet.js`),
    ).to.equal(scriptsUrl);
    expect(getMailPoetScriptsUrl(`${plugin}/mailpoet.js`)).to.equal(null);
    expect(getMailPoetScriptsUrl('')).to.equal(null);
  });
});
