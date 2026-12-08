<?php declare(strict_types = 1);

namespace MailPoet\Util\Notices;

use MailPoet\Config\Installer;
use MailPoet\Config\PremiumInstallState;
use MailPoet\Config\ServicesChecker;
use MailPoet\Services\Bridge;
use MailPoet\Settings\SettingsController;
use MailPoet\Util\License\Features\Subscribers as SubscribersFeature;
use MailPoet\WP\Functions as WPFunctions;
use MailPoet\WP\Notice;

class PremiumFeaturesAvailableNoticeTest extends \MailPoetTest {
  private const PREMIUM_KEY = 'some-premium-key';

  /** @var SettingsController */
  private $settings;

  public function _before() {
    parent::_before();
    $this->settings = SettingsController::getInstance();
    $this->settings->set(Bridge::PREMIUM_KEY_SETTING_NAME, self::PREMIUM_KEY);
    $this->settings->set('premium.premium_key_state.state', Bridge::KEY_VALID);
    delete_transient(PremiumFeaturesAvailableNotice::OPTION_NAME);
    $_REQUEST['page'] = 'mailpoet-homepage';
  }

  public function _after() {
    parent::_after();
    unset($_REQUEST['page']);
    $this->settings->delete(Bridge::PREMIUM_KEY_SETTING_NAME);
    $this->settings->delete('premium.premium_key_state');
  }

  /**
   * @dataProvider noticeStates
   */
  public function testEachStateShowsItsTextAndModalButtonWithoutTheKey(
    bool $installed,
    bool $active,
    bool $outOfDate,
    ?string $blocker,
    string $expectedText,
    string $expectedButton
  ): void {
    $output = $this->renderNotice($this->createNotice($installed, $active, $outOfDate, $blocker));

    verify($output)->stringContainsString($expectedText);
    $this->assertHtmlHasTag($output, 'button', ['type' => 'button', 'class' => 'button mailpoet-premium-notice-open-modal']);
    verify($output)->stringContainsString('>' . $expectedButton . '</button>');
    verify($output)->stringNotContainsString(self::PREMIUM_KEY);
    verify($output)->stringNotContainsString('<form');
    verify($output)->stringNotContainsString('api_key');
  }

  public static function noticeStates(): array {
    return [
      'not installed' => [
        false, false, false, null,
        'Your plan includes MailPoet Premium, but it isn’t installed yet.',
        'Install MailPoet Premium',
      ],
      'out of date' => [
        true, true, true, null,
        'MailPoet Premium needs an update to work with this version of MailPoet.',
        'Update MailPoet Premium',
      ],
      'no permission' => [
        false, false, false, PremiumInstallState::BLOCKER_NO_PERMISSION,
        'Your plan includes MailPoet Premium, but your WordPress account can’t install plugins. Ask a site administrator to install and activate it.',
        'Ask your site admin',
      ],
      'host blocks' => [
        false, false, false, PremiumInstallState::BLOCKER_HOST_BLOCKED,
        'Your plan includes MailPoet Premium, but plugin uploads are turned off on this site. Your developer or host needs to add it for you.',
        'Ask your developer or host',
      ],
      'installed, user cannot activate' => [
        true, false, false, PremiumInstallState::BLOCKER_NO_PERMISSION,
        'MailPoet Premium is installed, but your WordPress account can’t activate plugins. Ask a site administrator to activate it.',
        'Ask your site admin',
      ],
      'out of date, host blocks' => [
        true, true, true, PremiumInstallState::BLOCKER_HOST_BLOCKED,
        'MailPoet Premium needs an update, but plugin uploads are turned off on this site. Your developer or host needs to update it for you.',
        'Ask your developer or host',
      ],
      'out of date, no permission' => [
        true, true, true, PremiumInstallState::BLOCKER_NO_PERMISSION,
        'MailPoet Premium needs an update, but your WordPress account can’t install plugins. Ask a site administrator to update it.',
        'Ask your site admin',
      ],
    ];
  }

  public function testFormEditorPagesLinkToKeyActivationInsteadOfTheModalButton(): void {
    $_REQUEST['page'] = 'mailpoet-form-editor-template-selection';

    $output = $this->renderNotice($this->createNotice(false, false, false, null));

    verify($output)->stringContainsString(
      '<a class="button" href="' . admin_url('admin.php?page=mailpoet-settings#/premium') . '">Install MailPoet Premium</a>'
    );
    verify($output)->stringNotContainsString('mailpoet-premium-notice-open-modal');
  }

  public function testInstalledButInactivePremiumKeepsTheActivateLinkWithTheReturnMarker(): void {
    $output = $this->renderNotice($this->createNotice(true, false, false, null));

    verify($output)->stringContainsString('Activate MailPoet Premium plugin');
    verify($output)->stringContainsString(Installer::PREMIUM_RETURN_QUERY_ARG . '=1');
    verify($output)->stringNotContainsString('mailpoet-premium-notice-open-modal');
    verify($output)->stringNotContainsString(self::PREMIUM_KEY);
  }

  public function testActiveAndUpToDatePremiumShowsNoNotice(): void {
    $notice = $this->createNotice(true, true, false, null);

    verify($notice->init(true))->null();
  }

  public function testSubscribersLimitReachedShowsNoNotice(): void {
    $notice = new PremiumFeaturesAvailableNotice(
      $this->makeEmpty(SubscribersFeature::class, ['hasValidPremiumKey' => true, 'check' => true]),
      $this->makeEmpty(ServicesChecker::class, ['isPremiumPluginActive' => false]),
      new WPFunctions(),
      $this->makeEmpty(PremiumInstallState::class, ['getInstallBlocker' => null, 'isPremiumOutOfDate' => false]),
      false
    );

    verify($notice->init(true))->null();
  }

  public function testOutOfDateInactiveManagedPremiumKeepsTheActivateNotice(): void {
    $output = $this->renderNotice($this->createNotice(true, false, true, null, true));

    verify($output)->stringContainsString('Activate MailPoet Premium plugin');
    verify($output)->stringNotContainsString('Update MailPoet Premium');
  }

  public function testOutOfDateActiveManagedPremiumShowsNoNotice(): void {
    $notice = $this->createNotice(true, true, true, null, true);

    verify($notice->init(true))->null();
  }

  public function testManagedPremiumAsksTheSiteAdminWhenTheUserCannotActivateIt(): void {
    $wp = $this->make(WPFunctions::class, [
      'isPluginActive' => false,
      'currentUserCan' => false,
    ]);
    $installState = new class($wp) extends PremiumInstallState {
      protected function isLink(string $path): bool {
        return true;
      }

      public function getInstalledPremiumVersion(): string {
        return '5.38.0';
      }
    };
    $notice = new PremiumFeaturesAvailableNotice(
      $this->diContainer->get(SubscribersFeature::class),
      $this->makeEmpty(ServicesChecker::class, ['isPremiumPluginActive' => false]),
      new WPFunctions(),
      $installState,
      true
    );

    $output = $this->renderNotice($notice);

    verify($output)->stringContainsString('MailPoet Premium is installed, but your WordPress account can’t activate plugins. Ask a site administrator to activate it.');
    $this->assertHtmlHasTag($output, 'button', ['type' => 'button', 'class' => 'button mailpoet-premium-notice-open-modal']);
    verify($output)->stringContainsString('>Ask your site admin</button>');
    verify($output)->stringNotContainsString('Activate MailPoet Premium plugin');
  }

  private function renderNotice(PremiumFeaturesAvailableNotice $notice): string {
    $displayedNotice = $notice->init(true);
    $this->assertInstanceOf(Notice::class, $displayedNotice);
    ob_start();
    $displayedNotice->displayWPNotice();
    return (string)ob_get_clean();
  }

  private function createNotice(
    bool $installed,
    bool $active,
    bool $outOfDate,
    ?string $blocker,
    bool $isManagedByPlatform = false
  ): PremiumFeaturesAvailableNotice {
    return new PremiumFeaturesAvailableNotice(
      $this->diContainer->get(SubscribersFeature::class),
      $this->makeEmpty(ServicesChecker::class, ['isPremiumPluginActive' => $active]),
      new WPFunctions(),
      $this->makeEmpty(PremiumInstallState::class, [
        'getInstallBlocker' => $blocker,
        'isPremiumOutOfDate' => $outOfDate,
        'isPremiumManagedByPlatform' => $isManagedByPlatform,
      ]),
      $installed
    );
  }
}
