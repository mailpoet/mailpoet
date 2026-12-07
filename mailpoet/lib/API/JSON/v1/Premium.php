<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\API\JSON\v1;

use MailPoet\API\JSON\Endpoint as APIEndpoint;
use MailPoet\API\JSON\Error as APIError;
use MailPoet\API\JSON\Response;
use MailPoet\Config\AccessControl;
use MailPoet\Config\Installer;
use MailPoet\Config\PremiumInstallState;
use MailPoet\Config\ServicesChecker;
use MailPoet\WP\Functions as WPFunctions;
use MailPoet\WPCOM\DotcomHelperFunctions;

class Premium extends APIEndpoint {
  const PREMIUM_PLUGIN_SLUG = 'mailpoet-premium';
  const PREMIUM_PLUGIN_PATH = 'mailpoet-premium/mailpoet-premium.php';
  // This is the path to the managed plugin on Dotcom platform. It is relative to WP_PLUGIN_DIR.
  const DOTCOM_SYMLINK_PATH = '../../../../wordpress/plugins/mailpoet-premium/latest';

  public $permissions = [
    'global' => AccessControl::PERMISSION_MANAGE_SETTINGS,
  ];

  private ServicesChecker $servicesChecker;

  private WPFunctions $wp;

  private DotcomHelperFunctions $dotcomHelperFunctions;

  private Installer $premiumInstaller;

  private PremiumInstallState $premiumInstallState;

  public function __construct(
    ServicesChecker $servicesChecker,
    WPFunctions $wp,
    DotcomHelperFunctions $dotcomHelperFunctions,
    ?Installer $premiumInstaller = null,
    ?PremiumInstallState $premiumInstallState = null
  ) {
    $this->servicesChecker = $servicesChecker;
    $this->wp = $wp;
    $this->dotcomHelperFunctions = $dotcomHelperFunctions;
    $this->premiumInstaller = $premiumInstaller ?? new Installer(Installer::PREMIUM_PLUGIN_SLUG);
    $this->premiumInstallState = $premiumInstallState ?? new PremiumInstallState($wp, $dotcomHelperFunctions);
  }

  /**
   * Data for a form that the browser posts to download the Premium zip to the merchant's computer.
   * The key goes in the POST body so it never ends up in a URL.
   */
  public function getDownloadForm() {
    if (!$this->wp->currentUserCan('install_plugins')) {
      return $this->forbidden();
    }

    if (!$this->servicesChecker->isPremiumKeyValid(false)) {
      return $this->error(__('Premium key is not valid.', 'mailpoet'));
    }

    return $this->successResponse([
      'url' => $this->premiumInstaller->buildDownloadUrl(),
      'api_key' => $this->premiumInstaller->getPremiumKey(),
      'upload_url' => $this->wp->networkAdminUrl('plugin-install.php?tab=upload'),
      'plugins_url' => $this->wp->networkAdminUrl('plugins.php'),
      'is_dotcom' => $this->dotcomHelperFunctions->isDotcom(),
    ]);
  }

  public function getStatus() {
    return $this->successResponse([
      'premium_plugin_installed' => Installer::isPluginInstalled(self::PREMIUM_PLUGIN_SLUG),
      'premium_plugin_active' => $this->servicesChecker->isPremiumPluginActive(),
      'premium_plugin_activation_url' => $this->premiumInstaller->generatePluginActivationUrl(self::PREMIUM_PLUGIN_PATH),
      'premium_plugin_version' => $this->premiumInstallState->getInstalledPremiumVersion(),
      'premium_plugin_out_of_date' => $this->premiumInstallState->isPremiumOutOfDate(),
    ]);
  }

  /**
   * WordPress.com only: links the platform's managed Premium copy into the plugins folder.
   * Everywhere else the merchant downloads the zip and uploads it.
   */
  public function installPlugin() {
    if (!$this->wp->currentUserCan('install_plugins')) {
      return $this->forbidden();
    }

    if (!$this->dotcomHelperFunctions->isDotcom()) {
      return $this->error(__('Download MailPoet Premium and upload it on the Plugins screen.', 'mailpoet'));
    }

    if (!$this->servicesChecker->isPremiumKeyValid(false)) {
      return $this->error(__('Premium key is not valid.', 'mailpoet'));
    }

    // A repeat click after a lost status check must not fail on the link the first click made.
    if ($this->isPremiumLinkedToDotcomCopy()) {
      return $this->successResponse();
    }

    try {
      if (symlink(self::DOTCOM_SYMLINK_PATH, $this->getPremiumPluginDir()) === true) {
        return $this->successResponse();
      }
    } catch (\Throwable $e) {
      // Handled below like any other failed link.
    }
    return $this->error(__('Error when installing MailPoet Premium plugin.', 'mailpoet'));
  }

  // Protected, not public: every public method on an endpoint is an AJAX action.
  protected function isPremiumLinkedToDotcomCopy(): bool {
    $dir = $this->getPremiumPluginDir();
    return is_link($dir) && readlink($dir) === self::DOTCOM_SYMLINK_PATH;
  }

  private function getPremiumPluginDir(): string {
    return WP_PLUGIN_DIR . '/' . self::PREMIUM_PLUGIN_SLUG;
  }

  private function forbidden() {
    return $this->errorResponse([
      APIError::FORBIDDEN => __('You do not have the required permissions.', 'mailpoet'),
    ], [], Response::STATUS_FORBIDDEN);
  }

  private function error($message) {
    return $this->badRequest([
      APIError::BAD_REQUEST => $message,
    ]);
  }
}
