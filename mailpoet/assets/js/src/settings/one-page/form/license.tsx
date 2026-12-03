import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { dateI18n } from '@wordpress/date';
import { Button, Notice, Stack } from '@wordpress/ui';
import { useAction, useSelector, useSetting } from 'settings/store/hooks';
import type { SaveFailed } from 'settings/store/types';
import { KeyInput } from 'common/premium-key/key-input';
import { useKeyVerification } from 'common/premium-key/key-activation-button';
import { FromAddressModal } from '../../pages/key-activation/key-activation';
import { hasKeyProblem, isKeyValidForMss } from '../key-status';
import { useSenderContext } from './sender-context';
import { getLicenseStatus, LicenseStatus } from './license-status';
import { ExternalLink, StatusBadge } from './parts';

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

// Shown when the Sending Service sends with a key that no longer works.
function SendingPausedNotice() {
  return (
    <Notice.Root intent="error">
      <Notice.Title>{__('All sending is paused', 'mailpoet')}</Notice.Title>
      <Notice.Description>
        {__(
          'Your key to send with MailPoet is invalid or has expired. Enter a new key, or send with your web host under Sending service.',
          'mailpoet',
        )}
      </Notice.Description>
      <Notice.Actions>
        <ExternalLink
          href={`https://account.mailpoet.com?s=${
            (window.mailpoet_subscribers_count ?? 0) + 1
          }`}
        >
          {__('Purchase a key', 'mailpoet')}
        </ExternalLink>
      </Notice.Actions>
    </Notice.Root>
  );
}

// The Sending Service sends with a key that doesn't work. Plan limits keep
// their own messages, which explain when sending resumes.
export function useIsSendingPausedByKey(): boolean {
  const status = useLicenseStatus();
  const { isKeyValid } = useSelector('getKeyActivationState');
  return status.kind === 'sending-paused' && isKeyValid === false;
}

const KEY_SETTINGS = [
  ['mta', 'mailpoet_api_key'],
  ['mta', 'mailpoet_api_key_state'],
  ['premium', 'premium_key'],
  ['premium', 'premium_key_state'],
];

export function LicenseKeyControl() {
  const isPaused = useIsSendingPausedByKey();
  // The page shows the new key state without reloading.
  const { verifyKey, isDisabled, messages } = useKeyVerification({
    inPlace: true,
  });
  const { addAuthorizedEmail, refresh } = useSenderContext();
  const loadSettingPaths = useAction('loadSettingPaths');
  // Busy until the page shows the result, so checks can't overlap.
  const [isUpdating, setIsUpdating] = useState(false);
  return (
    <div className="mailpoet-settings-license-key">
      {isPaused && <SendingPausedNotice />}
      <label
        className="mailpoet-settings-field-label"
        htmlFor="mailpoet_premium_key"
      >
        {__('Activation key', 'mailpoet')}
      </label>
      <Stack
        direction="row"
        align="center"
        gap="sm"
        wrap="wrap"
        className="mailpoet-settings-license-key-row"
      >
        <KeyInput />
        <Button
          className="mailpoet-verify-key-button"
          disabled={isDisabled || isUpdating}
          loading={isUpdating}
          onClick={async () => {
            setIsUpdating(true);
            try {
              await verifyKey();
              // The server stored the checked key even when it isn't valid,
              // and a later Save would write the old one back.
              const result = (await loadSettingPaths(
                KEY_SETTINGS,
              )) as unknown as SaveFailed | { type: 'PARTIAL_SAVE_DONE' };
              if (result.type === 'SAVE_FAILED') {
                throw new Error('The key settings could not be loaded.');
              }
              await refresh();
            } catch {
              // The page is out of date; the page load reads it again.
              window.location.reload();
            } finally {
              setIsUpdating(false);
            }
          }}
        >
          {__('Verify', 'mailpoet')}
        </Button>
      </Stack>
      {!isPaused && messages}
      <p className="mailpoet-settings-field-help">
        {__('It’s in your MailPoet account.', 'mailpoet')}{' '}
        <ExternalLink href="https://account.mailpoet.com/account?utm_source=plugin&utm_medium=settings&utm_campaign=activate-existing-plan&ref=settings-key-activation">
          {__('Get your activation key', 'mailpoet')}
        </ExternalLink>
      </p>
      <FromAddressModal onAuthorized={addAuthorizedEmail} />
    </div>
  );
}
