import { useMemo, useState } from 'react';
import { merge, cloneDeep, get, set } from 'lodash';
import { __ } from '@wordpress/i18n';
import { DataForm, useFormValidity } from '@wordpress/dataviews';
import type { Form } from '@wordpress/dataviews';
import { Button, Dialog, Notice } from '@wordpress/ui';
import { dispatch } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';
import { t } from 'common/functions/t';
import { useAction, useSelector } from 'settings/store/hooks';
import type { SaveResult, Settings } from 'settings/store/types';
import type { SettingsField } from './fields';
import { editsToSettingChanges } from './edits';

export type MethodForm = { fields: SettingsField[]; form: Form };

// Edits the sending method on a copy of the settings. Save applies the
// changes and saves all settings, like the Save button; Cancel drops them.
export function MethodDialog({
  data,
  methodForm,
  onApply,
  onClose,
  onCancel,
}: {
  data: Settings;
  methodForm: MethodForm;
  onApply: (changes: Record<string, unknown>) => void;
  onClose: () => void;
  onCancel: () => void;
}) {
  const [changes, setChanges] = useState<Record<string, unknown>>({});
  const [isSaving, setIsSaving] = useState(false);
  const [errors, setErrors] = useState<string[]>([]);
  const saveSettings = useAction('saveSettings');
  // Another setting on the page with an error would be saved too.
  const hasPageError = useSelector('hasErrorFlag');
  const draft = useMemo(
    () => merge(cloneDeep(data), changes) as Settings,
    [data, changes],
  );
  const { validity, isValid } = useFormValidity(
    draft,
    methodForm.fields,
    methodForm.form,
  );
  // Values the page had before a failed save applied the changes.
  const [undoApplied, setUndoApplied] = useState<Record<string, unknown>>();
  const cancel = () => {
    // The request already has the changes; wait for its result.
    if (isSaving) {
      return;
    }
    if (undoApplied) {
      onApply(undoApplied);
    }
    onCancel();
    onClose();
  };
  const save = async () => {
    setIsSaving(true);
    setErrors([]);
    const undo = {};
    editsToSettingChanges(changes).forEach(([path]) =>
      set(undo, path, get(data, path)),
    );
    onApply(changes);
    const result = (await saveSettings()) as unknown as SaveResult;
    setIsSaving(false);
    if (result?.type !== 'FULL_SAVE_DONE') {
      // Keep the values from before the first failed save.
      setUndoApplied((previous) => merge({}, undo, previous));
      setErrors(result?.type === 'SAVE_FAILED' ? result.error ?? [] : []);
      return;
    }
    void dispatch(noticesStore).createSuccessNotice(t('settingsSaved'), {
      type: 'snackbar',
    });
    onClose();
  };

  return (
    <Dialog.Root
      open
      onOpenChange={(open, details) => {
        // A field inside, such as list suggestions, already used this Esc.
        if (!open && !details.event?.defaultPrevented) {
          cancel();
        }
      }}
    >
      <Dialog.Popup size="medium" className="mailpoet-settings-dialog">
        <Dialog.Header>
          <Dialog.Title>{__('Sending method', 'mailpoet')}</Dialog.Title>
          <Dialog.CloseIconButton disabled={isSaving} />
        </Dialog.Header>
        <Dialog.Content>
          {/* The save already has these values; later edits would be lost. */}
          <fieldset className="mailpoet-settings-fieldset" disabled={isSaving}>
            <DataForm<Settings>
              data={draft}
              fields={methodForm.fields}
              form={methodForm.form}
              validity={validity}
              onChange={(edits) =>
                setChanges((current) => merge({}, current, edits))
              }
            />
          </fieldset>
          {errors.length > 0 && (
            <Notice.Root intent="error">
              <Notice.Description>{errors.join(' ')}</Notice.Description>
            </Notice.Root>
          )}
          {hasPageError && (
            <p className="mailpoet-settings-field-help">
              {__(
                'Fix the errors on the Settings page first, then save here.',
                'mailpoet',
              )}
            </p>
          )}
        </Dialog.Content>
        <Dialog.Footer>
          <Button variant="minimal" onClick={cancel} disabled={isSaving}>
            {__('Cancel', 'mailpoet')}
          </Button>
          <Button
            disabled={!isValid || hasPageError || isSaving}
            loading={isSaving}
            onClick={() => {
              void save();
            }}
          >
            {__('Save', 'mailpoet')}
          </Button>
        </Dialog.Footer>
      </Dialog.Popup>
    </Dialog.Root>
  );
}
