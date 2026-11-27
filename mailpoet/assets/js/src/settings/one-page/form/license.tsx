import { __, sprintf } from '@wordpress/i18n';
import { dateI18n } from '@wordpress/date';
import { useSelector, useSetting } from 'settings/store/hooks';
import { MssStatus } from 'settings/store/types';
import { KeyInput } from 'common/premium-key/key-input';
import { KeyActivationButton } from 'common/premium-key/key-activation-button';
import { FromAddressModal } from '../../pages/key-activation/key-activation';
import { hasKeyProblem } from '../key-status';
import { getLicenseStatus, LicenseStatus } from './license-status';
import { ExternalLink, StatusBadge } from './parts';

// The status from the last key check says whether the Sending Service was
// the method then. Choosing it now doesn't recheck, so a key that works
// with the Sending Service counts as active for it.
function isKeyValidForMss(status: MssStatus | null): boolean {
  return (
    status === MssStatus.VALID_MSS_ACTIVE ||
    status === MssStatus.VALID_MSS_NOT_ACTIVE
  );
}

export function useKeyProblem(): boolean {
  const state = useSelector('getKeyActivationState');
  const [method] = useSetting('mta', 'method');
  return hasKeyProblem({
    isKeyValid: state.isKeyValid,
    mssAccessRestriction: state.mssAccessRestriction,
    premiumAccessRestriction: state.premiumAccessRestriction,
    isMssTheSendingMethod: method === 'MailPoet',
    isMssActiveForKey: isKeyValidForMss(state.mssStatus),
  });
}

export function useLicenseStatus(): LicenseStatus {
  const state = useSelector('getKeyActivationState');
  const keyProblem = useKeyProblem();
  const [method] = useSetting('mta', 'method');
  const [keyState] = useSetting('mta', 'mailpoet_api_key_state');
  return getLicenseStatus({
    hasKey: !!state.key,
    isKeyValid: state.isKeyValid,
    keyProblem,
    isMssTheSendingMethod: method === 'MailPoet',
    isApproved: keyState?.data?.is_approved !== false,
    keyState: keyState?.state ?? null,
    expiresAt: keyState?.data?.expire_at ?? null,
  });
}

function licenseLabel(status: LicenseStatus): string {
  switch (status.kind) {
    case 'not-activated':
      return __('Not activated', 'mailpoet');
    case 'expiring':
      return sprintf(
        // translators: %s is a short date, for example "12 Dec".
        __('Expires %s', 'mailpoet'),
        dateI18n('j M', status.expiresAt, undefined),
      );
    case 'pending-approval':
      return __('Pending approval', 'mailpoet');
    case 'sending-paused':
      return __('Sending paused', 'mailpoet');
    case 'needs-attention':
      return __('Needs attention', 'mailpoet');
    default:
      return __('Active', 'mailpoet');
  }
}

export function LicenseBadge() {
  const status = useLicenseStatus();
  return (
    <StatusBadge intent={status.intent}>{licenseLabel(status)}</StatusBadge>
  );
}

export function LicenseKeyControl() {
  return (
    <div className="mailpoet-settings-license-key">
      <label
        className="mailpoet-settings-field-label"
        htmlFor="mailpoet_premium_key"
      >
        {__('Activation key', 'mailpoet')}
      </label>
      <div className="mailpoet-settings-license-key-row">
        <KeyInput />
        <KeyActivationButton label={__('Verify', 'mailpoet')} />
      </div>
      <p className="mailpoet-settings-field-help">
        {__('It’s in your MailPoet account.', 'mailpoet')}{' '}
        <ExternalLink href="https://account.mailpoet.com/account?utm_source=plugin&utm_medium=settings&utm_campaign=activate-existing-plan&ref=settings-key-activation">
          {__('Get your activation key', 'mailpoet')}
        </ExternalLink>
      </p>
      <FromAddressModal />
    </div>
  );
}
