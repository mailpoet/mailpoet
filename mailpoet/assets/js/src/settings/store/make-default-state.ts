import { MailPoet } from 'mailpoet';
import {
  MssStatus,
  PremiumStatus,
  State,
  TestEmailState,
  SettingsWindow,
} from './types';
import { normalizeSettings } from './normalize-settings';

declare let window: SettingsWindow;

export function getValidKeyPremiumStatus(
  pluginActive: boolean,
  premiumInstalled: boolean,
): PremiumStatus {
  // The platform updates a symlinked Premium itself, so it never shows the update state.
  if (
    premiumInstalled &&
    MailPoet.premiumPluginOutOfDate &&
    !MailPoet.premiumManagedByPlatform
  ) {
    return PremiumStatus.VALID_PREMIUM_PLUGIN_OUT_OF_DATE;
  }
  if (pluginActive) {
    return PremiumStatus.VALID_PREMIUM_PLUGIN_ACTIVE;
  }
  return premiumInstalled
    ? PremiumStatus.VALID_PREMIUM_PLUGIN_NOT_ACTIVE
    : PremiumStatus.VALID_PREMIUM_PLUGIN_NOT_INSTALLED;
}

export function getPremiumStatus(
  keyValid,
  premiumInstalled,
  data,
): PremiumStatus {
  if (!keyValid) {
    return data.premium?.premium_key_state?.state === 'valid_underprivileged' &&
      data.mta.mailpoet_api_key_state.access_restriction !==
        'insufficient_privileges'
      ? PremiumStatus.VALID_UNDERPRIVILEGED
      : PremiumStatus.INVALID;
  }
  return getValidKeyPremiumStatus(
    !!MailPoet.premiumVersion,
    !!premiumInstalled,
  );
}

export function getMssStatus(keyValid, data): MssStatus {
  if (!keyValid)
    return data.mta.mailpoet_api_key_state.state === 'valid_underprivileged' &&
      data.mta.mailpoet_api_key_state.access_restriction !==
        'insufficient_privileges'
      ? MssStatus.VALID_UNDERPRIVILEGED
      : MssStatus.INVALID;

  const mssActive = data.mta.method === 'MailPoet';
  return mssActive
    ? MssStatus.VALID_MSS_ACTIVE
    : MssStatus.VALID_MSS_NOT_ACTIVE;
}

export function makeDefaultState(): State {
  const pages = window.mailpoet_pages;
  const paths = window.mailpoet_paths;
  const segments = window.mailpoet_segments;
  const hosts = window.mailpoet_hosts;
  const save = { inProgress: false, error: null, hasUnsavedChanges: false };
  const data = normalizeSettings(window.mailpoet_settings);
  const originalData = data;
  const flags = {
    error: false,
    newUser: !!window.mailpoet_is_new_user,
    woocommerce: !!window.mailpoet_woocommerce_active,
    membersPlugin: !!window.mailpoet_members_plugin_active,
    environmentType: window.mailpoet_environment_type || 'production',
    builtInCaptcha: window.mailpoet_built_in_captcha_supported,
  };

  let isKeyValid = null;
  let mssStatus = null;
  let premiumStatus = null;

  if (data.premium.premium_key || data.mta.mailpoet_api_key) {
    mssStatus = getMssStatus(window.mailpoet_mss_key_valid, data);
    premiumStatus = getPremiumStatus(
      window.mailpoet_premium_key_valid,
      window.mailpoet_premium_plugin_installed,
      data,
    );
    isKeyValid =
      mssStatus !== MssStatus.INVALID ||
      premiumStatus !== PremiumStatus.INVALID;
  }

  const keyActivation = {
    isKeyValid,
    mssStatus,
    mssAccessRestriction:
      data.mta?.mailpoet_api_key_state?.access_restriction ?? null,
    premiumStatus,
    premiumAccessRestriction:
      data.premium?.premium_key_state?.access_restriction ?? null,
    mssMessage: null,
    premiumMessage: null,
    fromAddressModalCanBeShown: false,
    premiumInstallationStatus: null,
    key: data.premium.premium_key || data.mta.mailpoet_api_key,
    inProgress: false,
    congratulatoryMssEmailSentTo: null,
    activationUrl: window.mailpoet_premium_plugin_activation_url,
  };
  const testEmail = {
    state: TestEmailState.NONE,
    error: null,
  };
  const reEngagement = {
    showNotice: false,
    action: null,
  };
  return {
    data,
    originalData,
    flags,
    save,
    keyActivation,
    segments,
    pages,
    paths,
    hosts,
    testEmail,
    reEngagement,
  };
}
