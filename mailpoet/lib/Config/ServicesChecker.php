<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\Config;

use MailPoet\DI\ContainerWrapper;
use MailPoet\Services\Bridge;
use MailPoet\Settings\SettingsController;
use MailPoet\Util\Helpers;
use MailPoet\Util\License\Features\Subscribers as SubscribersFeature;
use MailPoet\Util\License\License;
use MailPoet\WP\DateTime;
use MailPoet\WP\Notice as WPNotice;

class ServicesChecker {

  /** @var SettingsController */
  private $settings;

  /** @var SubscribersFeature */
  private $subscribersFeature;

  public function __construct() {
    $this->settings = SettingsController::getInstance();
    $this->subscribersFeature = ContainerWrapper::getInstance()->get(SubscribersFeature::class);
  }

  public function isPremiumPluginActive() {
    return License::getLicense() ? true : false;
  }

  public function isMailPoetAPIKeyValid($displayErrorNotice = true, $forceCheck = false) {
    if (!$forceCheck && !Bridge::isMPSendingServiceEnabled()) {
      return null;
    }

    $mssKeySpecified = Bridge::isMSSKeySpecified();
    $mssKey = $this->settings->get(Bridge::API_KEY_STATE_SETTING_NAME);

    if (
      !$mssKeySpecified
      || empty($mssKey['state'])
      || $mssKey['state'] == Bridge::KEY_INVALID
    ) {
      if ($displayErrorNotice) {
        $error = '<h3>' . __('All sending is currently paused!', 'mailpoet') . '</h3>';
        $error .= '<p>' . __('Your key to send with MailPoet is invalid.', 'mailpoet') . '</p>';
        $error .= '<p><a '
          . ' href="https://account.mailpoet.com?s=' . ($this->subscribersFeature->getSubscribersCount() + 1) . '"'
          . ' class="button button-primary" '
          . ' target="_blank"'
          . '>' . __('Purchase a key', 'mailpoet') . '</a></p>';

        WPNotice::displayError($error, '', '', false, false);
      }
      return false;
    } elseif (
      $mssKey['state'] == Bridge::KEY_EXPIRING
      && !empty($mssKey['data']['expire_at'])
    ) {
      return true;
    } elseif ($mssKey['state'] == Bridge::KEY_VALID) {
      return true;
    }

    return false;
  }

  // The invalid key notice is rendered by the React app, so only the expiring one is shown here
  public function isMailPoetAPIKeyExpiring($displayErrorNotice = true) {
    if (!Bridge::isMPSendingServiceEnabled() || !Bridge::isMSSKeySpecified()) {
      return false;
    }

    $mssKey = $this->settings->get(Bridge::API_KEY_STATE_SETTING_NAME);

    if (
      empty($mssKey['state'])
      || $mssKey['state'] !== Bridge::KEY_EXPIRING
      || empty($mssKey['data']['expire_at'])
    ) {
      return false;
    }

    if ($displayErrorNotice) {
      $this->displayExpiringMSSKeyNotice($mssKey['data']['expire_at']);
    }
    return true;
  }

  private function displayExpiringMSSKeyNotice($expireAt) {
    if ($this->hasExpiryDatePassed($expireAt)) {
      WPNotice::displayWarning($this->replaceAccountLink(
        /* translators: Admin notice when the renewal payment for the site owner’s MailPoet sending plan failed and the plan is still active while the payment is retried. [link] and [/link] wrap a link to the MailPoet account page. */
        __('We couldn’t renew your MailPoet sending plan because the payment didn’t go through. [link]Update your payment details[/link] to keep sending emails to your subscribers.', 'mailpoet')
      ));
      return;
    }
    $dateTime = new DateTime();
    $date = $dateTime->formatDate(strtotime($expireAt));
    $error = $this->replaceAccountLink(
      /* translators: %s is the future date when the site owner’s MailPoet sending plan ends. [link] and [/link] wrap a link to the MailPoet account page. */
      __('Your MailPoet sending plan expires on %s. [link]Reactivate it or update your payment details[/link] to keep sending emails to your subscribers.', 'mailpoet')
    );
    $error = sprintf($error, $date);
    WPNotice::displayWarning($error);
  }

  /**
   * The Shop sends the end of the unpaid period while it retries a failed renewal payment,
   * so a key that is still active can have an expiry date in the past.
   */
  private function hasExpiryDatePassed(string $expireAt): bool {
    $timestamp = strtotime($expireAt);
    return $timestamp !== false && $timestamp <= time();
  }

  private function replaceAccountLink(string $text): string {
    return Helpers::replaceLinkTags($text, 'https://account.mailpoet.com/account', ['target' => '_blank']);
  }

  public function isPremiumKeyValid($displayErrorNotice = true, $suppressExpiringNotice = false) {
    $premiumKeySpecified = Bridge::isPremiumKeySpecified();
    $premiumPluginActive = $this->isPremiumPluginActive();
    $premiumKey = $this->settings->get(Bridge::PREMIUM_KEY_STATE_SETTING_NAME);

    if (!$premiumPluginActive) {
      $displayErrorNotice = false;
    }

    if (
      !$premiumKeySpecified
      || empty($premiumKey['state'])
      || $premiumKey['state'] === Bridge::KEY_INVALID
      || $premiumKey['state'] === Bridge::KEY_ALREADY_USED
    ) {
      if ($displayErrorNotice) {
        $errorString = __('[link1]Register[/link1] your copy of the MailPoet Premium plugin to receive access to automatic upgrades and support. Need a license key? [link2]Purchase one now.[/link2]', 'mailpoet');
        $error = Helpers::replaceLinkTags(
          $errorString,
          'admin.php?page=mailpoet-settings#premium',
          [],
          'link1'
        );
        $error = Helpers::replaceLinkTags(
          $error,
          'admin.php?page=mailpoet-upgrade',
          [],
          'link2'
        );
        WPNotice::displayWarning($error);
      }
      return false;
    } elseif (
      $premiumKey['state'] === Bridge::KEY_EXPIRING
      && !empty($premiumKey['data']['expire_at'])
    ) {
      if ($displayErrorNotice && !$suppressExpiringNotice) {
        $this->displayExpiringPremiumKeyNotice($premiumKey['data']['expire_at']);
      }
      return true;
    } elseif ($premiumKey['state'] === Bridge::KEY_VALID) {
      return true;
    }

    return false;
  }

  private function displayExpiringPremiumKeyNotice($expireAt): void {
    if ($this->hasExpiryDatePassed($expireAt)) {
      WPNotice::displayWarning($this->replaceAccountLink(
        /* translators: Admin notice when the renewal payment for the site owner’s MailPoet Premium license failed and the license is still active while the payment is retried. [link] and [/link] wrap a link to the MailPoet account page. */
        __('We couldn’t renew your MailPoet Premium license because the payment didn’t go through. [link]Update your payment details[/link] to keep getting automatic updates and Premium support.', 'mailpoet')
      ));
      return;
    }
    $dateTime = new DateTime();
    $date = $dateTime->formatDate(strtotime($expireAt));
    $error = $this->replaceAccountLink(
      /* translators: %s is the future date when the site owner’s MailPoet Premium license ends. [link] and [/link] wrap a link to the MailPoet account page. */
      __("Your License Key for MailPoet is expiring! Don't forget to [link]renew your license[/link] by %s to keep enjoying automatic updates and Premium support.", 'mailpoet')
    );
    $error = sprintf($error, $date);
    WPNotice::displayWarning($error);
  }

  public function isSameKeyUsedForMSSAndPremium(): bool {
    $mssKey = $this->settings->get(Bridge::API_KEY_SETTING_NAME);
    $premiumKey = $this->settings->get(Bridge::PREMIUM_KEY_SETTING_NAME);
    return !empty($mssKey) && $mssKey === $premiumKey;
  }

  public function isBundledSubscription(): bool {
    $subscriptionType = $this->settings->get(Bridge::SUBSCRIPTION_TYPE_SETTING_NAME);
    return $subscriptionType === Bridge::WPCOM_BUNDLE_SUBSCRIPTION_TYPE;
  }

  public function isMailPoetAPIKeyPendingApproval(): bool {
    $mssActive = Bridge::isMPSendingServiceEnabled();
    $mssKeyValid = $this->isMailPoetAPIKeyValid();
    $mssKeyPendingApproval = Bridge::isPendingApprovalKeyState($this->settings->get(Bridge::API_KEY_STATE_SETTING_NAME));
    return $mssActive && $mssKeyValid && $mssKeyPendingApproval;
  }

  public function isUserActivelyPaying(): bool {
    $isPremiumKeyValid = $this->isPremiumKeyValid(false);

    $mssActive = Bridge::isMPSendingServiceEnabled();
    $isMssKeyValid = $this->isMailPoetAPIKeyValid(false);

    if (!$mssActive || ($isPremiumKeyValid && !$isMssKeyValid)) {
      return $this->subscribersFeature->hasPremiumSupport();
    } else {
      return $this->subscribersFeature->hasMssPremiumSupport();
    }
  }

  /**
   * Return a key when it can be used for account administration purposes (stats report, auth. addresses or domains administration)
   * Key can be used when it is valid for MSS or Premium, but also when it is valid but has no privileges for MSS or Premium (API returns 403).
   */
  public function getValidAccountKey(): ?string {
    if ($this->isMailPoetAPIKeyValid(false, true)) {
      return $this->settings->get(Bridge::API_KEY_SETTING_NAME);
    }
    $mssKeyState = $this->settings->get(Bridge::API_KEY_STATE_SETTING_NAME);
    if (($mssKeyState['state'] ?? null) === Bridge::KEY_VALID_UNDERPRIVILEGED) {
      return $this->settings->get(Bridge::API_KEY_SETTING_NAME);
    }

    if ($this->isPremiumKeyValid(false)) {
      return $this->settings->get(Bridge::PREMIUM_KEY_SETTING_NAME);
    }
    $premiumKeyState = $this->settings->get(Bridge::PREMIUM_KEY_STATE_SETTING_NAME);
    if (($premiumKeyState['state'] ?? null) === Bridge::KEY_VALID_UNDERPRIVILEGED) {
      return $this->settings->get(Bridge::PREMIUM_KEY_SETTING_NAME);
    }

    return null;
  }

  public function generatePartialApiKey(): string {
    $key = (string)($this->getValidAccountKey());
    if ($key) {
      $halfKeyLength = (int)(strlen($key) / 2);

      return substr($key, 0, $halfKeyLength);
    }
    return '';
  }
}
