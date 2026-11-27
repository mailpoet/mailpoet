import type { CardId, HashTarget } from '../navigation';

// Cards start closed, except the ones with a problem the user should see
// and the ones a link points to.
export function initialOpenCards({
  keyProblem,
  senderNotAuthorized,
  target,
}: {
  keyProblem: boolean;
  senderNotAuthorized: boolean;
  target: HashTarget | null;
}): Set<CardId> {
  return new Set<CardId>([
    ...(keyProblem ? (['license-key'] as const) : []),
    ...(senderNotAuthorized ? (['sender'] as const) : []),
    ...(target?.open ?? []),
  ]);
}
