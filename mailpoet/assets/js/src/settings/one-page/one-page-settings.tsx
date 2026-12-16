import { __ } from '@wordpress/i18n';
import { HashRouter, Route, Routes } from 'react-router-dom';
import { MssAccessNotices } from 'notices/mss-access-notices';
import { GlobalNotices } from 'notices/global-notices';
import { Notices } from 'notices/notices.jsx';
import { SnackbarList } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';
import { UnsavedChangesNotice } from 'common/notices/unsaved-changes-notice';
import { Page } from '@wordpress/admin-ui';
import MailPoetIcon from 'mailpoet-custom-email-editor-blocks/powered-by-mailpoet/mailpoet-icon';
import { SaveButton } from '../components';
import { SettingsPage } from './settings-page';
import { useIsSendingPausedByKey } from './form/license';

function SettingsSnackbars() {
  const notices = useSelect(
    (select) =>
      select(noticesStore)
        .getNotices()
        .filter(({ type }) => type === 'snackbar'),
    [],
  );
  const { removeNotice } = useDispatch(noticesStore);
  return (
    <SnackbarList
      notices={notices}
      className="mailpoet-settings-snackbars"
      onRemove={removeNotice}
    />
  );
}

export function OnePageSettings() {
  const isPausedByKey = useIsSendingPausedByKey();
  return (
    <HashRouter>
      <Routes>
        <Route
          path="*"
          element={
            <Page
              className="mailpoet-settings-page"
              visual={
                <span className="mailpoet-settings-logo">
                  <MailPoetIcon />
                </span>
              }
              title={__('Settings', 'mailpoet')}
              actions={
                <SaveButton
                  onlyWithChanges
                  snackbar
                  label={__('Save changes', 'mailpoet')}
                />
              }
              showSidebarToggle={false}
            >
              <div className="mailpoet-settings-content">
                {/* Below the header, so they don't push it down. */}
                <GlobalNotices />
                <Notices />
                {/* The License key card explains an invalid key. */}
                <MssAccessNotices hideInvalidKeyNotice={isPausedByKey} />
                <UnsavedChangesNotice storeName="mailpoet-settings" />
                <SettingsPage />
                <SettingsSnackbars />
              </div>
            </Page>
          }
        />
      </Routes>
    </HashRouter>
  );
}
