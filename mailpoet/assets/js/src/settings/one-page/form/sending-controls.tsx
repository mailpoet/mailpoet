import { useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import type { DataFormControlProps } from '@wordpress/dataviews';
import {
  Field,
  Fieldset,
  InputControl,
  Notice,
  Radio,
  RadioGroup,
  Stack,
} from '@wordpress/ui';
import { useAction, useSelector } from 'settings/store/hooks';
import { MssStatus, Settings, TestEmailState } from 'settings/store/types';
import {
  recommendedFrequency,
  sendingMethodFromProvider,
} from './sending-method';
import { useKeyProblem, useLicenseStatus, LicenseBadge } from './license';
import { ExternalLink, SettingBlock, StatusBadge } from './parts';
import { MethodDialog, MethodForm } from './method-dialog';

type ControlProps = DataFormControlProps<Settings>;

type SendingWindow = Window & {
  mailpoet_free_plan_url?: string;
  mailpoet_current_user_email?: string;
};
const sendingWindow = window as SendingWindow;

const MINUTES_PER_DAY = 1440;

export function emailsPerDay(emails: string, interval: string): number {
  const perInterval = parseInt(emails, 10);
  const minutes = parseInt(interval, 10);
  if (!perInterval || !minutes) {
    return 0;
  }
  return Math.floor((MINUTES_PER_DAY * perInterval) / minutes);
}

export function intervalLabel(minutes: number): string {
  return sprintf(
    // translators: %d is a number of minutes.
    _n('every %d minute', 'every %d minutes', minutes, 'mailpoet'),
    minutes,
  );
}

function speedLine(emails: string, interval: string): string {
  return sprintf(
    // translators: %1$s is a number of emails, %2$s a time span such as "every 5 minutes", %3$s the number of emails per day.
    __('%1$s emails %2$s. That’s %3$s emails per day.', 'mailpoet'),
    emails,
    intervalLabel(parseInt(interval, 10)),
    emailsPerDay(emails, interval).toLocaleString(),
  );
}

function MssKeyLine() {
  const status = useLicenseStatus();
  const keyProblem = useKeyProblem();
  const { key } = useSelector('getKeyActivationState');
  // Without a key, say how to get one, also when sending is already paused.
  if (!key) {
    return (
      <p className="mailpoet-settings-field-help">
        {__('Needs an activation key.', 'mailpoet')}{' '}
        <ExternalLink href={sendingWindow.mailpoet_free_plan_url}>
          {__('Get a free plan', 'mailpoet')}
        </ExternalLink>{' '}
        <Link className="mailpoet-link" to="/premium">
          {__('Enter your key', 'mailpoet')}
        </Link>
      </p>
    );
  }
  if (status.kind === 'active') {
    return (
      <StatusBadge intent="stable">{__('Active', 'mailpoet')}</StatusBadge>
    );
  }
  return (
    <p className="mailpoet-settings-field-help">
      <LicenseBadge />{' '}
      {keyProblem || status.kind !== 'expiring'
        ? __('See License key above.', 'mailpoet')
        : null}
    </p>
  );
}

function methodSummary(
  data: Settings,
  webHosts: Record<string, { name: string }>,
): { name: string; detail: string } {
  switch (data.smtp_provider) {
    case 'manual':
      return {
        name: 'SMTP',
        detail: [data.mta.host, data.mta.port].filter(Boolean).join(':'),
      };
    case 'AmazonSES':
      return { name: 'Amazon SES', detail: data.mta.region };
    case 'SendGrid':
      return { name: 'SendGrid', detail: '' };
    default:
      return {
        name: __('Your web host', 'mailpoet'),
        detail: webHosts[data.web_host]?.name ?? '',
      };
  }
}

function MethodSummary({
  data,
  onChange,
}: {
  data: Settings;
  onChange: () => void;
}) {
  const webHosts = useSelector('getWebHosts');
  const { name, detail } = methodSummary(data, webHosts);
  return (
    <div className="mailpoet-settings-method">
      <span>
        <strong>{name}</strong>
        {detail && <> · {detail}</>}
      </span>
      <Button variant="secondary" size="compact" onClick={onChange}>
        {__('Change sending method', 'mailpoet')}
      </Button>
    </div>
  );
}

// Choosing the Sending Service needs a key that covers it. Without one,
// the choice takes the user to the License key card instead.
export function SendWithControl({
  data,
  onChange,
  methodForm,
}: ControlProps & { methodForm: MethodForm }) {
  const navigate = useNavigate();
  // Set when choosing Other opened the dialog, to undo that on Cancel.
  const [dialog, setDialog] = useState<null | { undo?: Partial<Settings> }>(
    null,
  );
  const { mssStatus } = useSelector('getKeyActivationState');
  const isMssKeyValid = mssStatus !== null && mssStatus !== MssStatus.INVALID;
  const isMss = data.mta.method === 'MailPoet';

  const choose = (value: string) => {
    if (value === 'other') {
      onChange(sendingMethodFromProvider(data.smtp_provider));
      // Choosing Other means picking a method, so the dialog opens.
      setDialog({
        undo: { mta_group: data.mta_group, mta: { ...data.mta } },
      });
      return;
    }
    if (!isMssKeyValid) {
      navigate('/premium');
      return;
    }
    // The Sending Service only sends to subscribers who confirmed.
    onChange({
      mta_group: 'mailpoet',
      mta: { method: 'MailPoet' },
      signup_confirmation: { enabled: '1' },
    });
  };

  const options = [
    {
      value: 'mailpoet',
      label: __('MailPoet Sending Service (recommended)', 'mailpoet'),
      description: __(
        'Reach the inbox, not the spam box. Free up to 500 subscribers.',
        'mailpoet',
      ),
      extra: <MssKeyLine />,
    },
    {
      value: 'other',
      label: __('Other', 'mailpoet'),
      description: __(
        'Your web host, SMTP, Amazon SES or SendGrid.',
        'mailpoet',
      ),
      extra: isMss ? null : (
        <MethodSummary data={data} onChange={() => setDialog({})} />
      ),
    },
  ];

  // Built from the parts of RadioGroupControl, so the key status can sit
  // under the Sending Service option.
  return (
    <Field.Root>
      <Fieldset.Root
        render={
          <RadioGroup
            value={isMss ? 'mailpoet' : 'other'}
            onValueChange={(value) => choose(`${value}`)}
          />
        }
      >
        <Fieldset.Legend>{__('Send with', 'mailpoet')}</Fieldset.Legend>
        {options.map((option) => (
          <Field.Item
            key={option.value}
            render={<Stack gap="sm" align="start" />}
          >
            <Radio value={option.value} />
            <Stack direction="column" gap="xs">
              <Field.Label variant="plain">{option.label}</Field.Label>
              <Field.Description>{option.description}</Field.Description>
              {option.extra}
            </Stack>
          </Field.Item>
        ))}
      </Fieldset.Root>
      {dialog && (
        <MethodDialog
          data={data}
          methodForm={methodForm}
          onApply={onChange}
          onClose={() => setDialog(null)}
          onCancel={() => {
            if (dialog.undo) {
              onChange(dialog.undo);
            }
          }}
        />
      )}
    </Field.Root>
  );
}

export function RecommendedSpeed({ data }: ControlProps) {
  const hosts = useSelector('getWebHosts');
  const amazonSes = useSelector('getAmazonSesOptions');
  const sendGrid = useSelector('getSendGridOptions');
  const speed = recommendedFrequency(
    { provider: data.smtp_provider, webHost: data.web_host },
    { web: hosts, smtp: { AmazonSES: amazonSes, SendGrid: sendGrid } },
  );
  return (
    <p className="mailpoet-settings-field-help">
      {speedLine(speed.emails, speed.interval)}
    </p>
  );
}

export function CustomSpeed({ data }: ControlProps) {
  const hosts = useSelector('getWebHosts');
  const amazonSes = useSelector('getAmazonSesOptions');
  const sendGrid = useSelector('getSendGridOptions');
  const recommended = recommendedFrequency(
    { provider: data.smtp_provider, webHost: data.web_host },
    { web: hosts, smtp: { AmazonSES: amazonSes, SendGrid: sendGrid } },
  );
  const { emails, interval } = data.mta.frequency;
  const recommendedPerDay = emailsPerDay(
    recommended.emails,
    recommended.interval,
  );
  return (
    <>
      <p className="mailpoet-settings-field-help">
        {speedLine(emails, interval)}
      </p>
      {emailsPerDay(emails, interval) > recommendedPerDay && (
        <Notice.Root intent="warning">
          <Notice.Description>
            {sprintf(
              // translators: %s is a number of emails per day.
              __(
                'Sending more than your host or provider recommends (%s emails per day) may break their terms. Contact them if you want to send more.',
                'mailpoet',
              ),
              recommendedPerDay.toLocaleString(),
            )}
          </Notice.Description>
        </Notice.Root>
      )}
    </>
  );
}

// Sends with the values in the dialog, including the ones not applied yet.
export function TestEmailControl({ data }: ControlProps) {
  // The address the last test went to, even if the field changed since.
  const [sentTo, setSentTo] = useState('');
  const [email, setEmail] = useState(
    sendingWindow.mailpoet_current_user_email ?? '',
  );
  const { state, error } = useSelector('getTestEmailState');
  const sendTestEmail = useAction('sendTestEmail');
  const isSending = state === TestEmailState.SENDING;
  return (
    <SettingBlock
      label={__('Test the sending method', 'mailpoet')}
      help={__(
        'Sends with the method above, including changes you haven’t applied yet.',
        'mailpoet',
      )}
    >
      <div className="mailpoet-settings-inline-row">
        <InputControl
          type="email"
          label={__('Send the test to', 'mailpoet')}
          hideLabelFromVision
          value={email}
          onValueChange={(value) => setEmail(`${value}`)}
        />
        <Button
          variant="secondary"
          disabled={!email || isSending}
          isBusy={isSending}
          onClick={() => {
            setSentTo(email);
            void sendTestEmail(email, data.mta);
          }}
          __next40pxDefaultSize
        >
          {__('Send test email', 'mailpoet')}
        </Button>
      </div>
      {/* Only results of a test sent from this dialog. */}
      {sentTo && state === TestEmailState.SUCCESS && (
        <Notice.Root intent="success">
          <Notice.Description>
            {sprintf(
              // translators: %s is an email address.
              __('Test email sent to %s.', 'mailpoet'),
              sentTo,
            )}
          </Notice.Description>
        </Notice.Root>
      )}
      {sentTo && state === TestEmailState.FAILURE && (
        <Notice.Root intent="error">
          <Notice.Description>{error.join(' ')}</Notice.Description>
        </Notice.Root>
      )}
    </SettingBlock>
  );
}

export function SpfNotice() {
  return (
    <Notice.Root intent="info">
      <Notice.Title>
        {__('Set up SPF for better delivery', 'mailpoet')}
      </Notice.Title>
      <Notice.Description>
        {__(
          'An SPF record in your domain’s DNS shows you’re allowed to send from it, which helps your emails reach the inbox. Your host’s documentation explains how to add one.',
          'mailpoet',
        )}
      </Notice.Description>
    </Notice.Root>
  );
}
