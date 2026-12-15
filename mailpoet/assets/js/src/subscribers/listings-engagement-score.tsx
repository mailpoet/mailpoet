import { Badge } from '@wordpress/ui';
import { Tooltip } from '../common/tooltip/tooltip';
import { MailPoet } from '../mailpoet';
import {
  getEngagementScoreBadgeType,
  getEngagementScoreIntent,
  type EngagementScoreBadgeType,
  type EngagementScoreType,
} from './engagement-score-badge-type';

export { getEngagementScoreBadgeType };
export type { EngagementScoreBadgeType, EngagementScoreType };

interface Props {
  id: number;
  engagementScore?: number | null;
  engagementScoreType?: EngagementScoreType;
}

export function ListingsEngagementScore({
  id,
  engagementScore,
  engagementScoreType,
}: Props): JSX.Element {
  const badges = {
    unknown: {
      name: MailPoet.I18n.t('unknownBadgeName'),
      tooltipTitle: MailPoet.I18n.t('unknownBadgeTooltip'),
      tooltipText: MailPoet.I18n.t('tooltipUnknown'),
    },
    dormant: {
      name: MailPoet.I18n.t('dormantBadgeName'),
      tooltipTitle: MailPoet.I18n.t('dormantBadgeTooltip'),
      tooltipText: MailPoet.I18n.t('tooltipDormant'),
    },
    excellent: {
      name: MailPoet.I18n.t('excellentBadgeName'),
      tooltipTitle: MailPoet.I18n.t('excellentBadgeTooltip'),
      tooltipText: MailPoet.I18n.t('tooltipExcellent'),
    },
    good: {
      name: MailPoet.I18n.t('goodBadgeName'),
      tooltipTitle: MailPoet.I18n.t('goodBadgeTooltip'),
      tooltipText: MailPoet.I18n.t('tooltipGood'),
    },
    average: {
      name: MailPoet.I18n.t('averageBadgeName'),
      tooltipTitle: MailPoet.I18n.t('averageBadgeTooltip'),
      tooltipText: MailPoet.I18n.t('tooltipAverage'),
    },
  };
  const tooltipId = `badge-${id}`;
  const badgeType = getEngagementScoreBadgeType(
    engagementScore,
    engagementScoreType,
  );
  const badge = badges[badgeType];
  const legend = (type: keyof typeof badges) => (
    <Badge
      className="mailpoet-listing-stats-badge"
      intent={getEngagementScoreIntent(type)}
    >
      {badges[type].name}
    </Badge>
  );
  const tooltipText = (
    <div key={`tooltip-${tooltipId}`}>
      <div className="mailpoet-listing-stats-tooltip-title">
        {badge.tooltipTitle.toUpperCase()}
      </div>
      <div className="mailpoet-listing-stats-tooltip-description">
        {MailPoet.I18n.t('engagementScoreDescription')}
      </div>
      <div className="mailpoet-listing-stats-tooltip-content">
        {legend('unknown')}
        {' : '}
        {badges.unknown.tooltipText}
        <br />
        {legend('dormant')}
        {' : '}
        {badges.dormant.tooltipText}
        <br />
        {legend('excellent')}
        {' : '}
        {badges.excellent.tooltipText}
        <br />
        {legend('good')}
        {' : '}
        {badges.good.tooltipText}
        <br />
        {legend('average')}
        {' : '}
        {badges.average.tooltipText}
      </div>
    </div>
  );
  return (
    <div className="mailpoet-listing-stats-opened-clicked">
      {engagementScore != null && (
        <div className="mailpoet-listing-stats-percentages">
          {engagementScore.toLocaleString(undefined, {
            minimumFractionDigits: 1,
            maximumFractionDigits: 1,
          })}
          %
        </div>
      )}
      <div>
        <span data-tip data-tooltip-id={tooltipId}>
          <Badge
            className="mailpoet-listing-stats-badge"
            intent={getEngagementScoreIntent(badgeType)}
          >
            {badge.name}
          </Badge>
        </span>
        <Tooltip place="top" id={tooltipId}>
          {tooltipText}
        </Tooltip>
      </div>
    </div>
  );
}
