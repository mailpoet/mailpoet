export type LicenseStatus =
  | { kind: 'not-activated'; intent: 'medium' }
  | { kind: 'active'; intent: 'stable' }
  | { kind: 'expiring'; intent: 'medium'; expiresAt: string }
  | { kind: 'pending-approval'; intent: 'informational' }
  | { kind: 'sending-paused'; intent: 'high' }
  | { kind: 'needs-attention'; intent: 'medium' };

type LicenseInput = {
  hasKey: boolean;
  isKeyValid: boolean | null;
  // From hasKeyProblem(): an invalid key, a plan limit or a key that
  // doesn't cover the Sending Service while it is the sending method.
  keyProblem: boolean;
  isMssTheSendingMethod: boolean;
  isMssActiveForKey: boolean;
  isApproved: boolean;
  keyState: string | null;
  expiresAt: string | null;
};

export function getLicenseStatus(input: LicenseInput): LicenseStatus {
  if (!input.hasKey && !input.keyProblem) {
    return { kind: 'not-activated', intent: 'medium' };
  }
  if (input.keyProblem) {
    // A key problem stops the Sending Service, so say what the user loses.
    return input.isMssTheSendingMethod
      ? { kind: 'sending-paused', intent: 'high' }
      : { kind: 'needs-attention', intent: 'medium' };
  }
  if (input.isMssTheSendingMethod && !input.isApproved) {
    return { kind: 'pending-approval', intent: 'informational' };
  }
  if (input.keyState === 'expiring' && input.expiresAt) {
    return { kind: 'expiring', intent: 'medium', expiresAt: input.expiresAt };
  }
  return { kind: 'active', intent: 'stable' };
}
