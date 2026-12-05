import { __ } from '@wordpress/i18n';
import { HashRouter, Route, Routes } from 'react-router-dom';
import { MssAccessNotices } from 'notices/mss-access-notices';
import { UnsavedChangesNotice } from 'common/notices/unsaved-changes-notice';
import { Page } from '@wordpress/admin-ui';
import MailPoetIcon from 'mailpoet-custom-email-editor-blocks/powered-by-mailpoet/mailpoet-icon';
import { SaveButton } from '../components';
import { SettingsPage } from './settings-page';
import { useIsSendingPausedByKey } from './form/license';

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
                  label={__('Save changes', 'mailpoet')}
                />
              }
              showSidebarToggle={false}
            >
              <div className="mailpoet-settings-content">
                {/* The License key card explains an invalid key. */}
                <MssAccessNotices hideInvalidKeyNotice={isPausedByKey} />
                <UnsavedChangesNotice storeName="mailpoet-settings" />
                <SettingsPage />
              </div>
            </Page>
          }
        />
      </Routes>
    </HashRouter>
  );
}
