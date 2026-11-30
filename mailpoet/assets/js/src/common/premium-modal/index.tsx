import {
  ComponentProps,
  EventHandler,
  FocusEvent,
  KeyboardEvent,
  MouseEvent,
} from 'react';
import { Button, Modal } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { MailPoet } from 'mailpoet';
import { PremiumDownloadSteps } from './download-steps';
import {
  Data,
  isPremiumDownloadAction,
  premiumFeaturesEnabled,
  trackUpgradeClick,
  useUpgradeInfo,
  UtmParams,
} from './upgrade-info';

export const premiumValidAndActive =
  premiumFeaturesEnabled && MailPoet.premiumActive;

type Props = Omit<
  ComponentProps<typeof Modal>,
  'data' | 'title' | 'onRequestClose'
> & {
  // Fix type from "@types/wordpress__components" where it is defined as a union of event
  // handlers, resulting in a function requiring intersection of all of the event types.
  onRequestClose: EventHandler<KeyboardEvent | MouseEvent | FocusEvent>;
} & {
  data?: Data;
  tracking?: UtmParams;
};

function PremiumModal({
  data = {},
  children,
  tracking,
  ...props
}: Props): JSX.Element {
  const upgradeInfo = useUpgradeInfo(data, tracking);
  const { action } = upgradeInfo;

  return (
    <Modal
      className="mailpoet-premium-modal"
      title={upgradeInfo.title}
      closeButtonLabel={__('Cancel', 'mailpoet')}
      {...props}
    >
      <div>
        {!premiumValidAndActive && children} {upgradeInfo.info}
      </div>
      {isPremiumDownloadAction(action) ? (
        <PremiumDownloadSteps
          action={action}
          onCancel={props.onRequestClose}
          cancelLabel={__('Cancel', 'mailpoet')}
        />
      ) : (
        <div className="mailpoet-premium-modal-footer">
          <Button variant="tertiary" onClick={props.onRequestClose}>
            {__('Cancel', 'mailpoet')}
          </Button>
          <Button
            variant="primary"
            href={action}
            onClick={() => trackUpgradeClick(upgradeInfo)}
            {...(upgradeInfo.openInSameTab
              ? {}
              : { target: '_blank', rel: 'noopener noreferrer' })}
          >
            {upgradeInfo.cta}
          </Button>
        </div>
      )}
    </Modal>
  );
}

PremiumModal.displayName = 'PremiumModal';
export { PremiumModal, Props as PremiumModalProps };
