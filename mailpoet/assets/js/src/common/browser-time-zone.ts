export const getBrowserTimeZone = (): string | undefined =>
  window.Intl?.DateTimeFormat().resolvedOptions().timeZone;
