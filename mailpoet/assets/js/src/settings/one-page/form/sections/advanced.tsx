import { __ } from '@wordpress/i18n';
import { InputControl } from '@wordpress/ui';
import { useSelector } from 'settings/store/hooks';
import { choiceField, customField } from '../fields';
import { ReinstallControl } from '../action-controls';
import { ExternalLink, SettingBlock, SummaryValue, WithLink } from '../parts';
import { ShortcodeControl } from '../shortcode-control';
import type { SettingsContext, SettingsSection, SummaryProps } from '../types';

function cronLabels(): Record<string, string> {
  return {
    'Action Scheduler': __('Action Scheduler (recommended)', 'mailpoet'),
    WordPress: __('Visitors to your website', 'mailpoet'),
    'Linux Cron': __('Server side cron (Linux cron)', 'mailpoet'),
    Disabled: __('Disabled', 'mailpoet'),
  };
}

function BackgroundTasksValue({ item }: SummaryProps) {
  return <SummaryValue>{cronLabels()[item.cron_trigger.method]}</SummaryValue>;
}

function TroubleshootingValue({ item }: SummaryProps) {
  const labels = {
    everything: __('Logging: everything', 'mailpoet'),
    errors: __('Logging: errors only', 'mailpoet'),
    nothing: __('Logging: off', 'mailpoet'),
  };
  return <SummaryValue>{labels[item.logging]}</SummaryValue>;
}

function LinuxCronCommand() {
  const paths = useSelector('getPaths');
  return (
    <SettingBlock
      label={__('Add this command to your crontab', 'mailpoet')}
      help={__('Run it every minute: */1 * * * *', 'mailpoet')}
    >
      <InputControl
        label={__('Command', 'mailpoet')}
        hideLabelFromVision
        readOnly
        value={`php ${paths.plugin}/mailpoet-cron.php ${paths.root}`}
      />
    </SettingBlock>
  );
}

function RolesControl() {
  const hasMembersPlugin = useSelector('hasMembersPlugin');
  return hasMembersPlugin ? (
    <a className="mailpoet-link" href="?page=roles">
      {__('Manage roles and capabilities', 'mailpoet')}
    </a>
  ) : (
    <ExternalLink href="https://wordpress.org/plugins/members/">
      {__('Get the Members plugin', 'mailpoet')}
    </ExternalLink>
  );
}

function ArchiveShortcode() {
  return (
    <ShortcodeControl
      name="mailpoet_archive"
      label={__('Archive page', 'mailpoet')}
      help={__('Shows a list of past newsletters.', 'mailpoet')}
      filtersLabel={__('Archive filters', 'mailpoet')}
    />
  );
}

function SubscribersCountShortcode() {
  return (
    <ShortcodeControl
      name="mailpoet_subscribers_count"
      label={__('Subscriber count', 'mailpoet')}
      help={__('Shows the total number of confirmed subscribers.', 'mailpoet')}
      filtersLabel={__('Subscriber count filters', 'mailpoet')}
    />
  );
}

export function advancedSection(context: SettingsContext): SettingsSection {
  const labels = cronLabels();
  const cronMethods = [
    'Action Scheduler',
    'WordPress',
    'Linux Cron',
    // Only sites where sending was turned off on purpose see this choice.
    ...(context.isCronDisabled ? ['Disabled'] : []),
  ];
  return {
    id: 'advanced',
    label: __('Advanced', 'mailpoet'),
    cards: [
      {
        id: 'background-tasks',
        label: __('Background tasks', 'mailpoet'),
        description: __('Most sites never need to change these.', 'mailpoet'),
        Value: BackgroundTasksValue,
        fields: [
          choiceField(
            'cron_trigger.method',
            __('Newsletter task scheduler', 'mailpoet'),
            cronMethods.map((value) => ({ value, label: labels[value] })),
            {
              description: (
                <WithLink
                  text={__('What activates your newsletter queue.', 'mailpoet')}
                  href="https://kb.mailpoet.com/article/129-newsletter-task-scheduler-cron"
                />
              ),
            },
          ),
          customField(
            'linux-cron-command',
            __('Linux cron command', 'mailpoet'),
            LinuxCronCommand,
            {
              isVisible: (settings) =>
                settings.cron_trigger.method === 'Linux Cron',
            },
          ),
          choiceField(
            'sending_status_retention_days',
            __('Sending status data retention', 'mailpoet'),
            [
              { value: '', label: __('Never (default)', 'mailpoet') },
              { value: '30', label: __('After 1 month', 'mailpoet') },
              { value: '60', label: __('After 2 months', 'mailpoet') },
              { value: '90', label: __('After 3 months', 'mailpoet') },
              { value: '180', label: __('After 6 months', 'mailpoet') },
            ],
            {
              description: __(
                'How long per-subscriber sending records are kept. Keep them indefinitely for compliance or audits.',
                'mailpoet',
              ),
            },
          ),
        ],
        children: [
          'cron_trigger.method',
          'linux-cron-command',
          'sending_status_retention_days',
        ],
      },
      {
        id: 'access',
        label: __('Access', 'mailpoet'),
        description: __(
          'MailPoet uses the free Members plugin to choose which WordPress roles can use which features.',
          'mailpoet',
        ),
        fields: [
          customField(
            'roles',
            __('Roles and capabilities', 'mailpoet'),
            RolesControl,
          ),
        ],
        children: ['roles'],
      },
      {
        id: 'shortcodes',
        label: __('Shortcodes', 'mailpoet'),
        description: __(
          'Show your email archive or subscriber count on any page or post.',
          'mailpoet',
        ),
        fields: [
          customField(
            'shortcode-archive',
            __('Archive page', 'mailpoet'),
            ArchiveShortcode,
          ),
          customField(
            'shortcode-subscribers-count',
            __('Subscriber count', 'mailpoet'),
            SubscribersCountShortcode,
          ),
        ],
        children: ['shortcode-archive', 'shortcode-subscribers-count'],
      },
      {
        id: 'troubleshooting',
        label: __('Troubleshooting', 'mailpoet'),
        description: __(
          'Logs and reset options for when something goes wrong.',
          'mailpoet',
        ),
        Value: TroubleshootingValue,
        fields: [
          choiceField(
            'logging',
            __('Logging', 'mailpoet'),
            [
              { value: 'everything', label: __('Everything', 'mailpoet') },
              { value: 'errors', label: __('Errors only', 'mailpoet') },
              { value: 'nothing', label: __('Nothing', 'mailpoet') },
            ],
            {
              control: 'select',
              description: (
                <>
                  {__('Logs plugin behaviour for diagnostics.', 'mailpoet')}{' '}
                  <a className="mailpoet-link" href="?page=mailpoet-help#/logs">
                    {__('See the logs', 'mailpoet')}
                  </a>
                </>
              ),
            },
          ),
          customField(
            'reinstall',
            __('Reinstall from scratch', 'mailpoet'),
            ReinstallControl,
          ),
        ],
        children: ['logging', 'reinstall'],
      },
    ],
  };
}
