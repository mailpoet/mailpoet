import { getMailPoetScriptsUrl, keepScriptErrors } from './screen-errors';

const scriptsUrl = getMailPoetScriptsUrl(
  (document.currentScript as HTMLScriptElement | null)?.src ?? '',
);
if (scriptsUrl) {
  keepScriptErrors(scriptsUrl);
}
