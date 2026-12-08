import { useEffect, useState } from 'react';
import { Button, Modal, Spinner } from '@wordpress/components';
import { InputControl, Stack } from '@wordpress/ui';
import { __ } from '@wordpress/i18n';
import type { ListedPreset } from './api';
import { getPreviewCacheKey, loadPreview } from './thumbnail';

type NameFormProps = {
  label?: string;
  defaultTitle: string;
  submitLabel: string;
  // Resolves to true when the preset was saved.
  onSubmit: (title: string) => Promise<boolean>;
  onClose: () => void;
};

export function PresetNameForm({
  label = __('Preset name', 'mailpoet'),
  defaultTitle,
  submitLabel,
  onSubmit,
  onClose,
}: NameFormProps) {
  const [title, setTitle] = useState(defaultTitle);
  const [isSaving, setIsSaving] = useState(false);
  const trimmedTitle = title.trim();

  const submit = async () => {
    setIsSaving(true);
    const isSaved = await onSubmit(trimmedTitle);
    setIsSaving(false);
    if (isSaved) {
      onClose();
    }
  };

  return (
    <form
      onSubmit={(event) => {
        event.preventDefault();
        if (trimmedTitle !== '' && !isSaving) void submit();
      }}
    >
      <Stack direction="column" gap="lg">
        <InputControl label={label} value={title} onValueChange={setTitle} />
        <Stack direction="row" gap="sm" justify="flex-end">
          <Button
            __next40pxDefaultSize
            variant="tertiary"
            onClick={onClose}
            disabled={isSaving}
          >
            {__('Cancel', 'mailpoet')}
          </Button>
          <Button
            __next40pxDefaultSize
            variant="primary"
            type="submit"
            isBusy={isSaving}
            disabled={isSaving || trimmedTitle === ''}
          >
            {submitLabel}
          </Button>
        </Stack>
      </Stack>
    </form>
  );
}

type PreviewModalProps = {
  preset: ListedPreset;
  onClose: () => void;
  // Shown for built-in presets, which can't be edited themselves.
  onDuplicateAndEdit?: () => Promise<void>;
};

export function PresetPreviewModal({
  preset,
  onClose,
  onDuplicateAndEdit,
}: PreviewModalProps) {
  const [html, setHtml] = useState<string | null>(null);
  const [hasError, setHasError] = useState(false);
  const [isDuplicating, setIsDuplicating] = useState(false);

  const cacheKey = getPreviewCacheKey(preset);

  useEffect(() => {
    const controller = new AbortController();
    loadPreview(preset.id, cacheKey, controller.signal)
      .then(setHtml)
      .catch((error: Error) => {
        if (error.name !== 'AbortError') setHasError(true);
      });
    return () => controller.abort();
  }, [preset.id, cacheKey]);

  return (
    <Modal
      title={preset.title}
      onRequestClose={onClose}
      size="large"
      className="mailpoet-email-templates-preview-modal mailpoet-email-templates-preview-modal--email"
    >
      {html === null && !hasError && <Spinner />}
      {hasError && <p>{__('Preview unavailable', 'mailpoet')}</p>}
      {html !== null && (
        <iframe title={preset.title} sandbox="" srcDoc={html} />
      )}
      {onDuplicateAndEdit && (
        <Stack direction="row" gap="sm" justify="flex-end">
          <Button
            __next40pxDefaultSize
            variant="primary"
            isBusy={isDuplicating}
            disabled={isDuplicating}
            onClick={() => {
              // Stays busy until the editor opens, or the parent closes the preview on failure.
              setIsDuplicating(true);
              void onDuplicateAndEdit();
            }}
          >
            {__('Duplicate and edit', 'mailpoet')}
          </Button>
        </Stack>
      )}
    </Modal>
  );
}
