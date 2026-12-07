import { createRoot } from 'react-dom/client';
import { PremiumModal } from './index';

const noticeButtonSelector = '.mailpoet-premium-notice-open-modal';

function openPremiumModal(doc: Document): void {
  const container = doc.createElement('div');
  doc.body.appendChild(container);
  const root = createRoot(container);
  const close = () => {
    root.unmount();
    container.remove();
  };
  root.render(<PremiumModal onRequestClose={close}>{null}</PremiumModal>);
}

export function listenForPremiumNoticeButtons(doc: Document): void {
  doc.addEventListener('click', (event) => {
    const target = event.target as Element | null;
    if (!target?.closest?.(noticeButtonSelector)) {
      return;
    }
    event.preventDefault();
    openPremiumModal(doc);
  });
}
