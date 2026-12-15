import { keepScriptErrors } from './screen-errors';

// MailPoet's scripts load from its assets/dist/js/ folder and its subfolders, such as
// the email editor's, so the listener keeps errors from anywhere under that folder.
const distFolder = '/assets/dist/js/';
const src = (document.currentScript as HTMLScriptElement | null)?.src ?? '';
const distIndex = src.indexOf(distFolder);
if (distIndex !== -1) {
  keepScriptErrors(src.slice(0, distIndex + distFolder.length));
}
