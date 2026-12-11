<?php declare(strict_types = 1);

namespace MailPoet\Newsletter\Sharing;

use MailPoet\Entities\NewsletterEntity;
use MailPoet\Util\pQuery\pQuery;
use MailPoet\WP\Functions as WPFunctions;

class ShareMetadataBuilder {
  private const COPY_BUTTON_ATTRIBUTE = 'data-mailpoet-share-copy';

  /** @var WPFunctions */
  private $wp;

  public function __construct(
    WPFunctions $wp
  ) {
    $this->wp = $wp;
  }

  public function injectMetadata(string $html, NewsletterEntity $newsletter, string $canonicalUrl): string {
    $metadata = $this->buildMetadata($html, $newsletter, $canonicalUrl);
    $position = stripos($html, '</head>');
    if ($position === false) {
      return $metadata . "\n" . $html;
    }

    // Inject before </head> using substr_replace rather than preg_replace so
    // that dollar-digit sequences in the newsletter subject (e.g. "Save $50")
    // are not interpreted as backreferences in the replacement string.
    return substr_replace($html, $metadata . "\n", $position, 0);
  }

  /**
   * Inject the share toolbar right after <body>. Pass $replaceStateUrl when the
   * current URL carries subscriber-specific data (e.g. a tokenised view-in-browser
   * link) — the toolbar's JS will rewrite the address bar to that URL on load so
   * the subscriber's token isn't shared by accident if they copy from the bar
   * or use their browser's share menu.
   */
  public function injectShareToolbar(string $html, NewsletterEntity $newsletter, string $canonicalUrl, string $replaceStateUrl = ''): string {
    return $this->injectAfterBodyOpen($html, $this->buildShareToolbar($html, $newsletter, $canonicalUrl, $replaceStateUrl));
  }

  public function buildMetadata(string $html, NewsletterEntity $newsletter, string $canonicalUrl): string {
    $tags = [
      $this->metaTag('name', 'robots', 'noindex, nofollow'),
    ];

    $title = $newsletter->getCampaignNameOrSubject();
    if ($title === '') {
      return implode("\n", $tags);
    }

    $description = trim($newsletter->getPreheader());
    $image = $this->findFirstContentImage($html);

    $tags[] = $this->metaTag('property', 'og:title', $title);
    $tags[] = $this->metaTag('property', 'og:type', 'website');
    $tags[] = $this->metaTag('property', 'og:url', $canonicalUrl);
    $tags[] = $this->metaTag('name', 'twitter:card', $image ? 'summary_large_image' : 'summary');
    $tags[] = $this->metaTag('name', 'twitter:title', $title);

    if ($description !== '') {
      $tags[] = $this->metaTag('property', 'og:description', $description);
      $tags[] = $this->metaTag('name', 'twitter:description', $description);
    }

    if ($image) {
      $tags[] = $this->metaTag('property', 'og:image', $image['src']);
      $tags[] = $this->metaTag('name', 'twitter:image', $image['src']);
      if ($image['alt'] !== '') {
        $tags[] = $this->metaTag('property', 'og:image:alt', $image['alt']);
      }
    }

    return implode("\n", $tags);
  }

  private function buildShareToolbar(string $html, NewsletterEntity $newsletter, string $canonicalUrl, string $replaceStateUrl): string {
    $title = __('Share this email', 'mailpoet');
    $emailTitle = $newsletter->getCampaignNameOrSubject() ?: __('Email', 'mailpoet');
    // The bar shows the page title, which is the subject as the reader sees it, rather than the stored campaign name.
    $pageTitle = $this->getPageTitle($html);
    if ($pageTitle === '') {
      $pageTitle = $newsletter->getSubject();
    }
    $shareLabel = _x('Share', 'Web Share button label', 'mailpoet');
    /* translators: label of the button that closes the share panel */
    $closeLabel = __('Close', 'mailpoet');
    $encodedUrl = rawurlencode($canonicalUrl);
    $encodedTitle = rawurlencode($emailTitle);

    $hostAttrs = ' data-mailpoet-share-host style="position:sticky;top:0;z-index:100000"';
    if ($replaceStateUrl !== '') {
      $hostAttrs .= ' data-mailpoet-share-replace-state="' . $this->wp->escAttr($replaceStateUrl) . '"';
    }

    $toolbar = $this->buildShareToolbarStyles()
      . '<div class="mailpoet-share-toolbar" role="region" aria-label="' . $this->wp->escAttr($title) . '">'
      . '<div class="mailpoet-share-toolbar__inner">'
      // esc_html() doesn't double-encode, which would turn literal entity text like "&amp;" back into "&".
      . '<span class="mailpoet-share-toolbar__subject">' . htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') . '</span>'
      . '<button type="button" class="mailpoet-share-toolbar__share components-button is-primary" data-mailpoet-web-share="' . $this->wp->escAttr($canonicalUrl) . '" data-mailpoet-web-share-title="' . $this->wp->escAttr($emailTitle) . '">'
      . $this->buildShareToolbarActionContent('share', $shareLabel)
      . '</button>'
      . '</div></div>'
      . '<dialog class="mailpoet-share-dialog" data-mailpoet-share-dialog tabindex="-1" aria-label="' . $this->wp->escAttr($title) . '">'
      . '<div class="mailpoet-share-dialog__inner">'
      . '<div class="mailpoet-share-dialog__header">'
      . '<strong>' . $this->wp->escHtml($title) . '</strong>'
      . '<button type="button" class="mailpoet-share-dialog__close components-button" data-mailpoet-share-close aria-label="' . $this->wp->escAttr($closeLabel) . '">'
      . $this->buildShareToolbarIcon('close')
      . '</button>'
      . '</div>'
      . $this->buildShareToolbarCopyButton($canonicalUrl, __('Copy link', 'mailpoet'))
      . $this->buildShareToolbarLink('facebook', $this->wp->escUrl('https://www.facebook.com/sharer/sharer.php?u=' . $encodedUrl), 'Facebook')
      . $this->buildShareToolbarLink('x', $this->wp->escUrl('https://twitter.com/intent/tweet?url=' . $encodedUrl . '&text=' . $encodedTitle), 'X')
      . $this->buildShareToolbarLink('whatsapp', $this->wp->escUrl('https://api.whatsapp.com/send?text=' . rawurlencode(trim($emailTitle . ' ' . $canonicalUrl))), 'WhatsApp')
      . $this->buildShareToolbarLink('email', $this->wp->escUrl('mailto:?subject=' . $encodedTitle . '&body=' . $encodedUrl), __('Email', 'mailpoet'))
      . '</div></dialog>';

    return '<div' . $hostAttrs . '>' . $toolbar . '</div>' . $this->buildShareToolbarScript();
  }

  private function getPageTitle(string $html): string {
    $start = stripos($html, '<title');
    if ($start === false) {
      return '';
    }
    $contentStart = strpos($html, '>', $start);
    $end = stripos($html, '</title>', $start);
    if ($contentStart === false || $end === false || $end < $contentStart) {
      return '';
    }
    $title = substr($html, $contentStart + 1, $end - $contentStart - 1);
    return trim(html_entity_decode($this->wp->wpStripAllTags($title), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
  }

  private function buildShareToolbarCopyButton(string $canonicalUrl, string $copyLabel): string {
    return '<button type="button" class="mailpoet-share-dialog__option mailpoet-share-dialog__option--copy components-button" ' . self::COPY_BUTTON_ATTRIBUTE . '="' . $this->wp->escAttr($canonicalUrl) . '" data-mailpoet-share-copied-label="' . $this->wp->escAttr(__('Copied', 'mailpoet')) . '">'
      . $this->buildShareToolbarActionContent('copy', $copyLabel)
      . '</button>';
  }

  private function buildShareToolbarLink(string $iconName, string $url, string $label): string {
    return '<a class="mailpoet-share-dialog__option mailpoet-share-dialog__option--' . $this->wp->escAttr($iconName) . ' components-button" href="' . $url . '" target="_blank" rel="noopener noreferrer">'
      . $this->buildShareToolbarActionContent($iconName, $label)
      . '</a>';
  }

  private function buildShareToolbarActionContent(string $iconName, string $label): string {
    return $this->buildShareToolbarIcon($iconName)
      . '<span data-mailpoet-share-label aria-live="polite">' . $this->wp->escHtml($label) . '</span>';
  }

  private function buildShareToolbarIcon(string $iconName): string {
    $icons = [
      'copy' => '<path d="M16 1H4c-1.1 0-2 .9-2 2v12h2V3h12V1Zm3 4H8c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h11c1.1 0 2-.9 2-2V7c0-1.1-.9-2-2-2Zm0 16H8V7h11v14Z" />',
      'share' => '<path d="M18 16.1c-.76 0-1.44.3-1.96.77L8.91 12.7c.05-.23.09-.46.09-.7s-.04-.47-.09-.7l7.05-4.11A2.99 2.99 0 1 0 15 5c0 .24.04.47.09.7L8.04 9.81A3 3 0 1 0 8.04 14.2l7.12 4.18c-.05.2-.07.41-.07.62a2.91 2.91 0 1 0 2.91-2.9Z" />',
      'facebook' => '<path d="M14 8.5V6.75c0-.5.4-.75.85-.75H17V2.5h-3.1C10.83 2.5 9 4.33 9 7.2v1.3H6v3.75h3V22h5v-9.75h3.25l.55-3.75H14Z" />',
      'x' => '<path d="M13.7 10.6 21.4 2h-1.8l-6.7 7.5L7.6 2H1.5l8.1 11.5L1.5 22h1.8l7.1-7.8 5.7 7.8h6.1l-8.5-11.4Zm-2.5 2.8-.8-1.1L3.9 3.4h2.8l5.2 7.2.8 1.1 6.9 9h-2.8l-5.6-7.3Z" />',
      'whatsapp' => '<path d="M12.04 2C6.58 2 2.15 6.43 2.15 11.9c0 1.75.46 3.45 1.33 4.95L2 22l5.29-1.39a9.85 9.85 0 0 0 4.75 1.21h.01c5.46 0 9.9-4.43 9.9-9.89A9.9 9.9 0 0 0 12.04 2Zm5.82 14.2c-.25.7-1.45 1.34-2.02 1.43-.52.08-1.18.12-1.9-.12-.44-.14-1-.33-1.72-.64-3.02-1.3-4.99-4.33-5.14-4.53-.15-.2-1.23-1.64-1.23-3.13 0-1.49.78-2.22 1.06-2.52.28-.3.61-.37.82-.37h.59c.19 0 .44-.07.69.53.25.6.85 2.08.92 2.23.08.15.13.33.03.53-.1.2-.15.33-.3.51-.15.18-.32.4-.45.54-.15.15-.31.31-.13.61.18.3.8 1.31 1.71 2.12 1.18 1.05 2.17 1.37 2.47 1.52.3.15.48.13.66-.08.18-.2.76-.89.97-1.2.2-.3.41-.25.69-.15.28.1 1.78.84 2.08.99.3.15.51.23.58.36.08.13.08.75-.17 1.45Z" />',
      'email' => '<path d="M20 4H4c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V6c0-1.1-.9-2-2-2Zm0 4-8 5-8-5V6l8 5 8-5v2Z" />',
      'close' => '<path d="M19 6.41 17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12 19 6.41Z" />',
    ];
    if (!isset($icons[$iconName])) {
      return '';
    }

    return '<span class="mailpoet-share-toolbar__icon mailpoet-share-toolbar__icon--' . $this->wp->escAttr($iconName) . '" aria-hidden="true">'
      . '<svg viewBox="0 0 24 24" focusable="false">' . $icons[$iconName] . '</svg>'
      . '</span>';
  }

  private function buildShareToolbarStyles(): string {
    $font = 'font-family:system-ui,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;';
    return '<style>'
      . '.mailpoet-share-toolbar{background:#fff;border-bottom:1px solid #dcdcde;color:#1d2327;' . $font . 'width:100%}'
      . '.mailpoet-share-toolbar *,.mailpoet-share-dialog *{box-sizing:border-box}'
      . '.mailpoet-share-toolbar__inner{align-items:center;display:flex;gap:12px;margin:0 auto;max-width:800px;padding:8px 16px;width:100%}'
      . '.mailpoet-share-toolbar__subject{flex:1 1 auto;font-size:14px;font-weight:600;line-height:20px;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}'
      . '.mailpoet-share-toolbar__share{align-items:center;background:#2271b1;border:0;border-radius:2px;color:#fff;cursor:pointer;display:inline-flex;flex:0 0 auto;font:inherit;font-size:13px;font-weight:500;gap:6px;line-height:20px;min-height:36px;padding:6px 14px}'
      . '.mailpoet-share-toolbar__share:hover{background:#135e96}'
      . '.mailpoet-share-toolbar__share:focus-visible,.mailpoet-share-dialog__option:focus-visible,.mailpoet-share-dialog__close:focus-visible{outline:2px solid #2271b1;outline-offset:2px}'
      . '.mailpoet-share-dialog{background:#fff;border:0;color:#1d2327;' . $font . 'height:100%;left:0;margin:0;max-height:none;max-width:none;overflow-y:auto;padding:0;position:fixed;top:0;width:100%}'
      // Browsers without <dialog> support have no rule that hides a closed dialog.
      . '.mailpoet-share-dialog:not([open]){display:none}'
      . '.mailpoet-share-dialog:focus{outline:none}'
      . '.mailpoet-share-dialog__inner{display:flex;flex-direction:column;gap:8px;margin:0 auto;max-width:480px;padding:16px}'
      . '.mailpoet-share-dialog__header{align-items:center;display:flex;justify-content:space-between;margin-bottom:8px}'
      . '.mailpoet-share-dialog__header strong{font-size:20px;font-weight:600;line-height:1.3}'
      . '.mailpoet-share-dialog__close{align-items:center;background:none;border:0;color:#1d2327;cursor:pointer;display:inline-flex;height:40px;justify-content:center;padding:0;width:40px}'
      . '.mailpoet-share-dialog__option{align-items:center;background:#fff;border:1px solid #dcdcde;border-radius:2px;color:#1d2327;cursor:pointer;display:flex;font:inherit;font-size:15px;gap:12px;line-height:20px;min-height:48px;padding:8px 16px;text-align:left;text-decoration:none;width:100%}'
      . '.mailpoet-share-dialog__option:hover{border-color:#2271b1}'
      . '.mailpoet-share-dialog__option--facebook .mailpoet-share-toolbar__icon{color:#1877f2}'
      . '.mailpoet-share-dialog__option--whatsapp .mailpoet-share-toolbar__icon{color:#25d366}'
      . '.mailpoet-share-toolbar__icon{display:inline-flex;height:20px;width:20px}'
      . '.mailpoet-share-toolbar__icon svg{display:block;fill:currentColor;height:20px;width:20px}'
      . '@media print{.mailpoet-share-toolbar{display:none}}'
      . '</style>';
  }

  private function buildShareToolbarScript(): string {
    return '<script>'
      . '(function(){'
      . 'var hosts=document.querySelectorAll("[data-mailpoet-share-host]");'
      // Replace state once if any host asks us to scrub a tokenised URL from the address bar.
      . 'for(var r=0;r<hosts.length;r++){var replace=hosts[r].getAttribute("data-mailpoet-share-replace-state");if(replace&&window.history&&typeof window.history.replaceState==="function"){try{window.history.replaceState(null,document.title,replace);}catch(error){}break;}}'
      // The fallback field goes next to the button: while the modal share dialog is open, the rest of the page is inert and can't be selected.
      . 'function copyUrl(url,button){'
      . 'if(navigator.clipboard&&window.isSecureContext){return navigator.clipboard.writeText(url);}'
      . 'var input=document.createElement("textarea");'
      . 'input.value=url;input.setAttribute("readonly","");input.style.position="fixed";input.style.left="-9999px";button.parentNode.appendChild(input);input.select();'
      . 'var copied=false;try{copied=document.execCommand("copy");}catch(error){}'
      . 'button.parentNode.removeChild(input);button.focus();return copied?Promise.resolve():Promise.reject();'
      . '}'
      . 'var copyButtons=document.querySelectorAll("[' . self::COPY_BUTTON_ATTRIBUTE . ']");'
      . 'for(var i=0;i<copyButtons.length;i++){if(copyButtons[i].dataset.mailpoetShareBound){continue;}copyButtons[i].dataset.mailpoetShareBound="1";copyButtons[i].addEventListener("click",function(){var button=this;var labelElement=button.querySelector("[data-mailpoet-share-label]");var label=labelElement?labelElement.textContent:button.textContent;copyUrl(button.getAttribute("' . self::COPY_BUTTON_ATTRIBUTE . '"),button).then(function(){var copiedLabel=button.getAttribute("data-mailpoet-share-copied-label")||label;if(labelElement){labelElement.textContent=copiedLabel;}else{button.textContent=copiedLabel;}window.setTimeout(function(){if(labelElement){labelElement.textContent=label;}else{button.textContent=label;}},2000);}).catch(function(){});});}'
      // Focus the panel itself rather than its first button, so touch browsers don't draw a focus ring on Close.
      . 'function openDialog(dialog){if(!dialog||dialog.open){return;}if(typeof dialog.showModal==="function"){dialog.showModal();}else{dialog.setAttribute("open","");}dialog.focus();}'
      . 'function closeDialog(dialog){if(typeof dialog.close==="function"){dialog.close();}else{dialog.removeAttribute("open");}}'
      // Share opens the device's own share sheet; the dialog is the fallback where there is none or it fails.
      // AbortError means the reader cancelled, InvalidStateError that a share sheet is already open (a second tap).
      . 'function bindHost(host){'
      . 'var shareButton=host.querySelector("[data-mailpoet-web-share]");var dialog=host.querySelector("[data-mailpoet-share-dialog]");var closeButton=host.querySelector("[data-mailpoet-share-close]");'
      . 'if(!shareButton||shareButton.dataset.mailpoetShareBound){return;}shareButton.dataset.mailpoetShareBound="1";'
      . 'shareButton.addEventListener("click",function(){if(!navigator.share){openDialog(dialog);return;}navigator.share({title:shareButton.getAttribute("data-mailpoet-web-share-title"),url:shareButton.getAttribute("data-mailpoet-web-share")}).catch(function(error){if(!error||(error.name!=="AbortError"&&error.name!=="InvalidStateError")){openDialog(dialog);}});});'
      . 'if(closeButton&&dialog){closeButton.addEventListener("click",function(){closeDialog(dialog);});}'
      // Without showModal() the browser doesn't close the panel on Escape, and focus can leave it, so listen on the whole page.
      . 'if(dialog){document.addEventListener("keydown",function(event){if(event.key==="Escape"&&dialog.hasAttribute("open")&&typeof dialog.showModal!=="function"){closeDialog(dialog);shareButton.focus();}});}'
      . '}'
      . 'for(var j=0;j<hosts.length;j++){bindHost(hosts[j]);}'
      // Promote each host into its own shadow root so email styles can\'t leak in or out.
      // Handlers were bound above on the original nodes; moving them into the shadow root preserves listeners.
      . 'for(var k=0;k<hosts.length;k++){var host=hosts[k];if(host.shadowRoot||typeof host.attachShadow!=="function"){continue;}try{var shadow=host.attachShadow({mode:"open"});while(host.firstChild){shadow.appendChild(host.firstChild);}}catch(error){}}'
      // Measured after the shadow-root move, so email styles can't change the height. The bar stays at the top, so keep in-email jump links from landing under it.
      . 'if(hosts.length){document.documentElement.style.scrollPaddingTop=hosts[0].offsetHeight+"px";}'
      . '})();'
      . '</script>';
  }

  private function injectAfterBodyOpen(string $html, string $markup): string {
    $bodyPosition = stripos($html, '<body');
    if ($bodyPosition === false) {
      return $markup . $html;
    }

    $bodyOpeningTagEnd = strpos($html, '>', $bodyPosition);
    if ($bodyOpeningTagEnd === false) {
      return $markup . $html;
    }

    return substr($html, 0, $bodyOpeningTagEnd + 1) . $markup . substr($html, $bodyOpeningTagEnd + 1);
  }

  /**
   * @return array{src: string, alt: string}|null
   */
  private function findFirstContentImage(string $html): ?array {
    $dom = pQuery::parseStr($html);
    foreach ($dom->query('img') as $image) {
      $src = trim((string)$image->src);
      if (!$this->isUsableImage($src, $image)) {
        continue;
      }
      return [
        'src' => $src,
        'alt' => trim((string)$image->alt),
      ];
    }
    return null;
  }

  private function isUsableImage(string $src, $image): bool {
    if ($src === '' || !preg_match('/^https?:\/\//i', $src)) {
      return false;
    }

    $haystack = strtolower($src . ' ' . (string)$image->alt);
    foreach (['fake-logo', 'your-logo-placeholder', 'social-icons', 'mailpoet-logo', 'powered-by-mailpoet'] as $needle) {
      if (strpos($haystack, $needle) !== false) {
        return false;
      }
    }

    $width = isset($image->width) ? (int)$image->width : 0;
    $height = isset($image->height) ? (int)$image->height : 0;
    if (($width > 0 && $width < 64) || ($height > 0 && $height < 64)) {
      return false;
    }

    return true;
  }

  private function metaTag(string $attribute, string $name, string $content): string {
    return sprintf(
      '<meta %s="%s" content="%s" />',
      $attribute,
      $this->wp->escAttr($name),
      $this->wp->escAttr($content)
    );
  }
}
