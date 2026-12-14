// The locale to use with Intl APIs.
export function getLocale(): Intl.Locale {
  const tag = (
    window.mailpoet_locale_full ??
    window.document?.documentElement?.lang ??
    'en'
  ).replace('_', '-');

  try {
    return new Intl.Locale(tag);
  } catch (_) {
    try {
      return new Intl.Locale(tag.split('-')[0]);
    } catch (__) {
      return new Intl.Locale('en');
    }
  }
}
