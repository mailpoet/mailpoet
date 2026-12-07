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
use MailPoet\WPCOM\DotcomHelperFunctions;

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
    $dotcom = $this->makeEmpty(DotcomHelperFunctions::class, ['isDotcom' => false]);

    $response = (new Premium($servicesChecker, $wp, $dotcom, $installer))->getDownloadForm();

    verify($response)->instanceOf(SuccessResponse::class);
    verify($response->getData()['data'])->same([
      'url' => 'https://release.mailpoet.com/downloads/mailpoet-premium/5.47.0/mailpoet-premium.zip',
      'api_key' => 'premium-key',
      'upload_url' => 'https://example.com/wp-admin/plugin-install.php?tab=upload',
      'plugins_url' => 'https://example.com/wp-admin/plugins.php',
      'is_dotcom' => false,
    ]);
  }

  public function testGetStatusIncludesPremiumVersionAndOutOfDateFlag(): void {
    if (!defined('WP_PLUGIN_DIR')) {
      define('WP_PLUGIN_DIR', '/nonexistent-plugins-dir');
    }
    $servicesChecker = $this->makeEmpty(ServicesChecker::class, ['isPremiumPluginActive' => false]);
    $installer = $this->makeEmpty(Installer::class, ['generatePluginActivationUrl' => 'https://example.com/activate']);
    $dotcom = $this->makeEmpty(DotcomHelperFunctions::class);
    $installState = $this->makeEmpty(PremiumInstallState::class, [
      'getInstalledPremiumVersion' => '5.38.0',
      'isPremiumOutOfDate' => true,
    ]);

    $response = (new Premium($servicesChecker, $this->makeEmpty(WPFunctions::class), $dotcom, $installer, $installState))->getStatus();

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
    $dotcom = $this->makeEmpty(DotcomHelperFunctions::class);

    $response = (new Premium($servicesChecker, $wp, $dotcom, $installer))->getDownloadForm();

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
    $dotcom = $this->makeEmpty(DotcomHelperFunctions::class);

    $response = (new Premium($servicesChecker, $wp, $dotcom, $installer))->getDownloadForm();

    verify($response)->instanceOf(ErrorResponse::class);
    verify($response->status)->equals(403);
  }

  public function testInstallPluginNeverInstallsOutsideDotcom(): void {
    $servicesChecker = $this->makeEmpty(ServicesChecker::class, [
      'isPremiumKeyValid' => Expected::never(),
    ]);
    $wp = $this->makeEmpty(WPFunctions::class, ['currentUserCan' => true]);
    $installer = $this->makeEmpty(Installer::class, [
      'buildDownloadUrl' => Expected::never(),
    ]);
    $dotcom = $this->makeEmpty(DotcomHelperFunctions::class, [
      'isDotcom' => Expected::once(false),
    ]);

    $response = (new Premium($servicesChecker, $wp, $dotcom, $installer))->installPlugin();

    verify($response)->instanceOf(ErrorResponse::class);
    verify($response->getData()['errors'][0]['error'])->same('bad_request');
  }

  public function testInstallPluginNeedsInstallPluginsCapability(): void {
    $servicesChecker = $this->makeEmpty(ServicesChecker::class, [
      'isPremiumKeyValid' => Expected::never(),
    ]);
    $wp = $this->makeEmpty(WPFunctions::class, [
      'currentUserCan' => function ($capability) {
        return $capability !== 'install_plugins';
      },
    ]);
    $dotcom = $this->makeEmpty(DotcomHelperFunctions::class, [
      'isDotcom' => Expected::never(),
    ]);

    $response = (new Premium($servicesChecker, $wp, $dotcom, $this->makeEmpty(Installer::class)))->installPlugin();

    verify($response)->instanceOf(ErrorResponse::class);
    verify($response->status)->equals(403);
  }

  public function testInstallPluginOnDotcomFailsWhenKeyInvalid(): void {
    $servicesChecker = $this->makeEmpty(ServicesChecker::class, [
      'isPremiumKeyValid' => Expected::once(false),
    ]);
    $wp = $this->makeEmpty(WPFunctions::class, ['currentUserCan' => true]);
    $dotcom = $this->makeEmpty(DotcomHelperFunctions::class, ['isDotcom' => true]);

    $response = (new Premium($servicesChecker, $wp, $dotcom, $this->makeEmpty(Installer::class)))->installPlugin();

    verify($response)->instanceOf(ErrorResponse::class);
    verify($response->getData()['errors'][0]['message'])->same('Premium key is not valid.');
  }

  public function testInstallPluginOnDotcomSucceedsWhenTheLinkAlreadyExists(): void {
    if (!defined('WP_PLUGIN_DIR')) {
      define('WP_PLUGIN_DIR', '/nonexistent-plugins-dir');
    }
    $premium = $this->construct(
      Premium::class,
      [
        $this->makeEmpty(ServicesChecker::class, ['isPremiumKeyValid' => true]),
        $this->makeEmpty(WPFunctions::class, ['currentUserCan' => true]),
        $this->makeEmpty(DotcomHelperFunctions::class, ['isDotcom' => true]),
        $this->makeEmpty(Installer::class),
      ],
      ['isPremiumLinkedToDotcomCopy' => true]
    );

    verify($premium->installPlugin())->instanceOf(SuccessResponse::class);
  }

  public function testInstallPluginOnDotcomChecksTheKeyBeforeTheExistingLink(): void {
    $premium = $this->construct(
      Premium::class,
      [
        $this->makeEmpty(ServicesChecker::class, ['isPremiumKeyValid' => false]),
        $this->makeEmpty(WPFunctions::class, ['currentUserCan' => true]),
        $this->makeEmpty(DotcomHelperFunctions::class, ['isDotcom' => true]),
        $this->makeEmpty(Installer::class),
      ],
      ['isPremiumLinkedToDotcomCopy' => Expected::never()]
    );

    verify($premium->installPlugin())->instanceOf(ErrorResponse::class);
  }
}
