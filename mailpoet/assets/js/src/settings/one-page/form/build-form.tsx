import type { FormField } from '@wordpress/dataviews';
import type { Settings } from 'settings/store/types';
import { customField, displayField, SettingsField } from './fields';
import { ExternalLink, ReadMore } from './parts';
import type { SettingsCard, SettingsSection } from './types';

function CardDescription({ card }: { card: SettingsCard }) {
  return (
    <span className="mailpoet-settings-card-description" data-card-id={card.id}>
      {card.description}
    </span>
  );
}

function linkField(card: SettingsCard): SettingsField[] {
  const { link } = card;
  if (!link) {
    return [];
  }
  return [
    customField(`card-${card.id}-link`, link.label ?? card.label, () =>
      link.label ? (
        <ExternalLink href={link.href}>{link.label}</ExternalLink>
      ) : (
        <ReadMore href={link.href} />
      ),
    ),
  ];
}

function headerFields(card: SettingsCard): SettingsField[] {
  return [
    displayField(`card-${card.id}-description`, () => (
      <CardDescription card={card} />
    )),
    ...(card.Status
      ? [
          displayField(`card-${card.id}-status`, ({ item }) => (
            <card.Status item={item} />
          )),
        ]
      : []),
    ...(card.Value
      ? [
          displayField(`card-${card.id}-value`, ({ item }) => (
            <card.Value item={item} />
          )),
        ]
      : []),
  ];
}

export function getFields(sections: SettingsSection[]): SettingsField[] {
  return sections.flatMap((section) =>
    section.cards.flatMap((card) => [
      ...headerFields(card),
      ...linkField(card),
      ...card.fields,
    ]),
  );
}

function cardForm(
  card: SettingsCard,
  settings: Settings,
  isOpened: boolean,
): FormField {
  return {
    id: card.id,
    label: card.label,
    layout: {
      type: 'card',
      isCollapsible: true,
      isOpened,
      summary: [
        { id: `card-${card.id}-description`, visibility: 'always' },
        ...(card.Status
          ? [{ id: `card-${card.id}-status`, visibility: 'always' as const }]
          : []),
        ...(card.Value
          ? [
              {
                id: `card-${card.id}-value`,
                visibility: 'when-collapsed' as const,
              },
            ]
          : []),
      ],
    },
    children: [
      ...(card.link ? [`card-${card.id}-link`] : []),
      ...(typeof card.children === 'function'
        ? card.children(settings)
        : card.children),
    ],
  };
}

// Each section is a card that can't collapse, holding its setting cards.
export function sectionForm(
  section: SettingsSection,
  settings: Settings,
  openCards: Set<string>,
): FormField {
  return {
    id: section.id,
    label: section.label,
    layout: { type: 'card', isCollapsible: false },
    children: section.cards.map((card) =>
      cardForm(card, settings, openCards.has(card.id)),
    ),
  };
}
