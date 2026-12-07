import { ReactNode } from 'react';
import { __ } from '@wordpress/i18n';
import { MailPoet } from 'mailpoet';
import { PremiumRequired } from 'common/premium-required/premium-required';
import { Button } from 'common/button/button';
import ReactStringReplace from 'react-string-replace';
import { PremiumMessageWithModal } from 'common/premium-key/key-messages';
import { getUpgradeInfo } from 'common/premium-modal/upgrade-info';

type Props = {
  message: ReactNode;
  actionButton: ReactNode;
  capabilities?: Record<string, boolean | number>;
};

const {
  subscribersLimitReached,
  subscribersLimit,
  subscribersCount,
  premiumActive,
  hasValidApiKey,
  hasValidPremiumKey,
  isPremiumPluginInstalled,
  premiumPluginOutOfDate,
  premiumManagedByPlatform,
  pluginPartialKey,
} = MailPoet;

const anyValidKey = hasValidApiKey || hasValidPremiumKey;

// An out of date Premium still counts as active, so check the version too. The platform updates a symlinked Premium itself.
const premiumNeedsAction =
  !isPremiumPluginInstalled ||
  !premiumActive ||
  (premiumPluginOutOfDate && !premiumManagedByPlatform);

const getPremiumCtaLabel = (): string => {
  const { action, cta } = getUpgradeInfo();
  const isActivateStep =
    typeof action !== 'string' &&
    action.type === 'download' &&
    action.startStep === 3;
  // Premium's acceptance tests look for this trunk label.
  return isActivateStep
    ? __('Activate MailPoet Premium plugin', 'mailpoet')
    : cta;
};

const getBannerMessage = (message: string) => (
  <p>
    {ReactStringReplace(
      message,
      /(\[subscribersCount]|\[subscribersLimit])/g,
      (match) =>
        match === '[subscribersCount]' ? subscribersCount : subscribersLimit,
    )}
  </p>
);

const getCtaButton = (message: string, link: string, target = '_blank') => (
  <Button href={link} target={target} rel="noopener noreferrer">
    {message}
  </Button>
);

const getPremiumCtaButton = (buttonText: string) => (
  <PremiumMessageWithModal buttonText={buttonText} />
);

export function PremiumBannerWithUpgrade({
  message,
  actionButton,
  capabilities = {},
}: Props): JSX.Element {
  let bannerMessage: ReactNode;
  let ctaButton: ReactNode;

  let title: string = __('This is a Premium feature', 'mailpoet');

  if (hasValidPremiumKey && premiumNeedsAction) {
    bannerMessage = getBannerMessage(
      isPremiumPluginInstalled &&
        premiumPluginOutOfDate &&
        !premiumManagedByPlatform
        ? __(
            'MailPoet Premium needs an update to work with this version of MailPoet.',
            'mailpoet',
          )
        : __(
            'Your current MailPoet plan includes advanced features, but they require the MailPoet Premium plugin to be installed and activated.',
            'mailpoet',
          ),
    );

    ctaButton = getPremiumCtaButton(getPremiumCtaLabel());
  } else if (subscribersLimitReached) {
    bannerMessage = getBannerMessage(
      __(
        'Congratulations, you now have [subscribersCount] subscribers! Your plan is limited to [subscribersLimit] subscribers. You need to upgrade now to be able to continue using MailPoet.',
        'mailpoet',
      ),
    );

    const link: string = anyValidKey
      ? MailPoet.MailPoetComUrlFactory.getUpgradeUrl(pluginPartialKey)
      : MailPoet.MailPoetComUrlFactory.getPurchasePlanUrl(
          +subscribersCount + 1,
          null,
          null,
          null,
        );

    ctaButton = getCtaButton(__('Upgrade your plan', 'mailpoet'), link);
  } else if (
    (hasValidApiKey && !hasValidPremiumKey) || // ex. Starter plan
    (hasValidPremiumKey &&
      Object.keys(capabilities).some(
        (name) => MailPoet.capabilities[name].isRestricted,
      ))
  ) {
    title = __('Upgrade your plan', 'mailpoet');
    bannerMessage = message;
    const link = MailPoet.MailPoetComUrlFactory.getUpgradeUrl(
      pluginPartialKey,
      { s: subscribersCount, capabilities },
    );
    ctaButton = getCtaButton(__('Upgrade', 'mailpoet'), link);
  } else {
    // use the provided information
    bannerMessage = message;
    ctaButton = actionButton;
  }

  return (
    <PremiumRequired
      title={title}
      message={bannerMessage}
      actionButton={ctaButton}
    />
  );
}
