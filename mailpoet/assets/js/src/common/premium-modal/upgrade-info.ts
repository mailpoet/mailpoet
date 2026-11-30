import { __ } from '@wordpress/i18n';
import { MailPoet } from 'mailpoet';
import { useState } from 'react';
import { getPremiumDownloadCopy } from './download-copy';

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
};

export type PremiumDownloadAction = {
  type: 'download';
  onInstalled: (status: PremiumPluginStatus) => void;
};

export type UpgradeInfo = {
  title: string;
  info: string;
  cta: string;
  action: string | PremiumDownloadAction;
  openInSameTab?: boolean;
  clickEvent?: string;
};

export const premiumInstallEvents = {
  downloadClicked: 'Premium download clicked',
  uploadScreenOpened: 'Premium upload screen opened',
  activateClicked: 'Premium activate clicked',
};

export const trackUpgradeClick = (upgradeInfo: UpgradeInfo): void => {
  if (upgradeInfo.clickEvent) {
    MailPoet.trackEvent(upgradeInfo.clickEvent);
  }
};

export const isPremiumDownloadAction = (
  action: UpgradeInfo['action'],
): action is PremiumDownloadAction =>
  typeof action !== 'string' && action.type === 'download';

export type Data = {
  premiumInstalled?: boolean;
  premiumActive?: boolean;
  premiumActivationUrl?: string;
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

// See: https://mailpoet.atlassian.net/browse/MAILPOET-4416
export const getUpgradeInfo = (
  {
    premiumInstalled = MailPoet.isPremiumPluginInstalled,
    premiumActive = MailPoet.premiumActive,
    premiumActivationUrl = MailPoet.premiumPluginActivationUrl,
    hasValidApiKey = MailPoet.hasValidApiKey,
    hasValidPremiumKey = !!MailPoet.hasValidPremiumKey,
    pluginPartialKey = MailPoet.pluginPartialKey,
    subscribersCount = MailPoet.subscribersCount,
    subscribersLimitReached = MailPoet.subscribersLimitReached,
    capabilities = {},
  }: Data = {},
  utmParams: UtmParams = undefined,
  onPremiumInstalled?: (status: PremiumPluginStatus) => void,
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

  // d. User is eligible for premium features but doesn't have the premium plugin installed.
  // Free MailPoet never installs it: the merchant downloads the zip and uploads it.
  const copy = getPremiumDownloadCopy();
  if (hasValidPremiumKey && !premiumInstalled) {
    return {
      title: copy.title,
      info: copy.body,
      cta: copy.download,
      action: {
        type: 'download',
        onInstalled: onPremiumInstalled ?? (() => window.location.reload()),
      },
    };
  }

  // e. User is eligible for premium features but doesn't have the premium plugin activated.
  if (hasValidPremiumKey && !premiumActive) {
    return {
      title: __('Activate the MailPoet Premium plugin', 'mailpoet'),
      info: copy.installed,
      cta: copy.activate,
      action: premiumActivationUrl,
      openInSameTab: true,
      clickEvent: premiumInstallEvents.activateClicked,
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
    info: __(
      'The MailPoet Premium plugin was activated. Please reload the page.',
      'mailpoet',
    ),
    cta: __('Reload the page', 'mailpoet'),
    action: window.location.href,
    openInSameTab: true,
  };
};

export const useUpgradeInfo = (
  data: Data = {},
  utmParams: UtmParams = undefined,
): UpgradeInfo => {
  // update info via "onInstalled" callback when premium plugin is installed
  const [info, setInfo] = useState(() => {
    const onInstalled = (status: PremiumPluginStatus) =>
      setInfo(
        getUpgradeInfo(
          {
            ...data,
            premiumInstalled: true,
            premiumActive: status.premium_plugin_active,
            premiumActivationUrl: status.premium_plugin_activation_url,
          },
          utmParams,
          onInstalled,
        ),
      );
    return getUpgradeInfo(data, utmParams, onInstalled);
  });
  return info;
};
