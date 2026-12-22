// The widget has no option for the button position, so the rule goes into its
// shadow root. The values are in _chat-widget.scss.
const buttonStyles = `
  #chat-widget:not(.open) #chat-icon {
    position: var(--mailpoet-chat-button-position);
    top: var(--mailpoet-chat-button-top);
    bottom: var(--mailpoet-chat-button-bottom);
  }
`;

let slide: Animation | undefined;

const slideButton = (root: ShadowRoot, move: () => void) => {
  const button = root.querySelector('#chat-widget:not(.open) #chat-icon');
  if (
    !button ||
    window.matchMedia('(prefers-reduced-motion: reduce)').matches
  ) {
    move();
    return;
  }
  const from = button.getBoundingClientRect().top;
  slide?.cancel();
  move();
  const distance = from - button.getBoundingClientRect().top;
  slide = button.animate(
    { transform: [`translateY(${distance}px)`, 'none'] },
    { duration: 150, easing: 'ease-out' },
  );
};

const initChatButton = () => {
  const widget = document.querySelector('chat-widget');
  const content = document.getElementById('wpbody-content');
  if (!widget?.shadowRoot?.adoptedStyleSheets || !content) {
    return;
  }

  const sheet = new CSSStyleSheet();
  sheet.replaceSync(buttonStyles);
  widget.shadowRoot.adoptedStyleSheets = [
    ...widget.shadowRoot.adoptedStyleSheets,
    sheet,
  ];

  let wasStuck: boolean | null = null;

  // With the bottom edge moved up by 1px, a stuck footer is never fully visible.
  const stuckObserver = new IntersectionObserver(
    (entries) => {
      const isStuck = entries[entries.length - 1].intersectionRatio < 1;
      const move = () => {
        widget.classList.toggle('mailpoet-chat-above-footer', isStuck);
        widget.classList.toggle('mailpoet-chat-below-listing', !isStuck);
      };
      // Animate only moves caused by scrolling, not by the listing loading.
      if (wasStuck !== null && wasStuck !== isStuck && window.scrollY > 0) {
        slideButton(widget.shadowRoot, move);
      } else {
        move();
      }
      wasStuck = isStuck;
    },
    { rootMargin: '0px 100% -1px 100%', threshold: 1 },
  );

  // Listings render their footer after page load and can replace it later.
  let footer: Element | null = null;
  const observeFooter = () => {
    const current = document.querySelector('.dataviews-footer');
    if (current === footer) {
      return;
    }
    footer = current;
    stuckObserver.disconnect();
    if (footer) {
      stuckObserver.observe(footer);
    } else {
      widget.classList.remove(
        'mailpoet-chat-above-footer',
        'mailpoet-chat-below-listing',
      );
    }
  };
  new MutationObserver(observeFooter).observe(content, {
    childList: true,
    subtree: true,
  });
  observeFooter();
};

document.addEventListener('DOMContentLoaded', initChatButton);
