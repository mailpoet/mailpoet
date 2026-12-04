<?php declare(strict_types = 1);

namespace MailPoet\Util\Notices;

use MailPoet\Config\Installer;
use MailPoet\Config\ServicesChecker;
use MailPoet\Services\Bridge;
use MailPoet\Settings\SettingsController;
use MailPoet\Util\License\Features\Subscribers as SubscribersFeature;
use MailPoet\WP\Functions as WPFunctions;

class PremiumFeaturesAvailableNoticeTest extends \MailPoetTest {
  /** @var SettingsController */
  private $settings;

  public function _before() {
    parent::_before();
    $this->settings = SettingsController::getInstance();
  }

  public function _after() {
    parent::_after();
    $this->settings->delete(Bridge::PREMIUM_KEY_SETTING_NAME);
    $this->settings->delete('premium.premium_key_state');
  }

  public function testDownloadLinkIsAPostFormWithTheKeyOutOfTheUrl(): void {
    $key = 'some-premium-key';
    $this->settings->set(Bridge::PREMIUM_KEY_SETTING_NAME, $key);
    $this->settings->set('premium.premium_key_state.state', Bridge::KEY_VALID);
    $notice = $this->createNotice(false);

    $displayedNotice = $notice->display();
    ob_start();
    $displayedNotice->displayWPNotice();
    $output = ob_get_clean();

    $expectedUrl = (new Installer(Installer::PREMIUM_PLUGIN_PATH))->buildDownloadUrl();
    $this->assertHtmlHasTag((string)$output, 'form', ['method' => 'post', 'action' => $expectedUrl]);
    $this->assertHtmlHasTag((string)$output, 'input', ['name' => 'api_key', 'value' => $key]);
    verify($output)->stringNotContainsString('mailpoet-premium/' . $key . '/');
  }

  public function testDownloadNoticeLinksToTheUploadScreen(): void {
    $this->settings->set(Bridge::PREMIUM_KEY_SETTING_NAME, 'some-premium-key');
    $this->settings->set('premium.premium_key_state.state', Bridge::KEY_VALID);
    $notice = $this->createNotice(false);

    $displayedNotice = $notice->display();
    ob_start();
    $displayedNotice->displayWPNotice();
    $output = ob_get_clean();

    $this->assertHtmlHasTag((string)$output, 'a', ['href' => network_admin_url('plugin-install.php?tab=upload')]);
  }

  public function testActivateLinkIsShownWhenPluginIsAlreadyInstalled(): void {
    $key = 'some-premium-key';
    $this->settings->set(Bridge::PREMIUM_KEY_SETTING_NAME, $key);
    $this->settings->set('premium.premium_key_state.state', Bridge::KEY_VALID);
    $notice = $this->createNotice(true);

    $displayedNotice = $notice->display();
    ob_start();
    $displayedNotice->displayWPNotice();
    $output = ob_get_clean();

    verify($output)->stringContainsString('Activate MailPoet Premium plugin');
    verify($output)->stringNotContainsString('<form');
  }

  private function createNotice(bool $isPremiumPluginInstalled): PremiumFeaturesAvailableNotice {
    return new PremiumFeaturesAvailableNotice(
      $this->diContainer->get(SubscribersFeature::class),
      new ServicesChecker(),
      new WPFunctions(),
      $isPremiumPluginInstalled
    );
  }
}
