import { __ } from '@wordpress/i18n';
import { HashRouter, Route, Routes } from 'react-router-dom';
import { MssAccessNotices } from 'notices/mss-access-notices';
import { UnsavedChangesNotice } from 'common/notices/unsaved-changes-notice';
import { PageHeader } from 'common/page-header/page-header';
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
            <>
              <PageHeader
                heading={__('Settings', 'mailpoet')}
                headingPrefix={
                  <span className="mailpoet-settings-header-logo">
                    <MailPoetIcon />
                  </span>
                }
                className="mailpoet-settings-header"
              >
                <SaveButton
                  onlyWithChanges
                  label={__('Save changes', 'mailpoet')}
                />
              </PageHeader>
              {/* The License key card explains an invalid key. */}
              <MssAccessNotices hideInvalidKeyNotice={isPausedByKey} />
              <UnsavedChangesNotice storeName="mailpoet-settings" />
              <SettingsPage />
            </>
          }
        />
      </Routes>
    </HashRouter>
  );
}
