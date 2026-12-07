import {
  ComponentProps,
  EventHandler,
  FocusEvent,
  KeyboardEvent,
  MouseEvent,
  useCallback,
  useState,
} from 'react';
import { Button, Modal } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { MailPoet } from 'mailpoet';
import { PremiumAskForInstall } from './ask-for-install';
import { PremiumActivateOnly, PremiumDownloadSteps } from './download-steps';
import {
  Data,
  premiumFeaturesEnabled,
  trackUpgradeClick,
  UpgradeInfo,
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

type ActionProps = {
  upgradeInfo: UpgradeInfo;
  onRequestClose: Props['onRequestClose'];
  freeVersion?: string;
  onUpdateDone: () => void;
};

function PremiumModalAction({
  upgradeInfo,
  onRequestClose,
  freeVersion,
  onUpdateDone,
}: ActionProps): JSX.Element | null {
  const { action } = upgradeInfo;

  if (typeof action === 'string') {
    return (
      <div className="mailpoet-premium-modal-footer">
        <Button variant="tertiary" onClick={onRequestClose}>
          {__('Cancel', 'mailpoet')}
        </Button>
        <Button
          variant="primary"
          href={action}
          onClick={() => trackUpgradeClick(upgradeInfo)}
          target="_blank"
          rel="noopener noreferrer"
        >
          {upgradeInfo.cta}
        </Button>
      </div>
    );
  }

  switch (action.type) {
    case 'download':
      if (action.activateOnly) {
        return <PremiumActivateOnly action={action} />;
      }
      return (
        <PremiumDownloadSteps
          key={action.variant}
          action={action}
          onUpdateDone={onUpdateDone}
        />
      );
    case 'ask':
      return (
        <PremiumAskForInstall
          who={action.who}
          reason={action.reason}
          onRequestClose={onRequestClose}
          freeVersion={freeVersion}
        />
      );
    case 'reload':
      return (
        <div className="mailpoet-premium-modal-footer">
          <Button variant="tertiary" onClick={onRequestClose}>
            {__('Cancel', 'mailpoet')}
          </Button>
          <Button variant="primary" onClick={() => window.location.reload()}>
            {upgradeInfo.cta}
          </Button>
        </div>
      );
    default:
      return null;
  }
}

function PremiumModal({
  data = {},
  children,
  tracking,
  ...props
}: Props): JSX.Element {
  const upgradeInfo = useUpgradeInfo(data, tracking);
  // The update intro says Premium is older; once the steps show it up to date, that is no longer true.
  const [updateDone, setUpdateDone] = useState(false);
  const onUpdateDone = useCallback(() => setUpdateDone(true), []);

  return (
    <Modal
      className="mailpoet-premium-modal"
      title={upgradeInfo.title}
      closeButtonLabel={__('Cancel', 'mailpoet')}
      {...props}
    >
      {!updateDone && (
        <div className="mailpoet-premium-modal-intro">
          {!premiumValidAndActive && children} {upgradeInfo.info}
        </div>
      )}
      <PremiumModalAction
        upgradeInfo={upgradeInfo}
        onRequestClose={props.onRequestClose}
        freeVersion={data.freeVersion}
        onUpdateDone={onUpdateDone}
      />
    </Modal>
  );
}

PremiumModal.displayName = 'PremiumModal';
export { PremiumModal, Props as PremiumModalProps };
