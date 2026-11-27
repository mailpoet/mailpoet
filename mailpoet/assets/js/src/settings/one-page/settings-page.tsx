import { useEffect, useMemo, useState } from 'react';
import { useLocation } from 'react-router-dom';
import { CollapsibleCard, Stack, Text } from '@wordpress/ui';
import { useSelector } from 'settings/store/hooks';
import { SaveButton } from 'settings/components';
import { CardDefinition, getSections, useKeyProblem } from './cards';
import { resolveHashTarget } from './navigation';

type CardProps = {
  card: CardDefinition;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  showModal?: string;
};

function SettingsCard({ card, open, onOpenChange, showModal }: CardProps) {
  const { Summary, Content } = card;
  return (
    <CollapsibleCard.Root
      id={card.id}
      className="mailpoet-settings-card"
      open={open}
      onOpenChange={onOpenChange}
    >
      <CollapsibleCard.Header
        render={({ children, ...props }) => <h3 {...props}>{children}</h3>}
      >
        <Stack direction="column" gap="xs">
          <Stack direction="row" justify="space-between" gap="md" wrap="wrap">
            <Text variant="heading-md">{card.title}</Text>
            {Summary && (
              <CollapsibleCard.HeaderDescription className="mailpoet-settings-card-summary">
                <Summary />
              </CollapsibleCard.HeaderDescription>
            )}
          </Stack>
          <CollapsibleCard.HeaderDescription>
            {card.description}
          </CollapsibleCard.HeaderDescription>
        </Stack>
      </CollapsibleCard.Header>
      <CollapsibleCard.Content>
        <div className="mailpoet-settings-grid">
          <Content showModal={showModal} />
        </div>
      </CollapsibleCard.Content>
    </CollapsibleCard.Root>
  );
}

export function SettingsPage() {
  const hasWooCommerce = useSelector('hasWooCommerce');
  const sections = useMemo(() => getSections(hasWooCommerce), [hasWooCommerce]);
  const { pathname } = useLocation();
  const target = useMemo(() => resolveHashTarget(pathname), [pathname]);
  const keyProblem = useKeyProblem();
  const [openCards, setOpenCards] = useState<Set<string>>(
    () =>
      new Set([
        ...(keyProblem ? ['license-key'] : []),
        ...(target?.open ?? []),
      ]),
  );

  useEffect(() => {
    if (!target) {
      return undefined;
    }
    setOpenCards((current) => new Set([...current, ...target.open]));
    // Scroll once the cards have opened; cards above the target change its
    // position while they expand.
    const timer = window.setTimeout(() => {
      document
        .getElementById(target.scrollTo)
        ?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }, 300);
    return () => window.clearTimeout(timer);
  }, [target]);

  const setCardOpen = (id: string, open: boolean) =>
    setOpenCards((current) => {
      const next = new Set(current);
      if (open) {
        next.add(id);
      } else {
        next.delete(id);
      }
      return next;
    });

  return (
    <div className="mailpoet-settings-onepage">
      {sections.map((section) => (
        <section
          key={section.id}
          id={section.id}
          className="mailpoet-settings-section"
          aria-labelledby={`${section.id}-heading`}
        >
          <Text
            variant="heading-lg"
            render={({ children, ...props }) => <h2 {...props}>{children}</h2>}
            id={`${section.id}-heading`}
          >
            {section.title}
          </Text>
          <Stack direction="column" gap="sm">
            {section.cards.map((card) => (
              <SettingsCard
                key={card.id}
                card={card}
                open={openCards.has(card.id)}
                onOpenChange={(open) => setCardOpen(card.id, open)}
                showModal={card.id === 'sender' ? target?.showModal : undefined}
              />
            ))}
          </Stack>
        </section>
      ))}
      <SaveButton />
    </div>
  );
}
