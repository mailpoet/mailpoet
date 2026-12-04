import { MouseEvent, useCallback, useEffect, useState } from 'react';
import { Button } from '@wordpress/components';
import { createInterpolateElement } from '@wordpress/element';
import { MailPoet } from 'mailpoet';
import { isErrorResponse } from '../../ajax';
import { getPremiumDownloadCopy, premiumAccountUrl } from './download-copy';
import {
  PremiumDownloadAction,
  premiumInstallEvents,
  PremiumPluginStatus,
} from './upgrade-info';

type DownloadForm = {
  url: string;
  api_key: string;
  upload_url: string;
  is_dotcom: boolean;
};

const requestPremiumApi = async <T,>(action: string): Promise<T> => {
  const response = await MailPoet.Ajax.post<{ data: T }>({
    api_version: MailPoet.apiVersion,
    endpoint: 'premium',
    action,
  });
  return response.data;
};

const getErrorMessage = (error: unknown): string | undefined =>
  isErrorResponse(error) ? error.errors[0]?.message : undefined;

type Props = {
  action: PremiumDownloadAction;
  onCancel?: (event: MouseEvent) => void;
  cancelLabel?: string;
};

export function PremiumDownloadSteps({
  action,
  onCancel,
  cancelLabel,
}: Props): JSX.Element {
  const copy = getPremiumDownloadCopy();
  const [form, setForm] = useState<DownloadForm>();
  const [error, setError] = useState<string>();
  const [linking, setLinking] = useState(false);

  useEffect(() => {
    let cancelled = false;
    requestPremiumApi<DownloadForm>('getDownloadForm')
      .then((data) => !cancelled && setForm(data))
      .catch(
        (e) => !cancelled && setError(getErrorMessage(e) ?? copy.formError),
      );
    return () => {
      cancelled = true;
    };
  }, [copy.formError]);

  const checkStatus = useCallback(async () => {
    try {
      const status = await requestPremiumApi<PremiumPluginStatus>('getStatus');
      if (status.premium_plugin_installed) {
        action.onInstalled(status);
      }
    } catch (_) {
      // Try again on the next focus.
    }
  }, [action]);

  // The upload happens in another tab, and the page-load data goes stale, so check on open and on return.
  useEffect(() => {
    const onFocus = () => {
      void checkStatus();
    };
    onFocus();
    window.addEventListener('focus', onFocus);
    return () => window.removeEventListener('focus', onFocus);
  }, [checkStatus]);

  const linkOnDotcom = useCallback(async () => {
    setLinking(true);
    setError(undefined);
    try {
      await requestPremiumApi('installPlugin');
      await checkStatus();
    } catch (e) {
      setError(getErrorMessage(e) ?? copy.formError);
    }
    setLinking(false);
  }, [checkStatus, copy.formError]);

  return (
    <div className="mailpoet-premium-download-steps">
      <p>{copy.replaceNote}</p>
      <p>{copy.comeBack}</p>
      <p className="mailpoet-premium-download-fallback">
        {createInterpolateElement(copy.fallback, {
          a: (
            <a href={premiumAccountUrl} target="_blank" rel="noreferrer">
              {' '}
            </a>
          ),
        })}
      </p>
      {error && (
        <p className="mailpoet-premium-modal-error" role="alert">
          {error}
        </p>
      )}
      <div className="mailpoet-premium-modal-footer">
        {onCancel && (
          <Button variant="tertiary" onClick={onCancel}>
            {cancelLabel}
          </Button>
        )}
        {form?.is_dotcom && (
          <Button
            variant="primary"
            isBusy={linking}
            disabled={linking}
            onClick={linkOnDotcom}
          >
            {copy.installOnDotcom}
          </Button>
        )}
        <Button
          variant="secondary"
          href={form?.upload_url}
          disabled={!form}
          onClick={() => {
            MailPoet.trackEvent(premiumInstallEvents.uploadScreenOpened);
          }}
          target="_blank"
          rel="noopener noreferrer"
        >
          {copy.openUploadScreen}
        </Button>
        <form
          method="post"
          action={form?.url}
          target="_blank"
          className="mailpoet-premium-download-form"
          onSubmit={(event) => {
            // The modal can sit inside another form (the Send page), which would cancel this submit.
            event.stopPropagation();
            MailPoet.trackEvent(premiumInstallEvents.downloadClicked);
          }}
        >
          <input type="hidden" name="api_key" value={form?.api_key ?? ''} />
          <Button
            variant={form?.is_dotcom ? 'secondary' : 'primary'}
            type="submit"
            isBusy={!form && !error}
            disabled={!form}
          >
            {copy.download}
          </Button>
        </form>
      </div>
    </div>
  );
}
