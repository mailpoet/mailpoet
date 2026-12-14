import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { MailPoet } from 'mailpoet';
import { PremiumModal, premiumValidAndActive } from 'common/premium-modal';
import { Item } from 'common/templates';
import { SegmentTemplate } from '../types';
import { getCategoryNameBySlug } from './templates';

type Props = {
  template: SegmentTemplate;
  onSelect: () => void;
};

const isLocked = ({ filters }: SegmentTemplate): boolean => {
  if (filters.length <= 1) {
    return false;
  }
  const maxFilters = MailPoet.capabilities.segmentFilters.value; // 0 is unlimited
  return (
    !premiumValidAndActive || (maxFilters > 0 && filters.length > maxFilters)
  );
};

const getBadge = (template: SegmentTemplate) => {
  if (isLocked(template)) {
    return 'premium';
  }
  return template.isEssential ? 'essential' : undefined;
};

export function TemplateListItem({ template, onSelect }: Props): JSX.Element {
  const [showPremium, setShowPremium] = useState(false);

  return (
    <>
      <Item
        name={template.name}
        description={template.description}
        category={getCategoryNameBySlug(template.category)}
        badge={getBadge(template)}
        onClick={() => {
          if (isLocked(template)) {
            setShowPremium(true);
          } else {
            onSelect();
          }
        }}
      />
      {showPremium && (
        <PremiumModal
          onRequestClose={() => setShowPremium(false)}
          data={{ capabilities: { segmentFilters: template.filters.length } }}
          tracking={{
            utm_medium: 'upsell_modal',
            utm_campaign: 'segment_premium_template',
          }}
        >
          {__(
            'Multiple conditions per segment are not available in the free version of the MailPoet plugin.',
            'mailpoet',
          )}
        </PremiumModal>
      )}
    </>
  );
}
