import 'parsley-config'; // must precede 'parsleyjs' — it sets options the library reads as it loads
import 'parsleyjs';
import { createRoot } from 'react-dom/client';
import { GlobalContext, useGlobalContextValue } from 'context';
import { trackPremiumActivatedFromUrl } from 'common/premium-modal/track-activation';
import { initStore } from './store';
import { Settings } from './settings';
import { registerTranslations, restoreStrippedLocationHash } from '../common';

function Entry() {
  return (
    <GlobalContext.Provider value={useGlobalContextValue(window)}>
      <Settings />
    </GlobalContext.Provider>
  );
}

const container = document.getElementById('settings_container');
if (container) {
  restoreStrippedLocationHash();
  trackPremiumActivatedFromUrl(window);
  registerTranslations();
  initStore();
  const root = createRoot(container);
  root.render(<Entry />);
}
