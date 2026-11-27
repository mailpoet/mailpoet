import { setErrorSource } from '../../../assets/js/src/settings/store/error-sources';

describe('settings error flag', () => {
  it('keeps the error while another setting reports no error', () => {
    let sources = setErrorSource({}, 'sender', true);
    sources = setErrorSource(sources, 'captcha', false);

    expect(Object.values(sources).some(Boolean)).to.equal(true);
  });

  it('clears the error once the setting that reported it is valid', () => {
    let sources = setErrorSource({}, 'sender', true);
    sources = setErrorSource(sources, 'sender', false);

    expect(Object.values(sources).some(Boolean)).to.equal(false);
  });
});
