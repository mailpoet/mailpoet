import { useAction, useSelector, useSetting } from 'settings/store/hooks';
import { t } from 'common/functions';
import { MssStatus } from 'settings/store/types';
import { Inputs, Label } from 'settings/components';
import { SetFromAddressModal } from 'common/set-from-address-modal';
import { useEffect, useState } from 'react';
import ReactStringReplace from 'react-string-replace';
import { KeyActivationButton } from 'common/premium-key/key-activation-button';
import { KeyInput } from 'common/premium-key/key-input';

type Props = {
  subscribersCount: number;
};

const premiumTabDescription = ReactStringReplace(
  t('premiumTabDescription'),
  /\[link\](.*?)\[\/link\]/g,
  (text) => (
    <a
      key="premium-tab-description"
      href="https://account.mailpoet.com/account?utm_source=plugin&utm_medium=settings&utm_campaign=activate-existing-plan&ref=settings-key-activation"
      target="_blank"
      rel="noopener noreferrer"
    >
      {text}
    </a>
  ),
);

const premiumTabGetKey = ReactStringReplace(
  t('premiumTabGetKey'),
  /\[link\](.*?)\[\/link\]/g,
  (text) => (
    <a
      key="premium-tab-get-key"
      href="https://account.mailpoet.com/account?utm_source=plugin&utm_medium=settings&utm_campaign=activate-existing-plan&ref=settings-key-activation"
      target="_blank"
      rel="noopener noreferrer"
    >
      {text}
    </a>
  ),
);

// After a key starts working with the Sending Service, MailPoet asks for a
// sender address it may send from.
export function FromAddressModal({
  onAuthorized,
}: {
  // Lets the page know about the authorized address.
  onAuthorized?: (address: string) => void;
} = {}) {
  const state = useSelector('getKeyActivationState');
  const setState = useAction('updateKeyActivationState');
  const sendCongratulatoryMssEmail = useAction('sendCongratulatoryMssEmail');
  const [senderAddress, setSenderAddress] = useSetting('sender', 'address');
  const [unauthorizedAddresses, setUnauthorizedAddresses] = useSetting(
    'authorized_emails_addresses_check',
  );
  const markSettingsSaved = useAction('markSettingsSaved');
  // After a reload only sessionStorage keeps the modal open, and clearing it
  // doesn't render again, so closing needs its own state.
  const [isClosed, setIsClosed] = useState(false);
  // A new key check asks for the address again.
  useEffect(() => {
    if (state.fromAddressModalCanBeShown) {
      setIsClosed(false);
    }
  }, [state.fromAddressModalCanBeShown]);
  // The modal saved the address
  const setAuthorizedAddress = async (address: string) => {
    sessionStorage.removeItem('mailpoet_from_address_modal_can_be_shown');
    await setSenderAddress(address);
    await setUnauthorizedAddresses(null);
    void markSettingsSaved([
      ['sender', 'address'],
      ['authorized_emails_addresses_check'],
    ]);
    onAuthorized?.(address);
  };

  const showFromAddressModal =
    !isClosed &&
    (state.fromAddressModalCanBeShown ||
      JSON.parse(
        sessionStorage.getItem('mailpoet_from_address_modal_can_be_shown'),
      )) &&
    state.mssStatus === MssStatus.VALID_MSS_ACTIVE &&
    (!senderAddress || unauthorizedAddresses);

  if (!showFromAddressModal) {
    return null;
  }
  return (
    <SetFromAddressModal
      onRequestClose={() => {
        setIsClosed(true);
        void setState({ fromAddressModalCanBeShown: false });
        void sendCongratulatoryMssEmail();
        sessionStorage.removeItem('mailpoet_from_address_modal_can_be_shown');
      }}
      setAuthorizedAddress={setAuthorizedAddress}
    />
  );
}

export function KeyActivation({ subscribersCount }: Props) {
  return (
    <div className="mailpoet-settings-grid">
      <Label
        htmlFor="mailpoet_premium_key"
        title={t('premiumTabActivationKeyLabel')}
        description={
          <>
            {premiumTabDescription}
            <br />
            <br />
            {premiumTabGetKey}
            <br />
            <br />
            {ReactStringReplace(
              t('premiumTabGetPlan'),
              /\[link\](.*?)\[\/link\]/g,
              (text) => (
                <a
                  key="premium-tab-get-plan"
                  href={`https://account.mailpoet.com/?s=${subscribersCount}&utm_source=plugin&utm_medium=settings&utm_campaign=create-new-plan&ref=settings-key-activation`}
                  target="_blank"
                  rel="noopener noreferrer"
                >
                  {text}
                </a>
              ),
            )}
          </>
        }
      />
      <Inputs>
        <KeyInput />
        <KeyActivationButton label={t('premiumTabVerifyButton')} />
      </Inputs>
      <FromAddressModal />
    </div>
  );
}
