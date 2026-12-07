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

class Premium extends APIEndpoint {
  const PREMIUM_PLUGIN_SLUG = 'mailpoet-premium';
  const PREMIUM_PLUGIN_PATH = 'mailpoet-premium/mailpoet-premium.php';

  public $permissions = [
    'global' => AccessControl::PERMISSION_MANAGE_SETTINGS,
  ];

  private ServicesChecker $servicesChecker;

  private WPFunctions $wp;

  private Installer $premiumInstaller;

  private PremiumInstallState $premiumInstallState;

  public function __construct(
    ServicesChecker $servicesChecker,
    WPFunctions $wp,
    ?Installer $premiumInstaller = null,
    ?PremiumInstallState $premiumInstallState = null
  ) {
    $this->servicesChecker = $servicesChecker;
    $this->wp = $wp;
    $this->premiumInstaller = $premiumInstaller ?? new Installer(Installer::PREMIUM_PLUGIN_SLUG);
    $this->premiumInstallState = $premiumInstallState ?? new PremiumInstallState($wp);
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
