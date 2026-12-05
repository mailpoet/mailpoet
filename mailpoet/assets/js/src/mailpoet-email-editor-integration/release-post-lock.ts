import { select } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';

type PostLockUtils = { unlockNonce: string; ajaxUrl: string };

/**
 * Releases the post lock when the person leaves the editor, so an agent can
 * change the email right away. Core's editor would release it on beforeunload,
 * which also fires when the person then cancels leaving, so it isn't given the
 * lock taken on load. Heartbeats still put the refreshed lock in the store.
 */
export function releasePostLockOnLeave(): void {
  // The current post changes while the person edits the template, and the lock is the email's.
  const postId = window.WooCommerceEmailEditor?.current_post_id ?? '';
  window.addEventListener('pagehide', (event) => {
    // The page may come back from the back/forward cache with the content it had.
    if (event.persisted || !postId) {
      return;
    }
    const editor = select(editorStore);
    const lock =
      editor.getActivePostLock() ||
      window.WooCommerceEmailEditor?.active_post_lock;
    const { postLockUtils } = editor.getEditorSettings() as {
      postLockUtils?: PostLockUtils;
    };
    if (!lock || !postLockUtils || editor.isPostLocked()) {
      return;
    }
    const data = new FormData();
    data.append('action', 'wp-remove-post-lock');
    data.append('_wpnonce', postLockUtils.unlockNonce);
    data.append('post_ID', postId);
    data.append('active_post_lock', lock);
    navigator.sendBeacon(postLockUtils.ajaxUrl, data);
  });
}
