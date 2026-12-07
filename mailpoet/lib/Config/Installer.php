<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\Config;

use MailPoet\Services\Bridge;
use MailPoet\Services\Release\API;
use MailPoet\Settings\SettingsController;
use MailPoet\Util\License\License;
use MailPoet\WP\Functions as WPFunctions;

class Installer {
  const PREMIUM_PLUGIN_SLUG = 'mailpoet-premium';
  const PREMIUM_PLUGIN_PATH = 'mailpoet-premium/mailpoet-premium.php';
  const PREMIUM_RETURN_QUERY_ARG = 'mailpoet_premium_return';
  const PREMIUM_KEY_ACTIVATION_PATH = 'admin.php?page=mailpoet-settings#/premium';
  const PREMIUM_ACTIVATED_QUERY_ARG = 'mailpoet_premium_activated';
  const PREMIUM_ACTIVATED_PATH = 'admin.php?page=mailpoet-settings&' . self::PREMIUM_ACTIVATED_QUERY_ARG . '=1#/premium';

  private $slug;

  /** @var SettingsController */
  private $settings;

  public function __construct(
    $slug
  ) {
    $this->slug = $slug;
    $this->settings = SettingsController::getInstance();
  }

  public function init() {
    WPFunctions::get()->addFilter('plugins_api', [$this, 'getPluginInformation'], 10, 3);
    WPFunctions::get()->addFilter('http_request_args', [$this, 'authenticateReleaseRequests'], 10, 2);
  }

  /**
   * Hooked to `http_request_args`, which any code can apply with any values.
   *
   * @param mixed $args
   * @param mixed $url
   * @return mixed
   */
  public function authenticateReleaseRequests($args, $url) {
    if (!is_array($args) || !is_string($url) || strpos($url, 'https://release.mailpoet.com/') !== 0) {
      return $args;
    }
    $args['method'] = 'POST';
    $args['redirection'] = 0;
    $args['body'] = array_merge((array)($args['body'] ?? []), ['api_key' => $this->getPremiumKey()]);
    return $args;
  }

  public function buildDownloadUrl(): string {
    return self::buildDownloadUrlForVersion(self::getFreeMinorVersionZero());
  }

  public static function buildDownloadUrlForVersion(string $version): string {
    return sprintf(
      'https://release.mailpoet.com/downloads/mailpoet-premium/%s/mailpoet-premium.zip',
      rawurlencode($version)
    );
  }

  public static function getMinorVersionZero(string $version): string {
    $parts = explode('.', $version);
    $major = $parts[0];
    $minor = $parts[1] ?? '0';
    return $major . '.' . $minor . '.0';
  }

  public function getPremiumKey(): string {
    return (string)$this->settings->get(Bridge::PREMIUM_KEY_SETTING_NAME);
  }

  public function generatePluginActivationUrl(string $plugin): string {
    $args = [
      'action=activate',
      'plugin=' . urlencode($plugin),
      '_wpnonce=' . WPFunctions::get()->wpCreateNonce('activate-plugin_' . $plugin),
    ];
    if ($plugin === self::PREMIUM_PLUGIN_PATH) {
      $args[] = self::PREMIUM_RETURN_QUERY_ARG . '=1';
    }
    return WPFunctions::get()->adminUrl('plugins.php?' . implode('&', $args));
  }

  public function getPluginInformation($data, $action = '', $args = null) {
    if (
      $action === 'plugin_information'
      && isset($args->slug)
      && $args->slug === $this->slug
    ) {
      $data = $this->retrievePluginInformation();
    }

    return $data;
  }

  public static function getPremiumStatus() {
    $slug = self::PREMIUM_PLUGIN_SLUG;

    $premiumPluginActive = License::getLicense();
    $premiumPluginInstalled = $premiumPluginActive || self::isPluginInstalled($slug);
    $premiumPluginInitialized = defined('MAILPOET_PREMIUM_INITIALIZED') && MAILPOET_PREMIUM_INITIALIZED;
    $installer = new Installer(self::PREMIUM_PLUGIN_SLUG);
    $pluginInformation = $installer->retrievePluginInformation();

    return [
      'premium_plugin_active' => $premiumPluginActive,
      'premium_plugin_installed' => $premiumPluginInstalled,
      'premium_plugin_initialized' => $premiumPluginInitialized,
      'premium_plugin_info' => $pluginInformation,
    ];
  }

  public static function isPluginInstalled($slug) {
    $installedPlugin = self::getInstalledPlugin($slug);
    return !empty($installedPlugin);
  }

  private static function getInstalledPlugin($slug) {
    $installedPlugin = [];
    if (is_dir(WP_PLUGIN_DIR . '/' . $slug)) {
      $installedPlugin = WPFunctions::get()->getPlugins('/' . $slug);
    }
    return $installedPlugin;
  }

  public static function getPluginFile($slug) {
    $pluginFile = false;
    $installedPlugin = self::getInstalledPlugin($slug);
    if (!empty($installedPlugin)) {
      $pluginFile = $slug . '/' . key($installedPlugin);
    }
    return $pluginFile;
  }

  public function retrievePluginInformation() {
    $key = $this->settings->get(Bridge::PREMIUM_KEY_SETTING_NAME);
    $api = new API($key);
    return $api->getPluginInformation($this->slug);
  }

  private static function getFreeMinorVersionZero(): string {
    $version = defined('MAILPOET_VERSION') ? (string)MAILPOET_VERSION : '';
    if ($version === '') {
      return 'latest';
    }

    return self::getMinorVersionZero($version);
  }
}
