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
