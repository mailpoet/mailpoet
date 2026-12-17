import { useEffect, useMemo, useRef, useState } from 'react';
import { useLocation } from 'react-router-dom';
import { MailPoet } from 'mailpoet';
import { select } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { merge, cloneDeep } from 'lodash';
import { DataForm, useFormValidity } from '@wordpress/dataviews';
import { VisuallyHidden } from '@wordpress/ui';
import { useAction, useSelector } from 'settings/store/hooks';
import type { Settings } from 'settings/store/types';
import { STORE_NAME } from 'settings/store/store-name';
import { sharesUsageData } from 'settings/store/usage-consent';
import { SaveButton } from 'settings/components';
import { CardId, clickedLinkTarget, resolveHashTarget } from './navigation';
import { editsToSettingChanges } from './form/edits';
import { getFields, sectionForm } from './form/build-form';
import { initialOpenCards } from './form/open-cards';
import { useKeyProblem } from './form/license';
import { recommendedFrequencyChanges } from './form/sending-method';
import { SenderProvider, useSenderStatus } from './form/sender-context';
import { sendingSection } from './form/sections/sending';
import { signupSection } from './form/sections/signup';
import { subscribersSection } from './form/sections/subscribers';
import { privacySection } from './form/sections/privacy';
import { woocommerceSection } from './form/sections/woocommerce';
import { advancedSection } from './form/sections/advanced';
import type { SettingsContext } from './form/types';

function useSettingsContext(): SettingsContext {
  const hasWooCommerce = useSelector('hasWooCommerce');
  const hasMembersPlugin = useSelector('hasMembersPlugin');
  const environmentType = useSelector('getEnvironmentType');
  const isBuiltInCaptchaSupported = useSelector('isBuiltInCaptchaSupported');
  const pages = useSelector('getPages');
  const paths = useSelector('getPaths');
  const webHosts = useSelector('getWebHosts');
  const amazonSes = useSelector('getAmazonSesOptions');
  const sendGrid = useSelector('getSendGridOptions');
  const settings = useSelector('getSettings');
  // Read once: the Disabled choice stays while the user changes the value.
  const [isCronDisabled] = useState(
    () => settings.cron_trigger.method === 'Disabled',
  );
  return useMemo(
    () => ({
      hasWooCommerce,
      hasMembersPlugin,
      environmentType,
      isBuiltInCaptchaSupported,
      pages,
      paths,
      webHosts,
      hosts: {
        web: webHosts,
        smtp: { AmazonSES: amazonSes, SendGrid: sendGrid },
      },
      isCronDisabled,
    }),
    [
      hasWooCommerce,
      hasMembersPlugin,
      environmentType,
      isBuiltInCaptchaSupported,
      pages,
      paths,
      webHosts,
      amazonSes,
      sendGrid,
      isCronDisabled,
    ],
  );
}

function SettingsForm({
  target,
}: {
  target: ReturnType<typeof resolveHashTarget>;
}) {
  const settings = useSelector('getSettings');
  const context = useSettingsContext();
  const setSetting = useAction('setSetting');
  const setErrorFlag = useAction('setErrorFlag');
  const keyProblem = useKeyProblem();
  const senderStatus = useSenderStatus(settings.sender.address);

  const sections = useMemo(
    () => [
      sendingSection(context),
      signupSection(context),
      subscribersSection(context),
      privacySection(),
      ...(context.hasWooCommerce ? [woocommerceSection()] : []),
      advancedSection(context),
    ],
    [context],
  );
  const fields = useMemo(() => getFields(sections), [sections]);

  const [openCards, setOpenCards] = useState(() =>
    initialOpenCards({
      keyProblem,
      senderNotAuthorized: senderStatus === 'not-authorized',
      target,
    }),
  );

  // The link the page was loaded with; its cards start open.
  const initialTarget = useRef(target);
  const [cardsToReopen, setCardsToReopen] = useState<CardId[]>([]);
  useEffect(() => {
    if (!target) {
      return undefined;
    }
    if (target !== initialTarget.current) {
      // A card opens only when its isOpened setting changes, and the user may
      // have closed a linked card since. Mark the linked cards closed first;
      // the effect below opens them once that render is done.
      setOpenCards(
        (current) =>
          new Set([...current].filter((id) => !target.open.includes(id))),
      );
      setCardsToReopen(target.open);
    }
    // Scroll once the cards have opened; cards above the target change its
    // position while they expand.
    const timer = window.setTimeout(() => {
      document
        .querySelector(`[data-card-id="${target.scrollTo}"]`)
        ?.closest('.dataforms-layouts-card__field')
        ?.scrollIntoView({ behavior: 'smooth', block: 'start' });
      if (target.scrollTo === 'license-key') {
        document
          .getElementById('mailpoet_premium_key')
          ?.focus({ preventScroll: true });
      }
    }, 300);
    return () => window.clearTimeout(timer);
  }, [target]);

  useEffect(() => {
    if (cardsToReopen.length) {
      setOpenCards((current) => new Set([...current, ...cardsToReopen]));
      setCardsToReopen([]);
    }
  }, [cardsToReopen]);

  const sectionForms = useMemo(
    () => sections.map((section) => sectionForm(section, settings, openCards)),
    [sections, settings, openCards],
  );
  const form = useMemo(() => ({ fields: sectionForms }), [sectionForms]);
  const { validity, isValid } = useFormValidity(settings, fields, form);

  useEffect(() => {
    void setErrorFlag(!isValid, 'settings-form');
  }, [isValid, setErrorFlag]);

  // The Sending Service won't send from an address that isn't authorized.
  useEffect(() => {
    void setErrorFlag(senderStatus === 'not-authorized', 'default-sender');
  }, [senderStatus, setErrorFlag]);

  const onChange = (edits: Record<string, unknown>) => {
    const changes = [
      ...editsToSettingChanges(edits),
      ...recommendedFrequencyChanges(
        merge(cloneDeep(settings), edits) as Settings,
        context.hosts,
      ),
    ];
    changes.forEach(([path, value]) => {
      void setSetting(path, value);
    });
  };

  return (
    <>
      {sections.map((section, index) => (
        <section
          key={section.id}
          className="mailpoet-settings-section"
          aria-labelledby={`mailpoet-settings-${section.id}`}
        >
          <VisuallyHidden
            render={({ children, ...props }) => <h2 {...props}>{children}</h2>}
            id={`mailpoet-settings-${section.id}`}
          >
            {section.label}
          </VisuallyHidden>
          <DataForm<Settings>
            data={settings}
            fields={fields}
            form={{ fields: [sectionForms[index]] }}
            onChange={onChange}
            validity={validity}
          />
        </section>
      ))}
    </>
  );
}

// DataForm doesn't report when a card opens, so read it from the click on
// the card header, which toggles the card.
function openedCardId(target: EventTarget): string | null {
  const header =
    target instanceof Element ? target.closest('[aria-expanded]') : null;
  if (header?.getAttribute('aria-expanded') !== 'false') {
    return null;
  }
  return (
    header.querySelector('[data-card-id]')?.getAttribute('data-card-id') ?? null
  );
}

function trackClick(event: MouseEvent) {
  if (!sharesUsageData(select(STORE_NAME).getOriginalSettings())) {
    return;
  }
  const card = openedCardId(event.target);
  if (card) {
    MailPoet.trackEvent('Settings > card opened', { Card: card });
  }
  // Links in notices too, so the whole document. Redirects and the Back
  // button change the location as well, but they aren't followed links.
  const link =
    event.target instanceof Element ? event.target.closest('a[href]') : null;
  const linked =
    link && clickedLinkTarget(link.getAttribute('href'), window.location.href);
  if (linked) {
    MailPoet.trackEvent('Settings > link followed', { 'Link target': linked });
  }
}

export function SettingsPage() {
  // The key changes on every link click, also to the page already open.
  const { pathname, key } = useLocation();
  const target = useMemo(() => {
    const resolved = resolveHashTarget(pathname);
    return resolved && { ...resolved, linkId: key };
  }, [pathname, key]);
  useEffect(() => {
    // Before the card handles the click, while it is still closed.
    document.addEventListener('click', trackClick, true);
    return () => document.removeEventListener('click', trackClick, true);
  }, []);
  return (
    <SenderProvider showModal={target?.showModal}>
      <div className="mailpoet-settings-onepage">
        <SettingsForm target={target} />
        <SaveButton label={__('Save changes', 'mailpoet')} snackbar />
      </div>
    </SenderProvider>
  );
}
