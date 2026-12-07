import classnames from 'classnames';
import { __, sprintf } from '@wordpress/i18n';
import { createInterpolateElement } from '@wordpress/element';
import { MailPoet } from 'mailpoet';
import { useSelector } from 'settings/store/hooks';
import { PremiumStatus } from 'settings/store/types';
import { Button } from 'common/button/button';
import { PremiumModal } from 'common/premium-modal';
import { useState } from 'react';
import {
  Data,
  getUpgradeInfo,
  isUpgradeUrlAction,
} from '../../premium-modal/upgrade-info';
import { majorMinor } from '../../premium-modal/download-copy';

type ActiveMessageProps = { canUseSuccessClass: boolean };

function ActiveMessage(props: ActiveMessageProps) {
  return (
    <div
      className={classnames('mailpoet_success_item', {
        mailpoet_success: props.canUseSuccessClass,
      })}
    >
      {__('MailPoet Premium is active', 'mailpoet')}
    </div>
  );
}

type PremiumMessageProps = {
  data?: Data;
  message?: string;
  buttonText: string;
};

function PremiumMessageWithModal(props: PremiumMessageProps) {
  const [showPremiumModal, setShowPremiumModal] = useState(false);
  // The install, update and ask steps have their own intro, so the plan line would repeat it.
  const showPlanIntro =
    showPremiumModal && isUpgradeUrlAction(getUpgradeInfo(props.data).action);

  return (
    <>
      {props.message && (
        <div className="mailpoet_error mailpoet_install_premium_message">
          {props.message}
        </div>
      )}
      <Button
        onClick={(e) => {
          e.preventDefault();
          setShowPremiumModal(true);
        }}
      >
        {props.buttonText}
      </Button>
      {showPremiumModal && (
        <PremiumModal
          data={props.data}
          onRequestClose={() => {
            setShowPremiumModal(false);
          }}
        >
          {showPlanIntro &&
            __(
              'Your current MailPoet plan includes advanced features, but they require the MailPoet Premium plugin to be installed and activated.',
              'mailpoet',
            )}
        </PremiumModal>
      )}
    </>
  );
}

type NotValidMessageProps = { message?: string };

function NotValidMessage({ message = '' }: NotValidMessageProps) {
  return (
    <div className="mailpoet_error">
      {message
        ? createInterpolateElement(message, {
            a: (
              <a
                aria-label={message}
                className="mailpoet-link"
                href="https://kb.mailpoet.com/article/249-how-to-change-the-domain-associated-with-a-key"
                rel="noopener noreferrer"
                target="_blank"
              >
                &nbsp;
              </a>
            ),
          })
        : __('Your key is not valid for MailPoet Premium', 'mailpoet')}
    </div>
  );
}

type Props = {
  keyMessage?: string;
  canUseSuccessClass: boolean;
};

function getBlockedTexts(blocker: 'no_permission' | 'host_blocked') {
  if (blocker === 'host_blocked') {
    return {
      message: __(
        'MailPoet Premium isn’t installed, and plugin uploads are turned off on this site.',
        'mailpoet',
      ),
      buttonText: __('Ask your developer or host', 'mailpoet'),
    };
  }
  return {
    message: __(
      'MailPoet Premium isn’t installed, and your account can’t install plugins.',
      'mailpoet',
    ),
    buttonText: __('Ask your site admin', 'mailpoet'),
  };
}

function getOutOfDateMessage() {
  return sprintf(
    // translators: %1$s is the installed MailPoet Premium version, %2$s is the MailPoet version, both like 5.47.
    __('MailPoet Premium %1$s is older than MailPoet %2$s.', 'mailpoet'),
    majorMinor(MailPoet.premiumPluginVersion),
    majorMinor(MailPoet.version),
  );
}

function PremiumMessages({ canUseSuccessClass, keyMessage = '' }: Props) {
  const { premiumStatus: status } = useSelector('getKeyActivationState');
  // The platform installs and updates a managed Premium, so only the activate check applies there.
  const blocker = MailPoet.premiumManagedByPlatform
    ? null
    : MailPoet.premiumInstallBlocker;
  const cannotActivate = MailPoet.premiumInstallBlocker === 'no_permission';

  switch (status) {
    case PremiumStatus.VALID_PREMIUM_PLUGIN_ACTIVE:
      return <ActiveMessage canUseSuccessClass={canUseSuccessClass} />;
    case PremiumStatus.VALID_PREMIUM_PLUGIN_NOT_INSTALLED:
      return (
        <PremiumMessageWithModal
          data={{
            premiumInstalled: false,
            premiumActive: false,
            hasValidApiKey: true,
            hasValidPremiumKey: true,
          }}
          {...(blocker
            ? getBlockedTexts(blocker)
            : {
                message: __(
                  'MailPoet Premium isn’t installed yet.',
                  'mailpoet',
                ),
                buttonText: __('Install MailPoet Premium', 'mailpoet'),
              })}
        />
      );
    case PremiumStatus.VALID_PREMIUM_PLUGIN_OUT_OF_DATE:
      return (
        <PremiumMessageWithModal
          data={{
            premiumInstalled: true,
            premiumOutOfDate: true,
            hasValidApiKey: true,
            hasValidPremiumKey: true,
          }}
          message={getOutOfDateMessage()}
          buttonText={
            blocker
              ? getBlockedTexts(blocker).buttonText
              : __('Update MailPoet Premium', 'mailpoet')
          }
        />
      );
    case PremiumStatus.VALID_PREMIUM_PLUGIN_NOT_ACTIVE:
      return (
        <PremiumMessageWithModal
          data={{
            premiumInstalled: true,
            premiumActive: false,
            hasValidApiKey: true,
            hasValidPremiumKey: true,
          }}
          message={__(
            'MailPoet Premium is installed but not activated.',
            'mailpoet',
          )}
          buttonText={
            cannotActivate
              ? getBlockedTexts('no_permission').buttonText
              : __('Activate MailPoet Premium plugin', 'mailpoet')
          }
        />
      );
    case PremiumStatus.INVALID:
      return <NotValidMessage message={keyMessage} />;
    default:
      return null;
  }
}

export { PremiumMessages, PremiumMessageWithModal };
