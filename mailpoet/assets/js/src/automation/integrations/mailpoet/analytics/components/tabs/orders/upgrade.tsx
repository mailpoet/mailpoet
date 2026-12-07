import { useState } from 'react';
import { Button, Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { PremiumModal } from '../../../../../../../common/premium-modal';
import {
  Data,
  isUpgradeUrlAction,
  trackUpgradeClick,
  UtmParams,
  useUpgradeInfo,
} from '../../../../../../../common/premium-modal/upgrade-info';

const data: Data = { capabilities: { detailedAnalytics: true } };
const tracking: UtmParams = {
  utm_medium: 'upsell_modal',
  utm_campaign: 'automation-analytics',
};

export function Upgrade(): JSX.Element {
  const upgradeInfo = useUpgradeInfo(data, tracking);
  const [showModal, setShowModal] = useState(false);
  const { action } = upgradeInfo;
  const isReload = !isUpgradeUrlAction(action) && action.type === 'reload';

  return (
    <Notice
      className="mailpoet-analytics-upgrade-banner"
      status="warning"
      isDismissible={false}
    >
      <span className="mailpoet-analytics-upgrade-banner__inner">
        <span>
          <strong>
            {__("You're previewing a report with sample data.", 'mailpoet')}
          </strong>{' '}
          {upgradeInfo.info}
        </span>

        {isUpgradeUrlAction(upgradeInfo.action) ? (
          <Button
            variant="primary"
            href={upgradeInfo.action}
            onClick={() => trackUpgradeClick(upgradeInfo)}
            target="_blank"
            rel="noopener noreferrer"
          >
            {upgradeInfo.cta}
          </Button>
        ) : (
          <Button
            variant="primary"
            onClick={() =>
              isReload ? window.location.reload() : setShowModal(true)
            }
          >
            {upgradeInfo.cta}
          </Button>
        )}
      </span>
      {showModal && (
        <PremiumModal
          data={data}
          tracking={tracking}
          onRequestClose={() => setShowModal(false)}
        >
          {__("You're previewing a report with sample data.", 'mailpoet')}
        </PremiumModal>
      )}
    </Notice>
  );
}
