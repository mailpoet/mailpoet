import { MssStatus } from 'settings/store/types';

export type KeyProblemInput = {
  isKeyValid: boolean | null;
  mssAccessRestriction: string | null;
  premiumAccessRestriction: string | null;
  isMssTheSendingMethod: boolean;
  isMssActiveForKey: boolean;
};

export function hasKeyProblem({
  isKeyValid,
  mssAccessRestriction,
  premiumAccessRestriction,
  isMssTheSendingMethod,
  isMssActiveForKey,
}: KeyProblemInput): boolean {
  return (
    isKeyValid === false ||
    !!mssAccessRestriction ||
    !!premiumAccessRestriction ||
    (isMssTheSendingMethod && !isMssActiveForKey)
  );
}

// The status from the last key check says whether the Sending Service was
// the method then. Choosing it now doesn't recheck, so a key that works
// with the Sending Service counts as active for it.
export function isKeyValidForMss(status: MssStatus | null): boolean {
  return (
    status === MssStatus.VALID_MSS_ACTIVE ||
    status === MssStatus.VALID_MSS_NOT_ACTIVE
  );
}
