import { keepScriptErrors } from './screen-errors';

// This bundle sits next to MailPoet's other scripts, so its folder is where they load from.
const src = (document.currentScript as HTMLScriptElement | null)?.src;
if (src) {
  keepScriptErrors(src.slice(0, src.lastIndexOf('/') + 1));
}
