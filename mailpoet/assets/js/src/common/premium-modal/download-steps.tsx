import { ReactNode, useCallback, useEffect, useRef, useState } from 'react';
import { Button, Icon } from '@wordpress/components';
import { VisuallyHidden } from '@wordpress/ui';
import { createInterpolateElement } from '@wordpress/element';
import { check, external } from '@wordpress/icons';
import { MailPoet } from 'mailpoet';
import { isErrorResponse } from '../../ajax';
import {
  getPremiumDownloadCopy,
  getStepStateLabel,
  premiumSupportUrl,
} from './download-copy';
import {
  PremiumDotcomAction,
  PremiumDownloadAction,
  premiumInstallEvents,
  PremiumPluginStatus,
} from './upgrade-info';

type DownloadForm = {
  url: string;
  api_key: string;
  upload_url: string;
  plugins_url: string;
  is_dotcom: boolean;
};

type FormState =
  | { status: 'loading' }
  | { status: 'ready'; form: DownloadForm }
  | { status: 'failed' };

type StepState = 'current' | 'done' | 'todo';

const requestPremiumApi = async <T,>(action: string): Promise<T> => {
  const response = await MailPoet.Ajax.post<{ data: T }>({
    api_version: MailPoet.apiVersion,
    endpoint: 'premium',
    action,
  });
  return response.data;
};

const isForbidden = (error: unknown): boolean =>
  isErrorResponse(error) &&
  error.errors.some(({ error: code }) => code === 'forbidden');

const supportLink = (
  <a href={premiumSupportUrl} target="_blank" rel="noreferrer">
    {' '}
  </a>
);

const withSupportLink = (text: string) =>
  createInterpolateElement(text, { a: supportLink });

const reloadPage = () => window.location.reload();

// The upload and the activation happen in other tabs, so check on open and whenever this tab comes back.
const usePremiumStatus = (
  onStatus: (status: PremiumPluginStatus) => void,
): (() => Promise<void>) => {
  const onStatusRef = useRef(onStatus);
  onStatusRef.current = onStatus;
  const inFlight = useRef(false);

  const checkStatus = useCallback(async () => {
    inFlight.current = true;
    try {
      onStatusRef.current(
        await requestPremiumApi<PremiumPluginStatus>('getStatus'),
      );
    } catch (_) {
      // Try again on the next focus.
    } finally {
      inFlight.current = false;
    }
  }, []);

  useEffect(() => {
    // Focus and visibilitychange often fire together when the tab comes back.
    const onReturn = () => {
      if (!inFlight.current) {
        void checkStatus();
      }
    };
    const onVisibilityChange = () => {
      if (document.visibilityState === 'visible') {
        onReturn();
      }
    };
    onReturn();
    window.addEventListener('focus', onReturn);
    document.addEventListener('visibilitychange', onVisibilityChange);
    return () => {
      window.removeEventListener('focus', onReturn);
      document.removeEventListener('visibilitychange', onVisibilityChange);
    };
  }, [checkStatus]);

  return checkStatus;
};

type StepProps = {
  number: number;
  state: StepState;
  title: string;
  children: ReactNode;
};

function Step({ number, state, title, children }: StepProps): JSX.Element {
  return (
    <li
      className={`mailpoet-premium-step mailpoet-premium-step--${state}`}
      aria-current={state === 'current' ? 'step' : undefined}
    >
      <span className="mailpoet-premium-step__marker" aria-hidden="true">
        {state === 'done' ? <Icon icon={check} size={16} /> : number}
      </span>
      <div className="mailpoet-premium-step__body">
        <p className="mailpoet-premium-step__title">
          <VisuallyHidden render={<span />}>
            {getStepStateLabel(number, state)}
          </VisuallyHidden>
          {title}
        </p>
        {children}
      </div>
    </li>
  );
}

function NewTabLink({
  href,
  children,
}: {
  href: string;
  children?: ReactNode;
}): JSX.Element {
  const copy = getPremiumDownloadCopy();
  return (
    <a href={href} target="_blank" rel="noopener noreferrer">
      {children}
      <VisuallyHidden render={<span />}> {copy.opensInNewTab}</VisuallyHidden>
    </a>
  );
}

function ActivateButton({ href }: { href: string }): JSX.Element {
  const copy = getPremiumDownloadCopy();
  // Only Settings is safe to leave: elsewhere unsaved work would be lost, and Key Activation lives on Settings.
  const sameTab = MailPoet.currentPage === 'mailpoet-settings';
  return (
    <Button
      variant="primary"
      href={href}
      onClick={() => {
        MailPoet.trackEvent(premiumInstallEvents.activateClicked);
      }}
      {...(sameTab ? {} : { target: '_blank', rel: 'noopener noreferrer' })}
    >
      {copy.activate}
      {!sameTab && (
        <VisuallyHidden render={<span />}> {copy.opensInNewTab}</VisuallyHidden>
      )}
    </Button>
  );
}

function HelpFooter(): JSX.Element {
  const copy = getPremiumDownloadCopy();
  return (
    <p className="mailpoet-premium-modal-help">{withSupportLink(copy.help)}</p>
  );
}

type DotcomProps = {
  action: PremiumDotcomAction;
};

export function PremiumDotcomInstall({ action }: DotcomProps): JSX.Element {
  const copy = getPremiumDownloadCopy();
  const [linking, setLinking] = useState(false);
  const [linkFailed, setLinkFailed] = useState(false);
  const checkStatus = usePremiumStatus(action.onStatus);

  const linkOnDotcom = useCallback(async () => {
    setLinking(true);
    setLinkFailed(false);
    try {
      await requestPremiumApi('installPlugin');
      await checkStatus();
    } catch (_) {
      setLinkFailed(true);
    }
    setLinking(false);
  }, [checkStatus]);

  return (
    <div className="mailpoet-premium-download-steps">
      {linkFailed && (
        <p className="mailpoet-premium-modal-error" role="alert">
          {withSupportLink(copy.dotcomError)}
        </p>
      )}
      <div className="mailpoet-premium-modal-footer">
        {action.installed ? (
          <ActivateButton href={action.activationUrl} />
        ) : (
          <Button
            variant="primary"
            isBusy={linking}
            disabled={linking}
            onClick={linkOnDotcom}
          >
            {linkFailed ? copy.retry : copy.installOnDotcom}
          </Button>
        )}
      </div>
      <HelpFooter />
    </div>
  );
}

type Props = {
  action: PremiumDownloadAction;
  onUpdateDone?: () => void;
};

export function PremiumDownloadSteps({
  action,
  onUpdateDone,
}: Props): JSX.Element {
  const copy = getPremiumDownloadCopy();
  const isUpdate = action.variant === 'update';
  const { canDownload } = action;
  const [formState, setFormState] = useState<FormState>(
    canDownload ? { status: 'loading' } : { status: 'failed' },
  );
  const [attempt, setAttempt] = useState(0);
  const [downloaded, setDownloaded] = useState(action.startStep === 3);
  const [status, setStatus] = useState<PremiumPluginStatus | null>(null);
  const onForbiddenRef = useRef(action.onForbidden);
  onForbiddenRef.current = action.onForbidden;
  // At the Activate step the download is only a "download again" link, so losing it must not hide Activate.
  const needsDownload = action.startStep === 1;

  useEffect(() => {
    if (!canDownload) {
      return undefined;
    }
    let cancelled = false;
    setFormState({ status: 'loading' });
    requestPremiumApi<DownloadForm>('getDownloadForm')
      .then((form) => !cancelled && setFormState({ status: 'ready', form }))
      .catch((e) => {
        if (cancelled) {
          return;
        }
        if (isForbidden(e) && needsDownload) {
          onForbiddenRef.current();
          return;
        }
        setFormState({ status: 'failed' });
      });
    return () => {
      cancelled = true;
    };
  }, [attempt, canDownload, needsDownload]);

  usePremiumStatus((newStatus) => {
    setStatus(newStatus);
    // In the update variant the steps themselves show the result, so the modal must not switch away.
    if (!isUpdate) {
      action.onStatus(newStatus);
    }
  });

  const form = formState.status === 'ready' ? formState.form : undefined;
  // A deleted Premium also reports "not out of date", so the update counts only when Premium is there.
  const uploaded = isUpdate
    ? status?.premium_plugin_installed === true &&
      status.premium_plugin_out_of_date === false
    : action.startStep === 3 || !!status?.premium_plugin_installed;
  const step1: StepState = downloaded || uploaded ? 'done' : 'current';
  let step2: StepState = 'todo';
  if (uploaded) {
    step2 = 'done';
  } else if (step1 === 'done') {
    step2 = 'current';
  }
  const step3: StepState = uploaded ? 'current' : 'todo';
  const activationUrl =
    status?.premium_plugin_activation_url ?? action.activationUrl;
  const showReload = isUpdate && uploaded && !!status?.premium_plugin_active;
  const updateDone = isUpdate && uploaded;
  const onUpdateDoneRef = useRef(onUpdateDone);
  onUpdateDoneRef.current = onUpdateDone;
  useEffect(() => {
    if (updateDone) {
      onUpdateDoneRef.current?.();
    }
  }, [updateDone]);

  const uploadLink = (label: string, variant: 'primary' | 'link') =>
    form && (
      <Button
        variant={variant}
        icon={variant === 'primary' ? external : undefined}
        iconPosition="right"
        href={form.upload_url}
        onClick={() => {
          MailPoet.trackEvent(premiumInstallEvents.uploadScreenOpened);
        }}
        target="_blank"
        rel="noopener noreferrer"
      >
        {label}
        <VisuallyHidden render={<span />}> {copy.opensInNewTab}</VisuallyHidden>
      </Button>
    );

  return (
    <div className="mailpoet-premium-download-steps">
      {isUpdate && !updateDone && form && (
        <p className="mailpoet-premium-modal-plugins-link">
          {createInterpolateElement(copy.updateOnPluginsScreen, {
            a: <NewTabLink href={form.plugins_url} />,
          })}
        </p>
      )}
      <ol className="mailpoet-premium-steps">
        <Step number={1} state={step1} title={copy.step1Title}>
          {formState.status === 'failed' && step1 === 'current' && (
            <div className="mailpoet-premium-modal-error" role="alert">
              <p>
                <strong>{copy.downloadFailedTitle}</strong>
              </p>
              <p>{copy.downloadFailedText}</p>
              <div className="mailpoet-premium-modal-error__actions">
                <Button
                  variant="secondary"
                  onClick={() => setAttempt((n) => n + 1)}
                >
                  {copy.retry}
                </Button>
                <Button
                  variant="link"
                  href={premiumSupportUrl}
                  target="_blank"
                  rel="noopener noreferrer"
                >
                  {copy.contactSupport}
                </Button>
              </div>
            </div>
          )}
          {formState.status === 'failed' && step1 === 'done' && (
            <p>{copy.step1Done}</p>
          )}
          {formState.status !== 'failed' && (
            <form
              method="post"
              action={form?.url}
              target="_blank"
              className="mailpoet-premium-download-form"
              onSubmit={(event) => {
                // The modal can sit inside another form (the Send page), which would cancel this submit.
                event.stopPropagation();
                MailPoet.trackEvent(premiumInstallEvents.downloadClicked);
                setDownloaded(true);
              }}
            >
              <input type="hidden" name="api_key" value={form?.api_key ?? ''} />
              {step1 === 'current' ? (
                <>
                  <p>{copy.step1Current}</p>
                  <Button
                    variant="primary"
                    type="submit"
                    isBusy={!form}
                    disabled={!form}
                  >
                    {copy.download}
                  </Button>
                </>
              ) : (
                <p>
                  {copy.step1Done}{' '}
                  {form && (
                    <Button variant="link" type="submit">
                      {copy.downloadAgain}
                    </Button>
                  )}
                </p>
              )}
            </form>
          )}
        </Step>
        <Step number={2} state={step2} title={copy.step2Title}>
          {step2 === 'todo' && <p>{copy.step2NotStarted}</p>}
          {step2 === 'current' && (
            <>
              <p>
                {isUpdate
                  ? createInterpolateElement(copy.step2CurrentUpdate, {
                      strong: <strong />,
                    })
                  : copy.step2Current}
              </p>
              {uploadLink(copy.openUploadScreen, 'primary')}
            </>
          )}
          {step2 === 'done' && (
            <p>
              {copy.step2Done} {uploadLink(copy.openUploadScreenAgain, 'link')}
            </p>
          )}
        </Step>
        <Step
          number={3}
          state={step3}
          title={isUpdate ? copy.step3TitleUpdate : copy.step3Title}
        >
          {step3 === 'todo' && <p>{copy.step3Waiting}</p>}
          {step3 === 'current' && showReload && (
            <>
              <p>{copy.step3UpToDate}</p>
              <Button variant="primary" onClick={reloadPage}>
                {copy.reload}
              </Button>
            </>
          )}
          {step3 === 'current' && !showReload && (
            <>
              <p>{copy.step3Installed}</p>
              <ActivateButton href={activationUrl} />
            </>
          )}
        </Step>
      </ol>
      <HelpFooter />
    </div>
  );
}
