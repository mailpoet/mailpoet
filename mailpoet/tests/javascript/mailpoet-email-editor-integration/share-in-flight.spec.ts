import { expect } from 'chai';
import { shareInFlight } from '../../../assets/js/src/mailpoet-email-editor-integration/shared/share-in-flight';

describe('shareInFlight', () => {
  it('shares a pending request and starts a new one after it settles', async () => {
    let calls = 0;
    const request = () => {
      calls += 1;
      return Promise.resolve(calls);
    };

    const [first, second] = await Promise.all([
      shareInFlight('key', request),
      shareInFlight('key', request),
    ]);
    const third = await shareInFlight('key', request);

    expect([first, second, third]).to.deep.equal([1, 1, 2]);
  });

  it('starts a new request after a failed one', async () => {
    let calls = 0;
    const failing = () => {
      calls += 1;
      return Promise.reject(new Error('failed'));
    };

    await shareInFlight('failing', failing).catch(() => undefined);
    await shareInFlight('failing', failing).catch(() => undefined);

    expect(calls).to.equal(2);
  });
});
