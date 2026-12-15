import type { ComponentProps } from 'react';
import type { Badge } from '@wordpress/ui';

export type EngagementScoreType =
  | 'unknown'
  | 'dormant'
  | 'low'
  | 'good'
  | 'excellent';

export type EngagementScoreBadgeType =
  | 'unknown'
  | 'dormant'
  | 'average'
  | 'good'
  | 'excellent';

export function getEngagementScoreBadgeType(
  engagementScore?: number | null,
  engagementScoreType?: EngagementScoreType,
): EngagementScoreBadgeType {
  switch (engagementScoreType) {
    case 'unknown':
    case 'dormant':
    case 'good':
    case 'excellent':
      return engagementScoreType;
    case 'low':
      return 'average';
    default:
      break;
  }

  if (engagementScore == null) {
    return 'unknown';
  }
  if (engagementScore < 20) {
    return 'average';
  }
  if (engagementScore < 50) {
    return 'good';
  }
  return 'excellent';
}

const INTENTS: Record<
  EngagementScoreBadgeType,
  ComponentProps<typeof Badge>['intent']
> = {
  excellent: 'stable',
  good: 'informational',
  average: 'low',
  dormant: 'medium',
  unknown: 'draft',
};

export function getEngagementScoreIntent(
  type: EngagementScoreBadgeType,
): ComponentProps<typeof Badge>['intent'] {
  return INTENTS[type];
}
