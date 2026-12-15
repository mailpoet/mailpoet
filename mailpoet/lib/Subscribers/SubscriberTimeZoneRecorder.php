<?php declare(strict_types = 1);

namespace MailPoet\Subscribers;

use MailPoet\Entities\SubscriberEntity;
use MailPoet\Logging\LoggerFactory;
use MailPoet\Settings\SettingsController;
use MailPoetVendor\Carbon\Carbon;

/**
 * Saves the time zone a subscriber's browser reported outside of a MailPoet form.
 */
class SubscriberTimeZoneRecorder {
  private LoggerFactory $loggerFactory;
  private SettingsController $settings;
  private SubscribersRepository $subscribersRepository;

  public function __construct(
    LoggerFactory $loggerFactory,
    SettingsController $settings,
    SubscribersRepository $subscribersRepository
  ) {
    $this->loggerFactory = $loggerFactory;
    $this->settings = $settings;
    $this->subscribersRepository = $subscribersRepository;
  }

  /**
   * @param mixed $browserTimeZone
   */
  public function record(SubscriberEntity $subscriber, $browserTimeZone, string $source): void {
    if (!$this->settings->isSettingEnabled('collect_subscriber_timezones.enabled')) {
      return;
    }
    $timeZone = SubscriberEntity::sanitizeTimeZone($browserTimeZone);
    // Email link scanners often report UTC wherever the subscriber is
    if ($timeZone === null || $timeZone === 'UTC') {
      return;
    }
    // Tor Browser and Firefox with fingerprinting protection always report Iceland
    if ($timeZone === 'Atlantic/Reykjavik' && !in_array($subscriber->getTimeZone(), [null, $timeZone], true)) {
      return;
    }
    $confidence = $this->getConfidence($source);
    $currentConfidence = (int)$subscriber->getTimeZoneConfidence();
    if ($currentConfidence > $confidence || ($currentConfidence === $confidence && $subscriber->getTimeZone() === $timeZone)) {
      return;
    }

    $subscriber->setTimeZone($timeZone);
    $subscriber->setTimeZoneSource($source);
    $subscriber->setTimeZoneConfidence($confidence);
    $subscriber->setTimeZoneUpdatedAt(Carbon::now()->millisecond(0));
    try {
      $this->subscribersRepository->flush();
    } catch (\Throwable $e) {
      // A missing time zone must not break the checkout
      $this->loggerFactory->getLogger(LoggerFactory::TOPIC_TRACKING)->error(
        'MailPoet couldn’t save the subscriber’s time zone.',
        ['subscriber_id' => $subscriber->getId(), 'error' => $e->getMessage()]
      );
    }
  }

  private function getConfidence(string $source): int {
    switch ($source) {
      // Anyone can type any email at checkout
      case SubscriberEntity::TIME_ZONE_SOURCE_WOOCOMMERCE_CHECKOUT:
        return SubscriberEntity::TIME_ZONE_CONFIDENCE_CHECKOUT;
      // Email security scanners open confirmation links too, so a form the subscriber filled in wins
      case SubscriberEntity::TIME_ZONE_SOURCE_CONFIRMATION_PAGE:
        return SubscriberEntity::TIME_ZONE_CONFIDENCE_CONFIRMATION_PAGE;
      default:
        return SubscriberEntity::TIME_ZONE_CONFIDENCE_BROWSER;
    }
  }
}
