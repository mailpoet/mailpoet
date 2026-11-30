import { __ } from '@wordpress/i18n';

// Draft copy from STOMAIL-8841. Design will refine it, so it all lives here.
export const getPremiumDownloadCopy = () => ({
  title: __('Get MailPoet Premium', 'mailpoet'),
  body: __(
    'Your plan includes MailPoet Premium. Download it, then upload it under Plugins → Add New → Upload Plugin.',
    'mailpoet',
  ),
  download: __('Download MailPoet Premium', 'mailpoet'),
  openUploadScreen: __('Open the upload screen', 'mailpoet'),
  replaceNote: __(
    'Already have an older MailPoet Premium? Upload the new file and choose “Replace current with uploaded”.',
    'mailpoet',
  ),
  comeBack: __(
    'When the upload is done, come back here to activate it.',
    'mailpoet',
  ),
  fallback: __(
    'Download didn’t start? <a>Get MailPoet Premium from your MailPoet account</a>.',
    'mailpoet',
  ),
  formError: __(
    'The download couldn’t be prepared. Please try again, or get MailPoet Premium from your MailPoet account.',
    'mailpoet',
  ),
  installOnDotcom: __('Add MailPoet Premium', 'mailpoet'),
  installed: __('MailPoet Premium is installed.', 'mailpoet'),
  activate: __('Activate', 'mailpoet'),
});

export const premiumAccountUrl = 'https://account.mailpoet.com/';
