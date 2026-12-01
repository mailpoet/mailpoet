import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { JSDOM } from 'jsdom';
import { CheckboxLabel } from '../../../../assets/js/src/form-editor/blocks/custom-checkbox/checkbox-label';

let dom: JSDOM;

const render = (label: string): string =>
  renderToStaticMarkup(createElement(CheckboxLabel, { label }));

describe('CheckboxLabel', () => {
  before(() => {
    dom = new JSDOM('<!doctype html><html><body></body></html>', {
      url: 'https://example.com/wp-admin/admin.php',
    });
    global.window = dom.window as unknown as Window & typeof globalThis;
    global.document = dom.window.document;
  });

  after(() => {
    dom.window.close();
    delete (global as { document?: unknown }).document;
    delete (global as { window?: unknown }).window;
  });

  it('removes event handlers from the label', () => {
    expect(
      render(
        '<strong>Agree</strong><img src=x onerror="document.body.dataset.mpProbe=1">',
      ),
    ).to.equal('<span><strong>Agree</strong><img src="x"></span>');
  });

  it('keeps links and the markup the public form allows', () => {
    expect(
      render(
        'I agree to the <a href="https://example.com/terms" target="_blank">terms</a> for H<sub>2</sub>O, <a href="tel:+15551234567">call us</a>',
      ),
    ).to.equal(
      '<span>I agree to the <a href="https://example.com/terms" target="_blank">terms</a> for H<sub>2</sub>O, <a href="tel:+15551234567">call us</a></span>',
    );
  });

  it('drops style and class attributes, script links and MathML', () => {
    expect(
      render(
        '<span style="position:fixed">Agree</span> <a class="components-modal__screen-overlay" href="javascript:alert(1)">terms</a><img src="javascript:alert(1)"><math><mi>x</mi></math>',
      ),
    ).to.equal('<span><span>Agree</span> <a>terms</a><img></span>');
  });
});
