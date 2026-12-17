import { useEffect, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { MailPoet } from 'mailpoet';
import { GlobalNotices } from 'notices/global-notices';
import { MssAccessNotices } from 'notices/mss-access-notices';
import { Notices } from 'notices/notices.jsx';
import { Loading } from 'common/loading';
import { t } from 'common/functions';
import { RoutedTabs } from 'common/tabs/routed-tabs';
import { Tab } from 'common/tabs/tab';
import { TopBar } from 'common/top-bar/top-bar';
import { UnsavedChangesNotice } from 'common/notices/unsaved-changes-notice';
import { PageHeader } from 'common/page-header/page-header';
import {
  Advanced,
  Basics,
  KeyActivation,
  SendWith,
  SignupConfirmation,
  WooCommerce,
} from './pages';
import { useSelector } from './store/hooks';
import { SendingMethodConfirmationModal } from './components/sending-method-confirmation-modal';
import { OnePageSettings } from './one-page/one-page-settings';
import { linkTarget } from './one-page/navigation';
import { isOnePageLayout, layoutName } from './layout';

const isOnSendWithPage = window.location.href.includes('/mta');

function TabbedSettings() {
  const hasWooCommerce = useSelector('hasWooCommerce');
  return (
    <>
      <PageHeader heading={__('Settings', 'mailpoet')} />
      <MssAccessNotices />
      <UnsavedChangesNotice storeName="mailpoet-settings" />
      <RoutedTabs activeKey="basics">
        <Tab
          key="basics"
          route="basics/:showModal?"
          title={t('basicsTab')}
          automationId="basic_settings_tab"
        >
          <Basics />
        </Tab>
        <Tab
          key="signup"
          title={t('signupConfirmationTab')}
          automationId="signup_settings_tab"
        >
          <SignupConfirmation />
        </Tab>
        <Tab
          key="mta"
          route="mta/:subPage?"
          title={t('sendWithTab')}
          automationId="send_with_settings_tab"
        >
          <SendWith />
        </Tab>
        {hasWooCommerce && (
          <Tab
            key="woocommerce"
            title={t('wooCommerceTab')}
            automationId="woocommerce_settings_tab"
          >
            <WooCommerce />
          </Tab>
        )}
        <Tab
          key="advanced"
          title={t('advancedTab')}
          automationId="settings-advanced-tab"
        >
          <Advanced />
        </Tab>
        <Tab
          key="premium"
          title={t('keyActivationTab')}
          automationId="activation_settings_tab"
        >
          <KeyActivation subscribersCount={window.mailpoet_subscribers_count} />
        </Tab>
      </RoutedTabs>
    </>
  );
}

export function Settings() {
  const isSaving = useSelector('isSaving');
  const isOnePage = isOnePageLayout();
  // Read before the tabs redirect an empty hash to the first tab.
  const [initialHash] = useState(() => window.location.hash);
  useEffect(() => {
    MailPoet.trackEvent('Settings > page viewed', {
      Layout: layoutName(),
      'Link target': linkTarget(initialHash.slice(1)),
    });
  }, [initialHash]);
  return (
    <>
      {/* The one-page layout has its own header with the logo. */}
      {!isOnePage && <TopBar />}
      {isSaving && <Loading />}
      {/* The one-page layout shows them below its header. */}
      {!isOnePage && <GlobalNotices />}
      {!isOnePage && <Notices />}
      {isOnePage ? <OnePageSettings /> : <TabbedSettings />}
      {/* The one-page layout says so in the License key card, which opens
          by itself, and it checks keys without reloading. */}
      {!isOnePage &&
        window.mailpoet_mss_active &&
        !window.mailpoet_mss_key_valid &&
        !isOnSendWithPage && <SendingMethodConfirmationModal />}
    </>
  );
}
