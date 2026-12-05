import { MailPoet } from 'mailpoet';

export function* recalculateSubscribersScore(): Generator<{
  type: string;
  endpoint: string;
  action: string;
}> {
  MailPoet.Modal.loading(true);
  const { success, error } = (yield {
    type: 'CALL_API',
    endpoint: 'settings',
    action: 'recalculateSubscribersScore',
  }) as { success: boolean; error?: string[] };
  MailPoet.Modal.loading(false);
  if (!success) {
    return { type: 'SAVE_FAILED', error };
  }
  // Not SAVE_DONE: it would switch off the warning for unsaved edits
  return null;
}
