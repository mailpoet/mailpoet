function toLocale(language: string | undefined): Intl.Locale {
  const tag = (language ?? 'en').replace('_', '-');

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

// The language the admin sees, which can differ from the site's language.
export function getAdminLocale(): Intl.Locale {
  return toLocale(window.document?.documentElement?.lang);
}

// The locale to use with Intl APIs for numbers and money. Automation pages set
// the site's locale.
export function getLocale(): Intl.Locale {
  return window.mailpoet_locale_full
    ? toLocale(window.mailpoet_locale_full)
    : getAdminLocale();
}
