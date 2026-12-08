<?php declare(strict_types = 1);

namespace MailPoet\Statistics\Track;

use MailPoet\Entities\SubscriberEntity;
use MailPoet\Settings\TrackingConfig;
use MailPoet\Subscribers\SubscribersRepository;
use MailPoet\Subscribers\TrackingConsentController;
use MailPoet\WP\Functions as WPFunctions;

class SubscriberHandler {
  /** @var SubscriberCookie */
  private $subscriberCookie;

  /** @var SubscribersRepository */
  private $subscribersRepository;

  /** @var TrackingConfig */
  private $trackingConfig;

  /** @var WPFunctions */
  private $wp;

  /** @var TrackingConsentController */
  private $trackingConsentController;

  public function __construct(
    SubscriberCookie $subscriberCookie,
    SubscribersRepository $subscribersRepository,
    TrackingConfig $trackingConfig,
    WPFunctions $wp,
    TrackingConsentController $trackingConsentController
  ) {
    $this->subscriberCookie = $subscriberCookie;
    $this->subscribersRepository = $subscribersRepository;
    $this->trackingConfig = $trackingConfig;
    $this->wp = $wp;
    $this->trackingConsentController = $trackingConsentController;
  }

  public function identifyByLogin(?string $login): void {
    if (is_null($login)) {
      return;
    }

    if (!$this->trackingConfig->isCookieTrackingEnabled()) {
      return;
    }

    $wpUser = $this->wp->getUserBy('login', $login);
    if ($wpUser) {
      $this->identifyByEmail($wpUser->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    }
  }

  public function identifyByEmail(string $email): void {
    if (!$this->trackingConfig->isCookieTrackingEnabled()) {
      return;
    }

    $subscriber = $this->subscribersRepository->findOneBy(['email' => $email]);
    if (
      $subscriber
      && $subscriber->getStatus() === SubscriberEntity::STATUS_SUBSCRIBED
      && $this->trackingConsentController->isTrackingAllowed($subscriber)
    ) {
      $this->setCookieBySubscriber($subscriber);
    } else {
      // Someone else may have used this browser before, their cookie must not stay
      // and attribute this visitor's activity to them
      $this->subscriberCookie->unsetSubscriberId();
    }
  }

  private function setCookieBySubscriber(SubscriberEntity $subscriber): void {
    $subscriberId = $subscriber->getId();
    if ($subscriberId) {
      $this->subscriberCookie->setSubscriberId($subscriberId);
    }
  }
}
