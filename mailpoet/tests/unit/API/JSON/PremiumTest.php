<?php declare(strict_types = 1);

namespace MailPoet\Test\API\JSON;

use Codeception\Stub\Expected;
use MailPoet\API\JSON\ErrorResponse;
use MailPoet\API\JSON\SuccessResponse;
use MailPoet\API\JSON\v1\Premium;
use MailPoet\Config\Installer;
use MailPoet\Config\PremiumInstallState;
use MailPoet\Config\ServicesChecker;
use MailPoet\WP\Functions as WPFunctions;

class PremiumTest extends \MailPoetUnitTest {
  public function testItReturnsDownloadFormWithTheKeyInTheBody(): void {
    $servicesChecker = $this->makeEmpty(ServicesChecker::class, [
      'isPremiumKeyValid' => Expected::once(true),
    ]);
    $wp = $this->makeEmpty(WPFunctions::class, [
      'currentUserCan' => true,
      'networkAdminUrl' => function ($path) {
        return 'https://example.com/wp-admin/' . $path;
      },
    ]);
    $installer = $this->makeEmpty(Installer::class, [
      'buildDownloadUrl' => 'https://release.mailpoet.com/downloads/mailpoet-premium/5.47.0/mailpoet-premium.zip',
      'getPremiumKey' => 'premium-key',
    ]);

    $response = (new Premium($servicesChecker, $wp, $installer))->getDownloadForm();

    verify($response)->instanceOf(SuccessResponse::class);
    verify($response->getData()['data'])->same([
      'url' => 'https://release.mailpoet.com/downloads/mailpoet-premium/5.47.0/mailpoet-premium.zip',
      'api_key' => 'premium-key',
      'upload_url' => 'https://example.com/wp-admin/plugin-install.php?tab=upload',
      'plugins_url' => 'https://example.com/wp-admin/plugins.php',
    ]);
  }

  public function testGetStatusIncludesPremiumVersionAndOutOfDateFlag(): void {
    if (!defined('WP_PLUGIN_DIR')) {
      define('WP_PLUGIN_DIR', '/nonexistent-plugins-dir');
    }
    $servicesChecker = $this->makeEmpty(ServicesChecker::class, ['isPremiumPluginActive' => false]);
    $installer = $this->makeEmpty(Installer::class, ['generatePluginActivationUrl' => 'https://example.com/activate']);
    $installState = $this->makeEmpty(PremiumInstallState::class, [
      'getInstalledPremiumVersion' => '5.38.0',
      'isPremiumOutOfDate' => true,
    ]);

    $response = (new Premium($servicesChecker, $this->makeEmpty(WPFunctions::class), $installer, $installState))->getStatus();

    verify($response)->instanceOf(SuccessResponse::class);
    verify($response->getData()['data']['premium_plugin_version'])->same('5.38.0');
    verify($response->getData()['data']['premium_plugin_out_of_date'])->same(true);
  }

  public function testDownloadFormFailsWhenKeyInvalid(): void {
    $servicesChecker = $this->makeEmpty(ServicesChecker::class, [
      'isPremiumKeyValid' => Expected::once(false),
    ]);
    $wp = $this->makeEmpty(WPFunctions::class, ['currentUserCan' => true]);
    $installer = $this->makeEmpty(Installer::class, [
      'getPremiumKey' => Expected::never(),
    ]);

    $response = (new Premium($servicesChecker, $wp, $installer))->getDownloadForm();

    verify($response)->instanceOf(ErrorResponse::class);
    verify($response->getData()['errors'][0])->same([
      'error' => 'bad_request',
      'message' => 'Premium key is not valid.',
    ]);
  }

  public function testDownloadFormNeedsInstallPluginsCapability(): void {
    $servicesChecker = $this->makeEmpty(ServicesChecker::class, [
      'isPremiumKeyValid' => Expected::never(),
    ]);
    $wp = $this->makeEmpty(WPFunctions::class, [
      'currentUserCan' => function ($capability) {
        return $capability !== 'install_plugins';
      },
    ]);
    $installer = $this->makeEmpty(Installer::class, [
      'getPremiumKey' => Expected::never(),
    ]);

    $response = (new Premium($servicesChecker, $wp, $installer))->getDownloadForm();

    verify($response)->instanceOf(ErrorResponse::class);
    verify($response->status)->equals(403);
  }

  public function testItHasNoPublicInstallPluginAction(): void {
    $publicMethods = array_map(
      function (\ReflectionMethod $method) {
        return $method->getName();
      },
      (new \ReflectionClass(Premium::class))->getMethods(\ReflectionMethod::IS_PUBLIC)
    );

    verify($publicMethods)->arrayNotContains('installPlugin');
  }
}
