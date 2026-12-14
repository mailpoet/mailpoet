import { getBrowserTimeZone } from 'common/browser-time-zone';

const fieldName = 'mailpoet_subscriber_timezone';

const timeZone = getBrowserTimeZone();

if (timeZone) {
  document
    .querySelectorAll<HTMLInputElement>(`input[name="${fieldName}"]`)
    .forEach((input) => {
      input.setAttribute('value', timeZone);
    });

  const url = window.MailPoetSubscriberTimeZone?.url;
  if (url) {
    fetch(url, {
      method: 'POST',
      body: new URLSearchParams({ [fieldName]: timeZone }),
      keepalive: true,
    }).catch(() => {
      // The page works without the time zone, so there is nothing to report
    });
  }
}
