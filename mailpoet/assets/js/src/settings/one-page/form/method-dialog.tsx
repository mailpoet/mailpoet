import { useMemo, useState } from 'react';
import { merge, cloneDeep } from 'lodash';
import { __ } from '@wordpress/i18n';
import { Button, Modal } from '@wordpress/components';
import { DataForm, useFormValidity } from '@wordpress/dataviews';
import type { Form } from '@wordpress/dataviews';
import type { Settings } from 'settings/store/types';
import type { SettingsField } from './fields';

export type MethodForm = { fields: SettingsField[]; form: Form };

// Edits the sending method on a copy of the settings. Apply hands the
// changes to the page, Cancel drops them.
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
  const cancel = () => {
    onCancel();
    onClose();
  };
  const [changes, setChanges] = useState<Record<string, unknown>>({});
  const draft = useMemo(
    () => merge(cloneDeep(data), changes) as Settings,
    [data, changes],
  );
  const { validity, isValid } = useFormValidity(
    draft,
    methodForm.fields,
    methodForm.form,
  );
  return (
    <Modal
      title={__('Sending method', 'mailpoet')}
      onRequestClose={cancel}
      size="medium"
    >
      <DataForm<Settings>
        data={draft}
        fields={methodForm.fields}
        form={methodForm.form}
        validity={validity}
        onChange={(edits) => setChanges((current) => merge({}, current, edits))}
      />
      <div className="mailpoet-settings-modal-footer">
        <Button variant="tertiary" onClick={cancel} __next40pxDefaultSize>
          {__('Cancel', 'mailpoet')}
        </Button>
        <Button
          variant="primary"
          disabled={!isValid}
          onClick={() => {
            onApply(changes);
            onClose();
          }}
          __next40pxDefaultSize
        >
          {__('Apply', 'mailpoet')}
        </Button>
      </div>
    </Modal>
  );
}
