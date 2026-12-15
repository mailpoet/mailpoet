// The last error a MailPoet screen hit, kept in this browser so System Info on the
// Help page can include it when the user contacts support.
const storageKey = 'mailpoet_last_screen_error';
const maxLength = 2000;

type SavedError = { time: string; page: string; error: string };

export function saveScreenError(error: string, win: Window = window): void {
  const saved: SavedError = {
    time: new Date().toISOString(),
    page: new URLSearchParams(win.location.search).get('page') ?? '',
    error: error.slice(0, maxLength),
  };
  try {
    win.localStorage.setItem(storageKey, JSON.stringify(saved));
  } catch {
    // Storage is blocked or full; the error is still shown on the screen.
  }
}

export function getLastScreenError(win: Window = window): string | null {
  try {
    const saved = JSON.parse(
      win.localStorage.getItem(storageKey) ?? 'null',
    ) as SavedError | null;
    return saved?.error
      ? `${saved.time.replace('T', ' ').slice(0, 19)} UTC on ${
          saved.page || 'unknown page'
        }: ${saved.error}`
      : null;
  } catch {
    return null;
  }
}

// Errors outside a React error boundary, such as a script that fails to run, otherwise
// reach only the browser console. Browser extensions and other plugins report errors
// here too, so only errors from scripts under scriptsUrl are kept.
export function keepScriptErrors(scriptsUrl: string, win: Window = window) {
  win.addEventListener('error', (event: ErrorEvent) => {
    if (!event.filename?.startsWith(scriptsUrl)) {
      return;
    }
    saveScreenError(
      `${event.message} \nFile name: ${event.filename}:${
        event.lineno
      } \nStack trace: ${
        (event.error as Error | undefined)?.stack ?? 'No stack trace reported'
      }`,
      win,
    );
  });
}

// MailPoet's scripts load from its assets/dist/js/ folder and its subfolders, such as
// the email editor's, so errors from anywhere under that folder are MailPoet's.
export function getMailPoetScriptsUrl(scriptSrc: string): string | null {
  const distFolder = '/assets/dist/js/';
  const distIndex = scriptSrc.indexOf(distFolder);
  return distIndex === -1
    ? null
    : scriptSrc.slice(0, distIndex + distFolder.length);
}
