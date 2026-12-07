import { __, sprintf } from '@wordpress/i18n';

export const majorMinor = (version: string | null | undefined): string =>
  (version ?? '').split('.').slice(0, 2).join('.');

export const getPremiumDownloadCopy = () => ({
  installTitle: __('Install MailPoet Premium', 'mailpoet'),
  installIntro: __(
    'Your plan includes MailPoet Premium. Install it in three steps.',
    'mailpoet',
  ),
  updateTitle: __('Update MailPoet Premium', 'mailpoet'),
  step1Title: __('Download MailPoet Premium', 'mailpoet'),
  step1Current: __(
    'Saves mailpoet-premium.zip to your computer, in the version that matches your MailPoet.',
    'mailpoet',
  ),
  download: __('Download MailPoet Premium', 'mailpoet'),
  step1Done: __('Look for mailpoet-premium.zip in your downloads.', 'mailpoet'),
  downloadAgain: __('Download again', 'mailpoet'),
  downloadFailedTitle: __('The download couldn’t start.', 'mailpoet'),
  downloadFailedText: __(
    'Try again in a moment. If it keeps failing, contact support.',
    'mailpoet',
  ),
  retry: __('Try again', 'mailpoet'),
  contactSupport: __('Contact support', 'mailpoet'),
  step2Title:
    // translators: "it" is the MailPoet Premium zip file downloaded in step 1.
    __('Upload it to WordPress', 'mailpoet'),
  step2NotStarted:
    // translators: "Upload Plugin" is the WordPress screen at Plugins > Add Plugin > Upload Plugin.
    __('Upload the zip on the WordPress Upload Plugin screen.', 'mailpoet'),
  step2Current:
    // translators: "Install Now" is the WordPress button that installs the uploaded plugin.
    __(
      'On the upload screen, choose the zip and click Install Now.',
      'mailpoet',
    ),
  step2CurrentUpdate:
    // translators: "Install Now" and "Replace current with uploaded" are WordPress button labels. Keep the <strong> tags.
    __(
      'On the upload screen, choose the zip and click Install Now. When WordPress asks, choose <strong>Replace current with uploaded</strong>.',
      'mailpoet',
    ),
  updateOnPluginsScreen:
    // translators: "Plugins screen" is WordPress's list of installed plugins. Keep the <a> tags, they link to it.
    __('You can also update it on the <a>Plugins screen</a>.', 'mailpoet'),
  openUploadScreen: __('Open the upload screen', 'mailpoet'),
  opensInNewTab: __('(opens in a new tab)', 'mailpoet'),
  step2Done:
    // translators: "Install Now" is the WordPress button that installs the uploaded plugin.
    __('Choose the zip, then click Install Now.', 'mailpoet'),
  openUploadScreenAgain:
    // translators: Link to the WordPress Upload Plugin screen, which the merchant already opened once.
    __('Open the upload screen again', 'mailpoet'),
  step3Title:
    // translators: "here" is the MailPoet tab the merchant started from.
    __('Activate it here', 'mailpoet'),
  step3TitleUpdate:
    // translators: "here" is the MailPoet tab the merchant started from.
    __('Come back here', 'mailpoet'),
  step3Waiting:
    // translators: "this tab" is the MailPoet tab the merchant started from, not the upload tab.
    __('Come back to this tab when the upload is done.', 'mailpoet'),
  step3Installed: __(
    'MailPoet Premium is installed. Activate it to turn on your Premium features.',
    'mailpoet',
  ),
  activate: __('Activate MailPoet Premium', 'mailpoet'),
  step3UpToDate: __(
    'MailPoet Premium is up to date. Reload this page to turn its features back on.',
    'mailpoet',
  ),
  reload: __('Reload the page', 'mailpoet'),
  help:
    // translators: Footer of the install steps. Keep the <a> tags, they link to MailPoet support.
    __('Need help? <a>Contact support</a>.', 'mailpoet'),
  dotcomBody: __(
    'Your plan includes MailPoet Premium. Add it to your site with one click.',
    'mailpoet',
  ),
  dotcomError:
    // translators: Keep the <a> tags, they link to MailPoet support.
    __(
      'MailPoet Premium couldn’t be added. Please try again, or <a>contact MailPoet support</a>.',
      'mailpoet',
    ),
  installOnDotcom: __('Add MailPoet Premium', 'mailpoet'),
});

export const getPremiumUpdateIntro = (
  premiumVersion: string | null | undefined,
  freeVersion: string | null | undefined,
): string =>
  sprintf(
    // translators: %1$s is the installed MailPoet Premium version, %2$s is the MailPoet version, both like 5.47.
    __(
      'Your MailPoet Premium (%1$s) is older than MailPoet (%2$s), so its features are paused. Install the matching version in three steps.',
      'mailpoet',
    ),
    majorMinor(premiumVersion),
    majorMinor(freeVersion),
  );

type AskWho = 'admin' | 'host';
type AskReason = 'install' | 'update' | 'activate';

const getAdminAskInfo = (reason: AskReason): string => {
  if (reason === 'activate') {
    return __(
      'MailPoet Premium is installed, but your WordPress account can’t activate plugins. Ask a site administrator to activate it.',
      'mailpoet',
    );
  }
  if (reason === 'update') {
    return __(
      'Your plan includes MailPoet Premium, but it needs an update and your WordPress account can’t install plugins. Ask a site administrator to update it.',
      'mailpoet',
    );
  }
  return __(
    'Your plan includes MailPoet Premium, but your WordPress account can’t install plugins. Ask a site administrator to install and activate it.',
    'mailpoet',
  );
};

export const getAskIntroCopy = (who: AskWho, reason: AskReason) => {
  if (who === 'admin') {
    return {
      title: __('Ask your site admin', 'mailpoet'),
      info: getAdminAskInfo(reason),
    };
  }
  return {
    title: __('Ask your developer or host', 'mailpoet'),
    info:
      reason === 'update'
        ? __(
            'Your plan includes MailPoet Premium, but it needs an update and this site doesn’t allow plugin uploads in WordPress. Ask whoever manages your site’s code, usually your developer or host, to update it.',
            'mailpoet',
          )
        : __(
            'Your plan includes MailPoet Premium, but this site doesn’t allow plugin uploads in WordPress. Ask whoever manages your site’s code, usually your developer or host, to add and activate it.',
            'mailpoet',
          ),
  };
};

const getAskMessage = (
  who: AskWho,
  reason: AskReason,
  freeVersion: string | null | undefined,
): string => {
  const version = majorMinor(freeVersion);
  if (who === 'admin' && reason === 'activate') {
    return __(
      'Our MailPoet plan includes MailPoet Premium. It’s installed, but I can’t activate plugins. Could you activate MailPoet Premium on the Plugins screen?',
      'mailpoet',
    );
  }
  if (who === 'admin' && reason === 'update') {
    return sprintf(
      // translators: %s is the MailPoet version, like 5.47.
      __(
        'Our MailPoet plan includes MailPoet Premium, but our version is out of date and I can’t install plugins. Could you update MailPoet Premium to version %s? Open MailPoet in WordPress and follow the steps to update MailPoet Premium.',
        'mailpoet',
      ),
      version,
    );
  }
  if (who === 'admin') {
    return __(
      'Our MailPoet plan includes MailPoet Premium, but I can’t install plugins. Could you install and activate it? Open MailPoet in WordPress and follow the steps to install MailPoet Premium.',
      'mailpoet',
    );
  }
  if (reason === 'update') {
    return sprintf(
      // translators: %s is the MailPoet version, like 5.47.
      __(
        'Our MailPoet plan includes MailPoet Premium, but our version is out of date and our site doesn’t allow plugin uploads in WordPress. Could you update MailPoet Premium to version %s to match our MailPoet? You can download it from our MailPoet account, or ask MailPoet support for the file.',
        'mailpoet',
      ),
      version,
    );
  }
  return sprintf(
    // translators: %s is the MailPoet version, like 5.47.
    __(
      'Our MailPoet plan includes MailPoet Premium, but our site doesn’t allow plugin uploads in WordPress. Could you add MailPoet Premium to the site’s plugins and activate it? It needs to be version %s to match our MailPoet. You can download it from our MailPoet account, or ask MailPoet support for the file.',
      'mailpoet',
    ),
    version,
  );
};

export const getAskCopy = (
  who: AskWho,
  freeVersion: string | null | undefined,
  reason: AskReason = 'install',
) => ({
  help: __('You can edit it before copying.', 'mailpoet'),
  close: __('Close', 'mailpoet'),
  copy: __('Copy message', 'mailpoet'),
  copied: __('Copied', 'mailpoet'),
  label:
    who === 'admin'
      ? __('Message for your site administrator', 'mailpoet')
      : __('Message for your developer or host', 'mailpoet'),
  message: getAskMessage(who, reason, freeVersion),
});

export const getStepStateLabel = (
  step: number,
  state: 'current' | 'done' | 'todo',
): string => {
  if (state === 'current') {
    return sprintf(
      // translators: %d is the step number, 1 to 3.
      __('Step %d, current step', 'mailpoet'),
      step,
    );
  }
  if (state === 'done') {
    return sprintf(
      // translators: %d is the step number, 1 to 3.
      __('Step %d, done', 'mailpoet'),
      step,
    );
  }
  return sprintf(
    // translators: %d is the step number, 1 to 3.
    __('Step %d, not started', 'mailpoet'),
    step,
  );
};

export const premiumSupportUrl = 'https://www.mailpoet.com/support/';
