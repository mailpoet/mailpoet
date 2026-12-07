<?php declare(strict_types = 1);

namespace MailPoet\Test\Config;

use Codeception\Stub;
use Codeception\Stub\Expected;
use MailPoet\Config\Env;
use MailPoet\Config\Installer;
use MailPoet\Services\Bridge;
use MailPoet\Settings\SettingsController;
use MailPoet\WP\Functions as WPFunctions;

class InstallerTest extends \MailPoetTest {
  /** @var Installer */
  public $installer;
  /** @var string */
  public $slug;

  public function _before() {
    parent::_before();
    $this->slug = 'some-plugin';

    $this->installer = new Installer(
      $this->slug
    );
  }

  public function testItInitializes() {
    $installer = Stub::make(
      $this->installer,
      [
        'getPluginInformation' => Expected::once(),
      ],
      $this
    );
    $installer->init();
    WPFunctions::get()->applyFilters('plugins_api', null, null, null);
  }

  public function testItGetsPluginDownloadUrl() {
    $url = $this->installer->buildDownloadUrl();
    $version = defined('MAILPOET_VERSION') ? (string)MAILPOET_VERSION : '';
    if ($version === '') {
      $expectedSegment = 'latest';
    } else {
      $parts = explode('.', $version);
      $major = $parts[0] ?? '0';
      $minor = $parts[1] ?? '0';
      $expectedSegment = $major . '.' . $minor . '.0';
    }
    verify($url)->same("https://release.mailpoet.com/downloads/mailpoet-premium/$expectedSegment/mailpoet-premium.zip");
    verify($url)->stringNotContainsString('premium-key');
  }

  public function testItBuildsDownloadUrlForGivenVersion() {
    verify(Installer::buildDownloadUrlForVersion('5.39.0'))
      ->equals('https://release.mailpoet.com/downloads/mailpoet-premium/5.39.0/mailpoet-premium.zip');
  }

  public function testItConvertsVersionToMinorVersionZero() {
    verify(Installer::getMinorVersionZero('5.39.2'))->equals('5.39.0');
    verify(Installer::getMinorVersionZero('5.39'))->equals('5.39.0');
    verify(Installer::getMinorVersionZero('5'))->equals('5.0.0');
  }

  public function testItAuthenticatesTheDownloadRequestAsPostInsteadOfPuttingTheKeyInTheUrl() {
    $key = 'premium-key';
    $this->diContainer->get(SettingsController::class)->set(Bridge::PREMIUM_KEY_SETTING_NAME, $key);
    $this->installer->init();
    $url = $this->installer->buildDownloadUrl();

    $args = (array)WPFunctions::get()->applyFilters('http_request_args', ['method' => 'GET'], $url);
    verify($args['method'])->same('POST');
    verify($args['body'])->same(['api_key' => $key]);

    $unrelatedArgs = ['method' => 'GET'];
    $result = WPFunctions::get()->applyFilters('http_request_args', $unrelatedArgs, 'https://example.com/products/some-other-plugin');
    verify($result)->same($unrelatedArgs);
  }

  public function testItGetsPluginInformation() {
    $args = new \stdClass;
    $args->slug = $this->slug;
    $installer = Stub::construct(
      $this->installer,
      [
        $this->slug,
      ],
      [
        'retrievePluginInformation' => function () {
          $obj = new \stdClass();
          $obj->slug = $this->slug;
          $obj->name = 'MailPoet Premium';
          $obj->new_version = '3.0.0-alpha.0.0.3.1'; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
          $obj->requires = '4.6';
          $obj->tested = '4.7.4';
          $obj->downloaded = 12540;
          $obj->last_updated = date('Y-m-d'); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
          $obj->sections = [
            'description' => 'The new version of the Premium plugin',
            'another_section' => 'This is another section',
            'changelog' => 'Some new features',
          ];
          $obj->download_link = home_url() . '/wp-content/uploads/mailpoet-premium.zip'; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
          $obj->package = $obj->download_link; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
          return $obj;
        },
      ],
      $this
    );
    $result = $installer->getPluginInformation(false, 'plugin_information', $args);
    verify($result->slug)->equals($this->slug);
    verify($result->new_version)->notEmpty(); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($result->download_link)->notEmpty(); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($result->package)->notEmpty();
  }

  public function testItIgnoresNonMatchingRequestsWhenGettingPluginInformation() {
    $data = new \stdClass;
    $data->someProperty = '123';
    $result = $this->installer->getPluginInformation($data, 'some_action', null);
    verify($result)->equals($data);
    $args = new \stdClass;
    $args->slug = 'different-slug';
    $result = $this->installer->getPluginInformation($data, 'plugin_information', $args);
    verify($result)->equals($data);
  }

  public function testItGetsPremiumStatus() {
    $status = Installer::getPremiumStatus();
    verify(isset($status['premium_plugin_active']))->true();
    verify(isset($status['premium_plugin_installed']))->true();
  }

  public function testItChecksIfAPluginIsInstalled() {
    verify(Installer::isPluginInstalled(Env::$pluginName))->true();
    verify(Installer::isPluginInstalled('some-non-existent-plugin-123'))->false();
  }

  public function testItAddsTheReturnMarkerOnlyToThePremiumActivationUrl() {
    $premiumUrl = $this->installer->generatePluginActivationUrl('mailpoet-premium/mailpoet-premium.php');
    parse_str((string)parse_url($premiumUrl, PHP_URL_QUERY), $premiumQuery);
    verify($premiumQuery['mailpoet_premium_return'] ?? null)->same('1');
    verify($premiumQuery['plugin'])->same('mailpoet-premium/mailpoet-premium.php');
    $nonce = $premiumQuery['_wpnonce'];
    $this->assertIsString($nonce);
    verify(wp_verify_nonce($nonce, 'activate-plugin_mailpoet-premium/mailpoet-premium.php'))->same(1);

    $otherUrl = $this->installer->generatePluginActivationUrl('some-plugin/some-plugin.php');
    verify($otherUrl)->stringNotContainsString('mailpoet_premium_return');
  }
}
