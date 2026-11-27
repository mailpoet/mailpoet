import { __ } from '@wordpress/i18n';
import { HashRouter, Route, Routes } from 'react-router-dom';
import { MssAccessNotices } from 'notices/mss-access-notices';
import { UnsavedChangesNotice } from 'common/notices/unsaved-changes-notice';
import { PageHeader } from 'common/page-header/page-header';
import { OtherSendingMethods } from '../pages/send-with/other/other-sending-methods';
import { SaveButton } from '../components';
import { SettingsPage } from './settings-page';

export function OnePageSettings() {
  return (
    <HashRouter>
      <Routes>
        <Route
          path="/mta/other"
          element={
            <>
              <PageHeader heading={__('Settings', 'mailpoet')} />
              <MssAccessNotices />
              <UnsavedChangesNotice storeName="mailpoet-settings" />
              <OtherSendingMethods />
            </>
          }
        />
        <Route
          path="*"
          element={
            <>
              <PageHeader
                heading={__('Settings', 'mailpoet')}
                className="mailpoet-settings-header"
              >
                <SaveButton />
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
