import { __ } from '@wordpress/i18n';
import { HashRouter, Route, Routes } from 'react-router-dom';
import { MssAccessNotices } from 'notices/mss-access-notices';
import { UnsavedChangesNotice } from 'common/notices/unsaved-changes-notice';
import { PageHeader } from 'common/page-header/page-header';
import { SaveButton } from '../components';
import { SettingsPage } from './settings-page';

export function OnePageSettings() {
  return (
    <HashRouter>
      <Routes>
        <Route
          path="*"
          element={
            <>
              <PageHeader
                heading={__('Settings', 'mailpoet')}
                className="mailpoet-settings-header"
              >
                <SaveButton onlyWithChanges />
              </PageHeader>
              <MssAccessNotices />
              <UnsavedChangesNotice storeName="mailpoet-settings" />
              <SettingsPage />
            </>
          }
        />
      </Routes>
    </HashRouter>
  );
}
