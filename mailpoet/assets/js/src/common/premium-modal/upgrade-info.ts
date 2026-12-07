import { __ } from '@wordpress/i18n';
import { MailPoet } from 'mailpoet';
import { useState } from 'react';
import {
  getAskIntroCopy,
  getPremiumDownloadCopy,
  getPremiumUpdateIntro,
} from './download-copy';

const {
  currentWpUserEmail,
  MailPoetComUrlFactory: { getPurchasePlanUrl, getUpgradeUrl },
} = MailPoet;

export const premiumFeaturesEnabled =
  MailPoet.hasValidPremiumKey && !MailPoet.subscribersLimitReached;

export type PremiumPluginStatus = {
  premium_plugin_installed: boolean;
  premium_plugin_active: boolean;
  premium_plugin_activation_url: string;
  premium_plugin_version: string | null;
  premium_plugin_out_of_date: boolean;
};

export type PremiumInstallBlocker = 'no_permission' | 'host_blocked' | null;

export type PremiumDownloadAction = {
  type: 'download';
  variant: 'install' | 'update';
  startStep: 1 | 3;
  canDownload: boolean;
  activationUrl: string;
  onStatus: (status: PremiumPluginStatus) => void;
  onForbidden: () => void;
};

export type PremiumDotcomAction = {
  type: 'dotcom';
  installed: boolean;
  activationUrl: string;
  onStatus: (status: PremiumPluginStatus) => void;
};

export type PremiumAskAction = {
  type: 'ask';
  who: 'admin' | 'host';
  reason: 'install' | 'update' | 'activate';
};

export type PremiumReloadAction = {
  type: 'reload';
};

export type UpgradeInfo = {
  title: string;
  info: string;
  cta: string;
  action:
    | string
    | PremiumDownloadAction
    | PremiumDotcomAction
    | PremiumAskAction
    | PremiumReloadAction;
  clickEvent?: string;
};

export const premiumInstallEvents = {
  downloadClicked: 'Premium download clicked',
  uploadScreenOpened: 'Premium upload screen opened',
  activateClicked: 'Premium activate clicked',
  activated: 'Premium activated',
};

export const trackUpgradeClick = (upgradeInfo: UpgradeInfo): void => {
  if (upgradeInfo.clickEvent) {
    MailPoet.trackEvent(upgradeInfo.clickEvent);
  }
};

export const isUpgradeUrlAction = (
  action: UpgradeInfo['action'],
): action is string => typeof action === 'string';

export type Data = {
  premiumInstalled?: boolean;
  premiumActive?: boolean;
  premiumActivationUrl?: string;
  premiumOutOfDate?: boolean;
  premiumVersion?: string | null;
  premiumInstallBlocker?: PremiumInstallBlocker;
  isDotcom?: boolean;
  freeVersion?: string;
  hasValidApiKey?: boolean;
  hasValidPremiumKey?: boolean;
  pluginPartialKey?: string;
  subscribersCount?: number;
  subscribersLimitReached?: boolean;
  capabilities?: Record<string, boolean | number>;
};

export type UtmParams = {
  utm_medium?: string;
  utm_campaign?: string;
};

export type PremiumStatusHandlers = {
  onStatus: (status: PremiumPluginStatus) => void;
  onForbidden: () => void;
};

const noStatusHandlers: PremiumStatusHandlers = {
  onStatus: () => undefined,
  onForbidden: () => undefined,
};

// See: https://mailpoet.atlassian.net/browse/MAILPOET-4416
export const getUpgradeInfo = (
  {
    premiumInstalled = MailPoet.isPremiumPluginInstalled,
    premiumActive = MailPoet.premiumActive,
    premiumActivationUrl = MailPoet.premiumPluginActivationUrl,
    premiumOutOfDate = MailPoet.premiumPluginOutOfDate,
    premiumVersion = MailPoet.premiumPluginVersion,
    premiumInstallBlocker = MailPoet.premiumInstallBlocker,
    isDotcom = MailPoet.isDotcom,
    freeVersion = MailPoet.version,
    hasValidApiKey = MailPoet.hasValidApiKey,
    hasValidPremiumKey = !!MailPoet.hasValidPremiumKey,
    pluginPartialKey = MailPoet.pluginPartialKey,
    subscribersCount = MailPoet.subscribersCount,
    subscribersLimitReached = MailPoet.subscribersLimitReached,
    capabilities = {},
  }: Data = {},
  utmParams: UtmParams = undefined,
  handlers: PremiumStatusHandlers = noStatusHandlers,
): UpgradeInfo => {
  const utm = utmParams ? { utm_source: 'plugin', ...utmParams } : undefined;
  const upgradeParams = { s: subscribersCount, capabilities };

  // a. User doesn't have a valid license.
  if (!hasValidPremiumKey && !hasValidApiKey) {
    return {
      title: __('Purchase a MailPoet plan', 'mailpoet'),
      info: __('Please purchase a MailPoet plan.', 'mailpoet'),
      cta: __('Purchase', 'mailpoet'),
      action: getPurchasePlanUrl(
        subscribersCount,
        currentWpUserEmail,
        'business',
        utm,
      ),
    };
  }

  // b. User has a license but is not eligible for premium features.
  if (!hasValidPremiumKey && hasValidApiKey) {
    return {
      title: __('Upgrade your MailPoet plan', 'mailpoet'),
      info: __('Please upgrade your MailPoet plan.', 'mailpoet'),
      cta: __('Upgrade', 'mailpoet'),
      action: getUpgradeUrl(pluginPartialKey, upgradeParams),
    };
  }

  // c. User has a license, but they reached the subscribers limit.
  if (subscribersLimitReached) {
    return {
      title: __('Subscribers limit reached', 'mailpoet'),
      info: __(
        'Please upgrade your MailPoet plan to continue using MailPoet.',
        'mailpoet',
      ),
      cta: __('Upgrade', 'mailpoet'),
      action: getUpgradeUrl(pluginPartialKey, upgradeParams),
    };
  }

  // d. User is eligible for premium features but Premium is missing, out of date or inactive.
  // Free MailPoet never installs it: the merchant downloads the zip and uploads it.
  const copy = getPremiumDownloadCopy();
  if (hasValidPremiumKey && isDotcom && !premiumActive) {
    return {
      title: copy.installTitle,
      info: premiumInstalled ? copy.step3Installed : copy.dotcomBody,
      cta: premiumInstalled ? copy.activate : copy.installOnDotcom,
      action: {
        type: 'dotcom',
        installed: !!premiumInstalled,
        activationUrl: premiumActivationUrl,
        onStatus: handlers.onStatus,
      },
    };
  }

  const needsZip = !premiumInstalled || !!premiumOutOfDate;
  const cannotActivate =
    premiumInstalled &&
    !premiumActive &&
    premiumInstallBlocker === 'no_permission';
  if (
    hasValidPremiumKey &&
    !isDotcom &&
    premiumInstallBlocker &&
    (needsZip || cannotActivate)
  ) {
    const who = premiumInstallBlocker === 'host_blocked' ? 'host' : 'admin';
    let reason: PremiumAskAction['reason'] = 'install';
    if (premiumInstalled && premiumOutOfDate) {
      reason = 'update';
    } else if (cannotActivate) {
      reason = 'activate';
    }
    const askCopy = getAskIntroCopy(who, reason);
    return {
      title: askCopy.title,
      info: askCopy.info,
      cta: askCopy.title,
      action: { type: 'ask', who, reason },
    };
  }

  const downloadAction = (
    variant: PremiumDownloadAction['variant'],
    startStep: PremiumDownloadAction['startStep'],
  ): PremiumDownloadAction => ({
    type: 'download',
    variant,
    startStep,
    canDownload: !premiumInstallBlocker,
    activationUrl: premiumActivationUrl,
    onStatus: handlers.onStatus,
    onForbidden: handlers.onForbidden,
  });

  if (hasValidPremiumKey && !isDotcom && premiumInstalled && premiumOutOfDate) {
    return {
      title: copy.updateTitle,
      info: getPremiumUpdateIntro(premiumVersion, freeVersion),
      cta: copy.updateTitle,
      action: downloadAction('update', 1),
    };
  }

  if (hasValidPremiumKey && !premiumInstalled) {
    return {
      title: copy.installTitle,
      info: copy.installIntro,
      cta: copy.installTitle,
      action: downloadAction('install', 1),
    };
  }

  // e. User is eligible for premium features but doesn't have the premium plugin activated.
  if (hasValidPremiumKey && !premiumActive) {
    return {
      title: copy.installTitle,
      info: copy.installIntro,
      cta: copy.activate,
      action: downloadAction('install', 3),
    };
  }

  // f. User has a license but the feature is not available for the plan.
  const restrictedCapabilityName = Object.keys(capabilities).find(
    (name) => MailPoet.capabilities[name]?.isRestricted,
  );
  if (restrictedCapabilityName) {
    let info: string;

    switch (restrictedCapabilityName) {
      case 'detailedAnalytics':
        info = __(
          'Upgrade your MailPoet plan to gain detailed insights into how your subscribers engage with your automations and their purchasing behaviors.',
          'mailpoet',
        );
        break;
      case 'automationSteps':
        info = __(
          'Automation journeys are not available in your current plan. Upgrade your MailPoet plan to design personalized journeys with multiple steps and conditional branching logic.',
          'mailpoet',
        );
        break;
      case 'sendByTimezone':
        info = __(
          'Sending emails in each subscriber’s time zone is not available in your current plan. Upgrade your MailPoet plan to deliver campaigns at the right local time for every subscriber.',
          'mailpoet',
        );
        break;
      case 'segmentFilters':
        info = __(
          'Advanced contact segmentation is not available in your current plan. Upgrade your MailPoet plan to create highly targeted subscriber segments using multiple subscriber properties and AND/OR logic, ensuring you send the right message to the right people.',
          'mailpoet',
        );
        break;
      default:
        info = __(
          'Please upgrade your MailPoet plan to gain access to this feature.',
          'mailpoet',
        );
    }

    return {
      title: __('Upgrade your MailPoet plan', 'mailpoet'),
      info,
      cta: __('Upgrade', 'mailpoet'),
      action: getUpgradeUrl(pluginPartialKey, upgradeParams),
    };
  }

  // g. All of the above conditions were met, the premium plugin is already active.
  return {
    title: __('MailPoet Premium is active', 'mailpoet'),
    info:
      // translators: "this page" is the MailPoet page behind the dialog.
      __(
        'MailPoet Premium is active. Reload this page to use its features.',
        'mailpoet',
      ),
    cta: __('Reload the page', 'mailpoet'),
    action: { type: 'reload' },
  };
};

export const useUpgradeInfo = (
  data: Data = {},
  utmParams: UtmParams = undefined,
): UpgradeInfo => {
  // The status check runs while the modal is open, so the info follows what it finds.
  const [info, setInfo] = useState(() => {
    let current = data;
    const loadedInactive = !(data.premiumActive ?? MailPoet.premiumActive);
    const handlers: PremiumStatusHandlers = {
      onStatus: (status) => {
        current = {
          ...current,
          premiumInstalled: status.premium_plugin_installed,
          premiumActive: status.premium_plugin_active,
          premiumActivationUrl: status.premium_plugin_activation_url,
          premiumVersion: status.premium_plugin_version,
          premiumOutOfDate: status.premium_plugin_out_of_date,
        };
        // The page's capabilities were read while Premium was off, so they would wrongly ask for a plan upgrade.
        const activatedSinceLoad =
          loadedInactive && status.premium_plugin_active;
        setInfo(
          getUpgradeInfo(
            activatedSinceLoad ? { ...current, capabilities: {} } : current,
            utmParams,
            handlers,
          ),
        );
      },
      onForbidden: () => {
        current = { ...current, premiumInstallBlocker: 'no_permission' };
        setInfo(getUpgradeInfo(current, utmParams, handlers));
      },
    };
    return getUpgradeInfo(data, utmParams, handlers);
  });
  return info;
};
