import { __ } from '@wordpress/i18n';
import { Button } from 'common/index';
import { Messages } from 'common/premium-key/messages';
import { MssStatus } from 'settings/store/types';
import { MailPoet } from 'mailpoet';
import { select } from '@wordpress/data';
import { STORE_NAME } from 'settings/store/store-name';
import { useContext, useState } from 'react';
import { GlobalContext } from 'context';
import { useAction, useSelector, useSetting } from 'settings/store/hooks';

type KeyState = {
  is_approved: boolean;
};

type KeyActivationButtonPropType = {
  label: string;
  isFullWidth?: boolean;
  // For pages that explain the key's state themselves.
  hideMessages?: boolean;
};

// Returns whether the page reloads.
const reloadPageAfterKeyActivation = (): boolean => {
  if (!window.location.href.includes('page=mailpoet-settings')) return false; // only reload on settings page
  // Reopen the key activation on reload so the result stays visible.
  window.history.replaceState(null, '', '#/premium');
  setTimeout(() => window.location.reload(), 100); // using setTimeout to add a little delay
  return true;
};

// Verifies the entered key, then reloads the Settings page. A page that
// shows the new key state itself turns off the reload and the full-page
// loading overlay.
export function useKeyVerification({
  inPlace = false,
}: { inPlace?: boolean } = {}) {
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const { notices } = useContext<any>(GlobalContext);
  const state = useSelector('getKeyActivationState');
  const setState = useAction('updateKeyActivationState');
  const verifyMssKey = useAction('verifyMssKey');
  const verifyPremiumKey = useAction('verifyPremiumKey');
  const sendCongratulatoryMssEmail = useAction('sendCongratulatoryMssEmail');
  const [apiKeyState] = useSetting('mta', 'mailpoet_api_key_state', 'data');
  const [isVerifying, setIsVerifying] = useState(false);

  const saveStateFromAddressModalCanBeShown = (status: boolean) => {
    sessionStorage.setItem(
      'mailpoet_from_address_modal_can_be_shown',
      JSON.stringify(status),
    );
    void setState({ fromAddressModalCanBeShown: status });
  };

  async function activationCallback() {
    await verifyMssKey(state.key);
    void sendCongratulatoryMssEmail();
    saveStateFromAddressModalCanBeShown(true);
  }

  const showPendingApprovalNotice =
    state.inProgress === false &&
    state.mssStatus === MssStatus.VALID_MSS_ACTIVE &&
    apiKeyState &&
    (apiKeyState as KeyState).is_approved === false;

  const isDisabled = state.key === '' || state.key === null;
  const [showRefreshMessage, setShowRefreshMessage] = useState(true);

  const verifyKey = async () => {
    if (!state.key) {
      notices.error(
        <p>
          {__('Please specify a license key before validating it.', 'mailpoet')}
        </p>,
        { scroll: true },
      );
      return;
    }
    await setState({
      mssStatus: null,
      premiumStatus: null,
      premiumInstallationStatus: null,
    });
    setIsVerifying(true);
    if (!inPlace) {
      MailPoet.Modal.loading(true);
    }
    void setState({ inProgress: true });
    // Re-verifying a key that already works with MSS keeps the current sending method
    await verifyMssKey(state.key, true);
    const currentMssStatus =
      select(STORE_NAME).getKeyActivationState().mssStatus;
    if (currentMssStatus === MssStatus.VALID_MSS_ACTIVE) {
      await sendCongratulatoryMssEmail();
    }
    await verifyPremiumKey(state.key);
    void setState({ inProgress: false });
    if (!inPlace) {
      MailPoet.Modal.loading(false);
    }
    saveStateFromAddressModalCanBeShown(true);
    // pending approval refresh link should only show on refresh of the page and should get hidden after the refresh button is clicked
    setShowRefreshMessage(false);
    // The page reloads on Settings, so it stays busy until then.
    if (inPlace || !reloadPageAfterKeyActivation()) {
      setIsVerifying(false);
    }
  };

  const messages =
    state.isKeyValid !== null
      ? Messages(
          state,
          showPendingApprovalNotice,
          activationCallback,
          verifyKey,
          showRefreshMessage,
        )
      : null;

  return { verifyKey, isDisabled, isVerifying, messages };
}

export function KeyActivationButton({
  label,
  isFullWidth = false,
  hideMessages = false,
}: KeyActivationButtonPropType) {
  const { verifyKey, isDisabled, messages } = useKeyVerification();
  return (
    <>
      <Button
        className="mailpoet-verify-key-button"
        type="button"
        onClick={verifyKey}
        isFullWidth={isFullWidth}
        isDisabled={isDisabled}
      >
        {label}
      </Button>
      {!hideMessages && messages}
    </>
  );
}
