export const FeaturesController = (config) => ({
  FEATURE_BRAND_TEMPLATES: 'brand_templates',
  FEATURE_EMAIL_PRESETS: 'email_presets',
  FEATURE_SETTINGS_ONE_PAGE: 'settings_one_page',

  isSupported: (feature) => {
    return (config && config[feature]) || false;
  },
});
