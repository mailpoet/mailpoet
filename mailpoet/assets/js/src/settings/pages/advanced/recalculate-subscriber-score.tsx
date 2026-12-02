import { useContext } from 'react';
import { __ } from '@wordpress/i18n';

import { Button } from 'common/button/button';
import { t } from 'common/functions';
import { GlobalContext } from 'context';
import { useAction } from 'settings/store/hooks';
import type { SaveResult } from 'settings/store/types';
import { Label, Inputs } from 'settings/components';

export function RecalculateSubscriberScore(): JSX.Element {
  const recalculateSubscribersScore = useAction('recalculateSubscribersScore');
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const { notices } = useContext<any>(GlobalContext);
  const onClick = async (): Promise<void> => {
    // It returns a result only on a failure.
    const result =
      (await recalculateSubscribersScore()) as unknown as SaveResult | null;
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
    notices.info(<p>{t('recalculateSubscribersScoreNotice')}</p>, {
      scroll: true,
    });
  };
  return (
    <>
      <Label
        title={t('recalculateSubscribersScoreTitle')}
        description={t('recalculateSubscribersScoreDescription')}
        htmlFor=""
      />
      <Inputs>
        <Button
          type="button"
          onClick={onClick}
          variant="secondary"
          dimension="small"
        >
          {t('recalculateSubscribersScoreNow')}
        </Button>
      </Inputs>
    </>
  );
}
