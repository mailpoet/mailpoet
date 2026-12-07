<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\Config;

use MailPoet\WP\Functions as WPFunctions;

class PluginActivatedHook {
  private $deferredAdminNotices;

  /** @var WPFunctions */
  private $wp;

  public function __construct(
    DeferredAdminNotices $deferredAdminNotices,
    ?WPFunctions $wp = null
  ) {
    $this->deferredAdminNotices = $deferredAdminNotices;
    $this->wp = $wp ?? WPFunctions::get();
  }

  public function action($plugin, $networkWide) {
    if ($plugin === $this->wp->pluginBasename(Env::$file) && $networkWide) {
      $this->deferredAdminNotices->addNetworkAdminNotice(__("We noticed that you're using an unsupported environment. While MailPoet might work within a MultiSite environment, we don’t support it.", 'mailpoet'));
    }
    if ($plugin === Installer::PREMIUM_PLUGIN_PATH && !$networkWide && $this->isReturnToMailPoetRequest()) {
      // Core still updates `recently_activated` after this hook, so swap its redirect instead of exiting here.
      $this->wp->addFilter('wp_redirect', [$this, 'redirectToPremiumKeyActivation']);
    }
  }

  /**
   * @param mixed $location
   * @return mixed
   */
  public function redirectToPremiumKeyActivation($location) {
    if (!is_string($location) || strpos($location, $this->wp->adminUrl('plugins.php?activate=true')) !== 0) {
      return $location;
    }
    return $this->wp->adminUrl(Installer::PREMIUM_ACTIVATED_PATH);
  }

  /**
   * Hooked to `install_plugin_complete_actions`, shown after a plugin upload on WordPress's own screen.
   *
   * @param mixed $actions
   * @param mixed $api
   * @param mixed $pluginFile
   * @return mixed
   */
  public function filterInstallCompleteActions($actions, $api, $pluginFile) {
    if (!is_array($actions) || $pluginFile !== Installer::PREMIUM_PLUGIN_PATH) {
      return $actions;
    }
    if (isset($actions['activate_plugin']) && is_string($actions['activate_plugin'])) {
      $actions['activate_plugin'] = $this->addReturnMarkerToLink($actions['activate_plugin']);
    }
    if ($this->wp->isPluginActive(Installer::PREMIUM_PLUGIN_PATH)) {
      $actions['go_back_to_mailpoet'] = sprintf(
        '<a href="%s" target="_parent">%s</a>',
        $this->wp->escUrl($this->wp->adminUrl(Installer::PREMIUM_KEY_ACTIVATION_PATH)),
        $this->wp->escHtml(__('Go back to MailPoet', 'mailpoet'))
      );
    }
    return $actions;
  }

  private function addReturnMarkerToLink(string $link): string {
    $hrefStart = strpos($link, 'href="');
    if ($hrefStart === false) {
      return $link;
    }
    $hrefStart += strlen('href="');
    $hrefEnd = strpos($link, '"', $hrefStart);
    if ($hrefEnd === false) {
      return $link;
    }
    $href = html_entity_decode(substr($link, $hrefStart, $hrefEnd - $hrefStart), ENT_QUOTES);
    $newHref = $this->wp->escUrl($this->wp->addQueryArg(Installer::PREMIUM_RETURN_QUERY_ARG, '1', $href));
    return substr_replace($link, $newHref, $hrefStart, $hrefEnd - $hrefStart);
  }

  private function isReturnToMailPoetRequest(): bool {
    return isset($_GET[Installer::PREMIUM_RETURN_QUERY_ARG])
      && $_GET[Installer::PREMIUM_RETURN_QUERY_ARG] === '1'
      && !isset($_GET['activate-multi'])
      && !(defined('WP_CLI') && WP_CLI)
      && !(defined('REST_REQUEST') && REST_REQUEST)
      && !$this->wp->wpDoingAjax();
  }
}
