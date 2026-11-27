import { __ } from '@wordpress/i18n';
import { GlobalNotices } from 'notices/global-notices';
import { MssAccessNotices } from 'notices/mss-access-notices';
import { Notices } from 'notices/notices.jsx';
import { Loading } from 'common/loading';
import { HashRouter, Route, Routes } from 'react-router-dom';
import { TopBar } from 'common/top-bar/top-bar';
import { UnsavedChangesNotice } from 'common/notices/unsaved-changes-notice';
import { PageHeader } from 'common/page-header/page-header';
import { OtherSendingMethods } from './pages/send-with/other/other-sending-methods';
import { SettingsPage } from './one-page/settings-page';
import { SaveButton } from './components';
import { useSelector } from './store/hooks';
import { SendingMethodConfirmationModal } from './components/sending-method-confirmation-modal';

const isOnSendWithPage = window.location.href.includes('/mta');

export function Settings() {
  const isSaving = useSelector('isSaving');
  return (
    <>
      <TopBar />
      {isSaving && <Loading />}
      <GlobalNotices />
      <Notices />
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
      {window.mailpoet_mss_active &&
        !window.mailpoet_mss_key_valid &&
        !isOnSendWithPage && <SendingMethodConfirmationModal />}
    </>
  );
}
