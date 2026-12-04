<?php declare(strict_types = 1);

namespace MailPoet\Test\Config;

use Codeception\Util\Stub;
use MailPoet\Config\ServicesChecker;
use MailPoet\Mailer\Mailer;
use MailPoet\Services\Bridge;
use MailPoet\Settings\SettingsController;
use MailPoet\WP\DateTime;

class ServicesCheckerTest extends \MailPoetTest {

  /** @var ServicesChecker */
  private $servicesChecker;

  /** @var SettingsController */
  private $settings;

  public function _before() {
    parent::_before();
    $this->settings = SettingsController::getInstance();
    $this->setMailPoetSendingMethod();
    $this->fillPremiumKey();
    $this->servicesChecker = new ServicesChecker();
  }

  public function testItDoesNotCheckMSSKeyIfMPSendingServiceIsDisabled() {
    $this->disableMailPoetSendingMethod();
    $result = $this->servicesChecker->isMailPoetAPIKeyValid();
    verify($result)->null();
  }

  public function testItForciblyChecksMSSKeyIfMPSendingServiceIsDisabled() {
    $this->disableMailPoetSendingMethod();
    $result = $this->servicesChecker->isMailPoetAPIKeyValid(false, true);
    verify($result)->false();
  }

  public function testItReturnsFalseIfMSSKeyIsNotSpecified() {
    $this->settings->set(Bridge::API_KEY_SETTING_NAME, '');
    $result = $this->servicesChecker->isMailPoetAPIKeyValid();
    verify($result)->false();
  }

  public function testItReturnsTrueIfMSSKeyIsValid() {
    $this->settings->set(
      Bridge::API_KEY_STATE_SETTING_NAME,
      ['state' => Bridge::KEY_VALID]
    );
    $result = $this->servicesChecker->isMailPoetAPIKeyValid();
    verify($result)->true();
  }

  public function testItReturnsFalseIfMSSKeyIsInvalid() {
    $this->settings->set(
      Bridge::API_KEY_STATE_SETTING_NAME,
      ['state' => Bridge::KEY_INVALID]
    );
    $result = $this->servicesChecker->isMailPoetAPIKeyValid();
    verify($result)->false();
  }

  public function testItReturnsTrueIfMSSKeyIsExpiring() {
    $this->settings->set(
      Bridge::API_KEY_STATE_SETTING_NAME,
      [
        'state' => Bridge::KEY_EXPIRING,
        'data' => ['expire_at' => date('c')],
      ]
    );
    $result = $this->servicesChecker->isMailPoetAPIKeyValid();
    verify($result)->true();
  }

  public function testItDoesNotRenderExpiringNoticeAnymoreFromValidityCheck() {
    $this->settings->set(
      Bridge::API_KEY_STATE_SETTING_NAME,
      [
        'state' => Bridge::KEY_EXPIRING,
        'data' => ['expire_at' => date('c')],
      ]
    );
    $output = $this->renderAdminNotices(function () {
      $this->servicesChecker->isMailPoetAPIKeyValid();
    });
    verify($output)->equals('');
  }

  public function testItLinksExpiringMSSKeyNoticeToAccountPage() {
    $this->settings->set(
      Bridge::API_KEY_STATE_SETTING_NAME,
      [
        'state' => Bridge::KEY_EXPIRING,
        'data' => ['expire_at' => date('c', strtotime('+7 days'))],
      ]
    );
    $output = $this->renderAdminNotices(function () {
      $this->servicesChecker->isMailPoetAPIKeyExpiring();
    });
    verify($output)->stringContainsString('Your MailPoet sending plan expires on ' . (new DateTime())->formatDate(strtotime('+7 days')) . '.');
    verify($output)->stringContainsString('Reactivate it or update your payment details</a>');
    verify(substr_count($output, 'href="https://account.mailpoet.com/account"'))->equals(1);
    verify($output)->stringNotContainsString('?s=');
    verify($output)->stringNotContainsString('/orders/upgrade/');
  }

  public function testItRendersFailedRenewalNoticeWithoutDateWhenMSSExpiryDateHasPassed() {
    $this->settings->set(
      Bridge::API_KEY_STATE_SETTING_NAME,
      [
        'state' => Bridge::KEY_EXPIRING,
        'data' => ['expire_at' => date('c', strtotime('-3 days'))],
      ]
    );
    $output = $this->renderAdminNotices(function () {
      verify($this->servicesChecker->isMailPoetAPIKeyExpiring())->true();
    });
    verify($output)->stringContainsString('We couldn’t renew your MailPoet sending plan because the payment didn’t go through.');
    verify($output)->stringNotContainsString((new DateTime())->formatDate(strtotime('-3 days')));
    verify($output)->stringContainsString('>Update your payment details</a> to keep sending emails to your subscribers.');
    verify(substr_count($output, 'href="https://account.mailpoet.com/account"'))->equals(1);
    verify($output)->stringNotContainsString('expires on');
  }

  /**
   * @dataProvider premiumKeyNoticeProvider
   */
  public function testItRendersPremiumKeyNoticeForKeyState(array $keyState, ?string $expectedText, ?string $linkText, ?string $unexpectedText, bool $showsDate) {
    $this->settings->set(Bridge::PREMIUM_KEY_STATE_SETTING_NAME, $keyState);
    $checker = Stub::construct(ServicesChecker::class, [], ['isPremiumPluginActive' => true], $this);
    $output = $this->renderAdminNotices(function () use ($checker) {
      verify($checker->isPremiumKeyValid())->true();
    });
    if ($expectedText === null) {
      verify($output)->equals('');
      return;
    }
    // wp_kses() may write the link's attributes in a different order on some WordPress versions,
    // so check the text without tags, and the link without its other attributes
    verify(strip_tags($output))->stringContainsString($expectedText);
    verify(substr_count($output, 'href="https://account.mailpoet.com/account"'))->equals(1);
    // An <a> tag with the account URL among its attributes, wrapping exactly $linkText
    verify(preg_match('#<a [^>]*href="https://account\.mailpoet\.com/account"[^>]*>' . preg_quote((string)$linkText, '#') . '</a>#', $output))->equals(1);
    verify($output)->stringNotContainsString((string)$unexpectedText);
    $date = (new DateTime())->formatDate(strtotime($keyState['data']['expire_at']));
    verify(strpos($output, $date) !== false)->equals($showsDate);
  }

  public static function premiumKeyNoticeProvider(): array {
    return [
      'future date: renew by that date' => [
        ['state' => Bridge::KEY_EXPIRING, 'data' => ['expire_at' => date('c', strtotime('+7 days'))]],
        'Your License Key for MailPoet is expiring!',
        'renew your license',
        'We couldn’t renew',
        true,
      ],
      'past date: failed renewal, no date' => [
        ['state' => Bridge::KEY_EXPIRING, 'data' => ['expire_at' => date('c', strtotime('-3 days'))]],
        'We couldn’t renew your MailPoet Premium license because the payment didn’t go through. Update your payment details to keep getting automatic updates and Premium support.',
        'Update your payment details',
        'is expiring',
        false,
      ],
      'paid: valid key, no notice' => [
        ['state' => Bridge::KEY_VALID, 'data' => []],
        null,
        null,
        null,
        false,
      ],
    ];
  }

  public function testItRendersNoExpiringNoticeOnceTheSendingPlanIsPaid() {
    $this->settings->set(
      Bridge::API_KEY_STATE_SETTING_NAME,
      ['state' => Bridge::KEY_VALID, 'data' => []]
    );
    $output = $this->renderAdminNotices(function () {
      verify($this->servicesChecker->isMailPoetAPIKeyExpiring())->false();
    });
    verify($output)->equals('');
  }

  public function testItReturnsTrueIfMSSKeyIsExpiringForExpiringCheck() {
    $this->settings->set(
      Bridge::API_KEY_STATE_SETTING_NAME,
      [
        'state' => Bridge::KEY_EXPIRING,
        'data' => ['expire_at' => date('c')],
      ]
    );
    $result = $this->servicesChecker->isMailPoetAPIKeyExpiring();
    verify($result)->true();
  }

  public function testItReturnsFalseForExpiringCheckIfMSSKeyIsNotSpecified() {
    $this->settings->set(Bridge::API_KEY_SETTING_NAME, '');
    $this->settings->set(
      Bridge::API_KEY_STATE_SETTING_NAME,
      [
        'state' => Bridge::KEY_EXPIRING,
        'data' => ['expire_at' => date('c')],
      ]
    );
    $result = $this->servicesChecker->isMailPoetAPIKeyExpiring();
    verify($result)->false();

    $output = $this->renderAdminNotices(function () {
      $this->servicesChecker->isMailPoetAPIKeyExpiring();
    });
    verify($output)->equals('');
  }

  public function testItDoesNotRenderInvalidKeyNoticeForExpiringCheck() {
    $this->settings->set(
      Bridge::API_KEY_STATE_SETTING_NAME,
      ['state' => Bridge::KEY_INVALID]
    );
    $result = $this->servicesChecker->isMailPoetAPIKeyExpiring();
    verify($result)->false();

    $output = $this->renderAdminNotices(function () {
      $this->servicesChecker->isMailPoetAPIKeyExpiring();
    });
    verify($output)->stringNotContainsString('Purchase a key');
    verify($output)->equals('');
  }

  public function testItDoesNotCheckExpiringMSSKeyIfMPSendingServiceIsDisabled() {
    $this->disableMailPoetSendingMethod();
    $this->settings->set(
      Bridge::API_KEY_STATE_SETTING_NAME,
      [
        'state' => Bridge::KEY_EXPIRING,
        'data' => ['expire_at' => date('c')],
      ]
    );
    $result = $this->servicesChecker->isMailPoetAPIKeyExpiring();
    verify($result)->false();
  }

  public function testItDetectsSameKeyUsedForMSSAndPremium() {
    $this->settings->set(Bridge::PREMIUM_KEY_SETTING_NAME, 'some_key');
    $result = $this->servicesChecker->isSameKeyUsedForMSSAndPremium();
    verify($result)->true();
  }

  public function testItDetectsDifferentKeysAsNotSameForMSSAndPremium() {
    $this->settings->set(Bridge::PREMIUM_KEY_SETTING_NAME, 'a_different_key');
    $result = $this->servicesChecker->isSameKeyUsedForMSSAndPremium();
    verify($result)->false();
  }

  public function testItDoesNotTreatBothEmptyKeysAsSame() {
    $this->settings->set(Bridge::API_KEY_SETTING_NAME, '');
    $this->settings->set(Bridge::PREMIUM_KEY_SETTING_NAME, '');
    $result = $this->servicesChecker->isSameKeyUsedForMSSAndPremium();
    verify($result)->false();
  }

  public function testItReturnsTrueForExpiringPremiumKeyRegardlessOfNoticeSuppression() {
    $this->settings->set(
      Bridge::PREMIUM_KEY_STATE_SETTING_NAME,
      [
        'state' => Bridge::KEY_EXPIRING,
        'data' => ['expire_at' => date('c')],
      ]
    );
    verify($this->servicesChecker->isPremiumKeyValid(true, true))->true();
    verify($this->servicesChecker->isPremiumKeyValid(true, false))->true();
  }

  public function testItReturnsFalseIfMSSKeyStateIsUnexpected() {
    $this->settings->set(
      Bridge::API_KEY_STATE_SETTING_NAME,
      [
        'state' => 'unexpected',
      ]
    );
    $result = $this->servicesChecker->isMailPoetAPIKeyValid();
    verify($result)->false();
  }

  public function testItReturnsFalseIfMSSKeyStateIsEmpty() {
    $this->settings->set(
      Bridge::API_KEY_STATE_SETTING_NAME,
      [
        'state' => '',
      ]
    );
    $result = $this->servicesChecker->isMailPoetAPIKeyValid();
    verify($result)->false();
  }

  public function testItReturnsFalseIfPremiumKeyIsNotSpecified() {
    $this->clearPremiumKey();
    $result = $this->servicesChecker->isPremiumKeyValid();
    verify($result)->false();
  }

  public function testItReturnsTrueIfPremiumKeyIsValid() {
    $this->settings->set(
      Bridge::PREMIUM_KEY_STATE_SETTING_NAME,
      ['state' => Bridge::KEY_VALID]
    );
    $result = $this->servicesChecker->isPremiumKeyValid();
    verify($result)->true();
  }

  public function testItReturnsFalseIfPremiumKeyIsInvalid() {
    $this->settings->set(
      Bridge::PREMIUM_KEY_STATE_SETTING_NAME,
      ['state' => Bridge::KEY_INVALID]
    );
    $result = $this->servicesChecker->isPremiumKeyValid();
    verify($result)->false();
  }

  public function testItReturnsFalseIfPremiumKeyIsAlreadyUsed() {
    $this->settings->set(
      Bridge::PREMIUM_KEY_STATE_SETTING_NAME,
      ['state' => Bridge::KEY_ALREADY_USED]
    );
    $result = $this->servicesChecker->isPremiumKeyValid();
    verify($result)->false();
  }

  public function testItReturnsTrueIfPremiumKeyIsExpiring() {
    $this->settings->set(
      Bridge::PREMIUM_KEY_STATE_SETTING_NAME,
      [
        'state' => Bridge::KEY_EXPIRING,
        'data' => ['expire_at' => date('c')],
      ]
    );
    $result = $this->servicesChecker->isPremiumKeyValid();
    verify($result)->true();
  }

  public function testItReturnsFalseIfPremiumKeyStateIsUnexpected() {
    $this->settings->set(
      Bridge::PREMIUM_KEY_STATE_SETTING_NAME,
      [
        'state' => 'unexpected',
      ]
    );
    $result = $this->servicesChecker->isPremiumKeyValid();
    verify($result)->false();
  }

  public function testItReturnsFalseIfPremiumKeyStateIsEmpty() {
    $this->settings->set(
      Bridge::PREMIUM_KEY_STATE_SETTING_NAME,
      [
        'state' => '',
      ]
    );
    $result = $this->servicesChecker->isPremiumKeyValid();
    verify($result)->false();
  }

  public function testItReturnsAnyValidKey() {
    $premiumKey = 'premium_key';
    $mssKey = 'mss_key';
    $this->settings->set(Bridge::PREMIUM_KEY_SETTING_NAME, $premiumKey);
    $this->settings->set(Bridge::API_KEY_SETTING_NAME, $mssKey);
    // Only MSS is Valid
    $this->settings->set(
      Bridge::PREMIUM_KEY_STATE_SETTING_NAME,
      [
        'state' => '',
      ]
    );
    $this->settings->set(
      Bridge::API_KEY_STATE_SETTING_NAME,
      [
        'state' => Bridge::KEY_VALID,
      ]
    );
    verify($this->servicesChecker->getValidAccountKey())->equals($mssKey);

    // Only Premium is Valid
    $this->settings->set(
      Bridge::PREMIUM_KEY_STATE_SETTING_NAME,
      [
        'state' => Bridge::KEY_VALID,
      ]
    );
    $this->settings->set(
      Bridge::API_KEY_STATE_SETTING_NAME,
      [
        'state' => '',
      ]
    );
    verify($this->servicesChecker->getValidAccountKey())->equals($premiumKey);

    // Both Valid (lets use MSS in that case)
    $this->settings->set(
      Bridge::API_KEY_STATE_SETTING_NAME,
      [
        'state' => Bridge::KEY_VALID,
      ]
    );
    verify($this->servicesChecker->getValidAccountKey())->equals($mssKey);

    // MSS is valid but underprivileged premium invalid
    $this->settings->set(
      Bridge::API_KEY_STATE_SETTING_NAME,
      [
        'state' => Bridge::KEY_VALID_UNDERPRIVILEGED,
      ]
    );
    $this->settings->set(
      Bridge::PREMIUM_KEY_STATE_SETTING_NAME,
      [
        'state' => Bridge::KEY_INVALID,
      ]
    );
    verify($this->servicesChecker->getValidAccountKey())->equals($mssKey);

    // MSS is invalid, premium valid but underprivileged
    $this->settings->set(
      Bridge::API_KEY_STATE_SETTING_NAME,
      [
        'state' => Bridge::KEY_INVALID,
      ]
    );
    $this->settings->set(
      Bridge::PREMIUM_KEY_STATE_SETTING_NAME,
      [
        'state' => Bridge::KEY_VALID_UNDERPRIVILEGED,
      ]
    );
    verify($this->servicesChecker->getValidAccountKey())->equals($premiumKey);

    // None valid
    // Only MSS is Valid
    $this->settings->set(
      Bridge::PREMIUM_KEY_STATE_SETTING_NAME,
      [
        'state' => '',
      ]
    );
    $this->settings->set(
      Bridge::API_KEY_STATE_SETTING_NAME,
      [
        'state' => '',
      ]
    );
    verify($this->servicesChecker->getValidAccountKey())->null();
  }

  public function testItReturnsTrueIfUserIsActivelyPaying() {
    $this->settings->set(
      Bridge::PREMIUM_KEY_STATE_SETTING_NAME,
      [
        'state' => Bridge::KEY_VALID,
        'data' => ['support_tier' => 'premium'],
      ]
    );

    $result = $this->servicesChecker->isUserActivelyPaying();
    verify($result)->true();
  }

  public function testItReturnsFalseIfUserIsNotActivelyPaying() {
    $this->settings->set(
      Bridge::PREMIUM_KEY_STATE_SETTING_NAME,
      [
        'state' => Bridge::KEY_VALID,
        'data' => ['support_tier' => 'free'],
      ]
    );
    $result = $this->servicesChecker->isUserActivelyPaying();
    verify($result)->false();
  }

  public function testItReturnsFalseIfUserIsNotActivelyPayingButUsingMss() {
    $this->settings->set(
      Bridge::API_KEY_STATE_SETTING_NAME,
      [
        'state' => Bridge::KEY_VALID,
        'data' => ['support_tier' => 'free'],
      ]
    );

    $result = $this->servicesChecker->isUserActivelyPaying();
    verify($result)->false();
  }

  public function testItReturnsTrueIfUserIsActivelyPayingAndUsingMss() {
    $this->settings->set(
      Bridge::API_KEY_STATE_SETTING_NAME,
      [
        'state' => Bridge::KEY_VALID,
        'data' => ['support_tier' => 'premium'],
      ]
    );

    $result = $this->servicesChecker->isUserActivelyPaying();
    verify($result)->true();
  }

  public function testItReturnsTrueIfSubscriptionIsBundled() {
    $this->settings->set(
      Bridge::SUBSCRIPTION_TYPE_SETTING_NAME,
      Bridge::WPCOM_BUNDLE_SUBSCRIPTION_TYPE
    );

    $result = $this->servicesChecker->isBundledSubscription();
    verify($result)->true();
  }

  public function testItReturnsFalseIfNoSubscriptionTypeOrNotBundled() {
    $result = $this->servicesChecker->isBundledSubscription();
    verify($result)->false();

    $this->settings->set(
      Bridge::SUBSCRIPTION_TYPE_SETTING_NAME,
      Bridge::STRIPE_SUBSCRIPTION_TYPE
    );

    $result = $this->servicesChecker->isBundledSubscription();
    verify($result)->false();
  }

  private function setMailPoetSendingMethod() {
    $this->settings->set(
      Mailer::MAILER_CONFIG_SETTING_NAME,
      [
        'method' => 'MailPoet',
        'mailpoet_api_key' => 'some_key',
      ]
    );
  }

  private function disableMailPoetSendingMethod() {
    $this->settings->set(
      Mailer::MAILER_CONFIG_SETTING_NAME,
      [
        'method' => 'PHPMail',
      ]
    );
  }

  private function clearPremiumKey() {
    $this->settings->set(Bridge::PREMIUM_KEY_SETTING_NAME, '');
  }

  private function fillPremiumKey() {
    $this->settings->set(Bridge::PREMIUM_KEY_SETTING_NAME, '123457890abcdef'); // test fixture, gitleaks:allow
  }

  private function renderAdminNotices(callable $trigger): string {
    remove_all_actions('admin_notices');
    $trigger();
    ob_start();
    do_action('admin_notices');
    return (string)ob_get_clean();
  }
}
