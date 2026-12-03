import { useContext, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { select } from '@wordpress/data';
// @wordpress/ui has no destructive button style yet.
import { Button as ComponentsButton } from '@wordpress/components';
import type { DataFormControlProps } from '@wordpress/dataviews';
import { AlertDialog, Button, CheckboxControl } from '@wordpress/ui';
import { MailPoet } from 'mailpoet';
import { GlobalContext } from 'context';
import { useAction, useSelector } from 'settings/store/hooks';
import { STORE_NAME } from 'settings/store/store-name';
import type {
  Action,
  SaveFailed,
  SaveResult,
  Settings,
} from 'settings/store/types';
import { SettingBlock, WithLink } from './parts';

type ControlProps = DataFormControlProps<Settings>;

// Turning sign-up confirmation off asks first, because unconfirmed
// addresses hurt deliverability. The Sending Service requires it.
export function SignupConfirmationControl({ data, onChange }: ControlProps) {
  const [isConfirming, setIsConfirming] = useState(false);
  const isMssActive = useSelector('isMssActive');
  const enabled = data.signup_confirmation.enabled === '1';
  const setEnabled = (value: boolean) =>
    onChange({ signup_confirmation: { enabled: value ? '1' : '' } });

  return (
    <>
      <CheckboxControl
        label={__('Enable sign-up confirmation', 'mailpoet')}
        checked={enabled}
        disabled={isMssActive && enabled}
        onCheckedChange={(checked) =>
          checked ? setEnabled(true) : setIsConfirming(true)
        }
        details={
          <>
            <WithLink
              text={__(
                'New subscribers get an email to confirm before they receive newsletters.',
                'mailpoet',
              )}
              href="https://kb.mailpoet.com/article/128-signup-confirmation-double-opt-in-feature"
              link={__('Read more about double opt-in', 'mailpoet')}
            />
            {isMssActive && (
              <>
                {' '}
                {__('The MailPoet Sending Service requires it.', 'mailpoet')}
              </>
            )}
          </>
        }
      />
      <AlertDialog.Root
        open={isConfirming}
        onOpenChange={setIsConfirming}
        onConfirm={() => setEnabled(false)}
      >
        <AlertDialog.Popup
          title={__('Turn off sign-up confirmation?', 'mailpoet')}
          description={__(
            'New subscribers will be confirmed automatically, without confirming by email. This isn’t recommended: unconfirmed addresses hurt your deliverability.',
            'mailpoet',
          )}
          cancelButtonText={__('Keep it on', 'mailpoet')}
          confirmButtonText={__('Turn off', 'mailpoet')}
        />
      </AlertDialog.Root>
    </>
  );
}

function EditorButton({
  label,
  help,
  buttonText,
  onClick,
  disabled = false,
}: {
  label: string;
  help: string;
  buttonText: string;
  onClick: () => void;
  disabled?: boolean;
}) {
  return (
    <SettingBlock label={label} help={help}>
      <div>
        <Button variant="outline" onClick={onClick} disabled={disabled}>
          {buttonText}
        </Button>
      </div>
    </SettingBlock>
  );
}

export function ConfirmationEmailControl({ data }: ControlProps) {
  const openEmailCustomizer = useAction('openEmailCustomizer');
  const { notices } = useContext(GlobalContext);
  return (
    <EditorButton
      label={__('Confirmation email', 'mailpoet')}
      help={__('Opens in the MailPoet email editor.', 'mailpoet')}
      buttonText={__('Edit email', 'mailpoet')}
      onClick={async () => {
        // On success it opens the editor.
        const result = (await openEmailCustomizer(
          data.signup_confirmation.transactional_email_id,
        )) as unknown as SaveFailed;
        if (result?.type === 'SAVE_FAILED') {
          notices.error(
            <p>
              {result.error?.join(' ') ||
                __('Couldn’t open the email editor. Try again.', 'mailpoet')}
            </p>,
            { scroll: true },
          );
        }
      }}
    />
  );
}

export function WooCommerceEmailControl() {
  const saveSettings = useAction('saveSettings');
  const openWoocommerceCustomizer = useAction('openWoocommerceCustomizer');
  // The same rule as the Save button: don't save settings with errors.
  const hasError = useSelector('hasErrorFlag');
  const { notices } = useContext(GlobalContext);
  return (
    <EditorButton
      label={__('Email template', 'mailpoet')}
      help={__('Saves your changes first.', 'mailpoet')}
      buttonText={__('Save and edit email', 'mailpoet')}
      disabled={hasError}
      onClick={async () => {
        const result = (await saveSettings()) as unknown as SaveResult;
        if (result?.type !== 'FULL_SAVE_DONE') {
          notices.error(
            <p>
              {result?.error?.join(' ') ||
                __('Couldn’t save the settings. Try again.', 'mailpoet')}
            </p>,
            { scroll: true },
          );
          return;
        }
        // The save may have created the email, so use the saved ID.
        const opened = (await openWoocommerceCustomizer(
          select(STORE_NAME).getSettings().woocommerce.transactional_email_id,
        )) as unknown as SaveFailed;
        if (opened?.type === 'SAVE_FAILED') {
          notices.error(
            <p>
              {opened.error?.join(' ') ||
                __('Couldn’t open the email editor. Try again.', 'mailpoet')}
            </p>,
            { scroll: true },
          );
        }
      }}
    />
  );
}

export function RecalculateScoresControl() {
  const [isBusy, setIsBusy] = useState(false);
  const recalculateSubscribersScore = useAction('recalculateSubscribersScore');
  const { notices } = useContext(GlobalContext);
  return (
    <SettingBlock
      label={__('Recalculate subscriber scores', 'mailpoet')}
      help={__(
        'Recalculates engagement scores for all subscribers in the background. This can take a while.',
        'mailpoet',
      )}
    >
      <div>
        <Button
          variant="outline"
          loading={isBusy}
          onClick={async () => {
            setIsBusy(true);
            const result =
              (await recalculateSubscribersScore()) as unknown as SaveFailed;
            setIsBusy(false);
            if (result?.type === 'SAVE_FAILED') {
              notices.error(
                <p>
                  {result?.error?.join(' ') ||
                    __('Couldn’t start recalculating. Try again.', 'mailpoet')}
                </p>,
                { scroll: true },
              );
              return;
            }
            notices.info(
              <p>
                {__(
                  'Recalculating subscriber scores. This can take a while.',
                  'mailpoet',
                )}
              </p>,
              { scroll: true },
            );
          }}
        >
          {__('Recalculate scores', 'mailpoet')}
        </Button>
      </div>
    </SettingBlock>
  );
}

export function ReinstallControl() {
  const [isConfirming, setIsConfirming] = useState(false);
  const reinstall = useAction('reinstall');
  return (
    <SettingBlock
      label={__('Reinstall from scratch', 'mailpoet')}
      help={__(
        'Deletes all MailPoet data and reinstalls the plugin.',
        'mailpoet',
      )}
    >
      <div>
        <ComponentsButton
          variant="secondary"
          isDestructive
          onClick={() => setIsConfirming(true)}
          data-automation-id="reinstall-button"
          __next40pxDefaultSize
        >
          {__('Reinstall now', 'mailpoet')}
        </ComponentsButton>
      </div>
      <AlertDialog.Root
        open={isConfirming}
        onOpenChange={setIsConfirming}
        onConfirm={async () => {
          const result = (await reinstall()) as unknown as Extract<
            Action,
            { type: 'SAVE_DONE' | 'SAVE_FAILED' }
          >;
          if (result.type === 'SAVE_FAILED') {
            return {
              close: false,
              error:
                result.error?.join(' ') ||
                __('Couldn’t reinstall MailPoet. Try again.', 'mailpoet'),
            };
          }
          window.location.href = `admin.php?page=${MailPoet.mainPageSlug}`;
          return { close: false };
        }}
      >
        <AlertDialog.Popup
          intent="irreversible"
          title={__('Reinstall MailPoet?', 'mailpoet')}
          description={__(
            'This permanently deletes all MailPoet data, including subscribers, lists, emails, forms and settings, then reinstalls the plugin.',
            'mailpoet',
          )}
          confirmButtonText={__('Delete and reinstall', 'mailpoet')}
        />
      </AlertDialog.Root>
    </SettingBlock>
  );
}
