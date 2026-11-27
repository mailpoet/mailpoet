import { useEffect, useMemo, useState } from 'react';
import { useLocation } from 'react-router-dom';
import { merge, cloneDeep } from 'lodash';
import { DataForm, useFormValidity } from '@wordpress/dataviews';
import { VisuallyHidden } from '@wordpress/ui';
import { useAction, useSelector } from 'settings/store/hooks';
import type { Settings } from 'settings/store/types';
import { SaveButton } from 'settings/components';
import { resolveHashTarget } from './navigation';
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
  const segments = useSelector('getSegments');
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
      segments,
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
      segments,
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
      ...(context.hasWooCommerce ? [woocommerceSection(context)] : []),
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

  useEffect(() => {
    if (!target) {
      return undefined;
    }
    setOpenCards((current) => new Set([...current, ...target.open]));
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

export function SettingsPage() {
  const { pathname } = useLocation();
  const target = useMemo(() => resolveHashTarget(pathname), [pathname]);
  return (
    <SenderProvider showModal={target?.showModal}>
      <div className="mailpoet-settings-onepage">
        <SettingsForm target={target} />
        <SaveButton />
      </div>
    </SenderProvider>
  );
}
