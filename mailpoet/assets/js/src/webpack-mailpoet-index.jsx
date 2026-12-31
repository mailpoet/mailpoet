// Initialize Editor dependencies that have side effect (meaning they
// not only define module but also modify/register something on load).

// This is to avoid undefined import order & messy WebPack config.
// Code can be gradually refactored to avoid side effects completely.

import 'sync-translations'; // side effect - passes translations to our bundled i18n; must come first
import 'parsley-config'; // side effect - sets Parsley options; must precede 'parsleyjs'
import 'mailpoet'; // side effect - assigns MailPoet to window
import 'common/error-boundary/keep-mailpoet-script-errors'; // side effect - adds a window error listener
import 'chat-button'; // side effect - keeps the chat button clear of listing footers
import 'dismissible-notice.jsx'; // side effect - adds jQuery event
import 'jquery.serialize-object'; // side effect - extends jQuery
import 'parsleyjs'; // side effect - extends jQuery
import 'parsley-validators.jsx';
