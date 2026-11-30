import { useState, useContext, useEffect } from 'react';
import { MailPoet } from 'mailpoet';
import { Button } from 'common/button/button';
import { useAction, useSelector } from 'settings/store/hooks';
import { GlobalContext } from 'context';
import ReactStringReplace from 'react-string-replace';

const showReEngagementNotice = (action, showError, showSuccess) => {
  if (action === 'deactivate') {
    showError(<p>{MailPoet.I18n.t('re-engagementDisabledNotice')}</p>, {
      scroll: true,
    });
    return;
  }
  if (action === 'reactivate') {
    const reEngagementReactivatedNotice = ReactStringReplace(
      MailPoet.I18n.t('re-engagementReactivatedNotice'),
      /\[link\](.*?)\[\/link\]/g,
      (match) => (
        <a
          key="reEngagementEmailsTabLink"
          href="?page=mailpoet-newsletters#/re_engagement"
          rel="noopener noreferrer"
        >
          {match}
        </a>
      ),
    );
    showSuccess(<p>{reEngagementReactivatedNotice}</p>, { scroll: true });
  }
};

type Props = {
  // The one-page settings header offers Save only once something changed.
  onlyWithChanges?: boolean;
  label?: string;
};

export function SaveButton({ onlyWithChanges = false, label }: Props) {
  const [clicked, setClicked] = useState(false);
  const isSaving = useSelector('isSaving');
  const hasUnsavedChanges = useSelector('hasUnsavedChanges');
  const hasError = useSelector('hasErrorFlag');
  const error = useSelector('getSavingError');
  const hasReEngagementNotice = useSelector('hasReEngagementNotice');
  const reEngagementAction = useSelector('getReEngagementAction');
  const save = useAction('saveSettings');
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const { notices } = useContext<any>(GlobalContext);
  const showError = notices.error;
  const showSuccess = notices.success;
  useEffect(() => {
    if (clicked && !isSaving) {
      if (error)
        showError(
          error.map((err) => <p>{err}</p>),
          { scroll: true },
        );
      else {
        showSuccess(<p>{MailPoet.I18n.t('settingsSaved')}</p>, {
          scroll: true,
        });
        if (hasReEngagementNotice) {
          showReEngagementNotice(reEngagementAction, showError, showSuccess);
        }
      }
      // The page has a Save button in the header and one at the bottom; reset
      // so this button doesn't repeat the notice when the other one saves.
      setClicked(false);
    }
  }, [
    clicked,
    error,
    isSaving,
    showError,
    showSuccess,
    hasReEngagementNotice,
    reEngagementAction,
  ]);
  const onClick = () => {
    setClicked(true);
    void save();
  };
  return (
    <div className="mailpoet-settings-save">
      <Button
        type="button"
        automationId="settings-submit-button"
        isDisabled={
          isSaving || hasError || (onlyWithChanges && !hasUnsavedChanges)
        }
        onClick={onClick}
      >
        {label ?? MailPoet.I18n.t('saveSettings')}
      </Button>
    </div>
  );
}
