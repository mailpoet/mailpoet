<?php declare(strict_types = 1);

namespace MailPoet\WooCommerce\Integrations;

use MailPoet\Entities\SegmentEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Entities\SubscriberSegmentEntity;
use MailPoet\Subscribers\SubscriberActions;
use MailPoet\Subscribers\SubscribersRepository;
use MailPoet\WP\Functions as WPFunctions;

class AutomateWooHooks {
  const AUTOMATE_WOO_PLUGIN_SLUG = 'automatewoo/automatewoo.php';

  /** @var SubscribersRepository */
  private $subscribersRepository;

  /** @var WPFunctions */
  private $wp;

  public function __construct(
    SubscribersRepository $subscribersRepository,
    WPFunctions $wp
  ) {
    $this->subscribersRepository = $subscribersRepository;
    $this->wp = $wp;
  }

  public function isAutomateWooActive(): bool {
    return $this->wp->isPluginActive(self::AUTOMATE_WOO_PLUGIN_SLUG);
  }

  public function areMethodsAvailable(): bool {
    // method_exists checks guard older AutomateWoo versions that may not ship these methods, even though current stubs declare them.
    // @phpstan-ignore-next-line function.alreadyNarrowedType
    return class_exists('AutomateWoo\Customer_Factory') && method_exists('AutomateWoo\Customer_Factory', 'get_by_email') &&
      // @phpstan-ignore-next-line function.alreadyNarrowedType
      class_exists('AutomateWoo\Customer') && method_exists('AutomateWoo\Customer', 'opt_out');
  }

  /**
   * Separate from areMethodsAvailable() on purpose: that one gates the opt-in after a
   * confirmation, and tightening it would silently switch the opt-in off on an older
   * AutomateWoo. An AutomateWoo without the tracking methods simply does not get consent
   * forwarding.
   */
  public function areTrackingMethodsAvailable(): bool {
    // method_exists checks guard older AutomateWoo versions that may not ship these methods, even though current stubs declare them.
    // @phpstan-ignore-next-line function.alreadyNarrowedType
    return class_exists('AutomateWoo\Customer') && method_exists('AutomateWoo\Customer', 'opt_out_of_tracking') &&
      // @phpstan-ignore-next-line function.alreadyNarrowedType
      method_exists('AutomateWoo\Customer', 'opt_in_to_tracking');
  }

  public function isAutomateWooReady(): bool {
    return $this->isAutomateWooActive() && $this->areMethodsAvailable();
  }

  /**
   * @return \AutomateWoo\Customer|false
   */
  public function getAutomateWooCustomer(string $email, bool $create = false) {
    // AutomateWoo\Customer_Factory::get_by_email() returns false if customer is not found
    // and $create is false
    $customer = \AutomateWoo\Customer_Factory::get_by_email($email, $create);
    return $customer instanceof \AutomateWoo\Customer ? $customer : false;
  }

  public function setup(): void {
    if (!$this->isAutomateWooActive()) {
      return;
    }
    // This runs before AutomateWoo loads its classes (plugins_loaded, priority 8), so these
    // callbacks check that AutomateWoo is ready when they are called.
    $this->wp->addAction('mailpoet_subscription_confirmed', [$this, 'optInConfirmedSubscriber'], 10, 1);
    $this->wp->addAction('mailpoet_segment_subscribed', [$this, 'maybeOptInSubscriber'], 10, 1);
    $this->wp->addAction(SubscriberEntity::HOOK_SUBSCRIBER_TRACKING_CONSENT_CHANGED, [$this, 'syncTrackingConsent'], 10, 3);

    // The status sync is added only when AutomateWoo is already loaded here, which it
    // normally isn't. Running it everywhere would opt out AutomateWoo customers who are
    // not in the WooCommerce Customers list, and AutomateWoo then unsubscribes them in MailPoet.
    if (!$this->isAutomateWooReady()) {
      return;
    }
    $this->wp->addAction(SubscriberEntity::HOOK_SUBSCRIBER_STATUS_CHANGED, [$this, 'syncSubscriber'], 10, 1);
  }

  /**
   * Mirror a MailPoet tracking-consent change onto the AutomateWoo customer.
   *
   * Denied stops AutomateWoo tracking. Granted clears the flag, the way optInSubscriber()
   * reverses optOutSubscriber(); without that, somebody who changed their mind would be
   * permanently untracked in AutomateWoo with no way back from MailPoet. `unknown` is
   * left alone: nobody was asked, and that is not an answer. Anything else is a value
   * this plugin never writes, and is left alone too.
   */
  public function syncTrackingConsent(int $subscriberId, string $oldConsent, string $newConsent): void {
    if (!$this->isAutomateWooReady() || !$this->areTrackingMethodsAvailable()) {
      return;
    }

    if ($newConsent === SubscriberEntity::TRACKING_CONSENT_UNKNOWN || $newConsent === $oldConsent) {
      return;
    }

    $subscriber = $this->subscribersRepository->findOneById($subscriberId);
    if (!$subscriber || !$subscriber->getEmail()) {
      return;
    }

    $automateWooCustomer = $this->getAutomateWooCustomer($subscriber->getEmail());
    if (!$automateWooCustomer) {
      return;
    }

    // Explicit values only, failing closed on anything unrecognised, the same way
    // TrackingConsentController::isTrackingAllowed() does. Clearing an opt-out is the
    // consequential direction, so it needs a real `granted`, not just "not denied".
    if ($newConsent === SubscriberEntity::TRACKING_CONSENT_DENIED) {
      $automateWooCustomer->opt_out_of_tracking();
    } elseif ($newConsent === SubscriberEntity::TRACKING_CONSENT_GRANTED) {
      $automateWooCustomer->opt_in_to_tracking();
    }
  }

  public function optOutSubscriber($subscriber): void {
    if (!$this->isAutomateWooReady() || !$subscriber) {
      return;
    }

    $automateWooCustomer = $this->getAutomateWooCustomer($subscriber->getEmail());
    if (!$automateWooCustomer) {
      return;
    }

    $automateWooCustomer->opt_out();
  }

  public function optInSubscriber($subscriber, bool $createCustomer = false): void {
    if (!$this->isAutomateWooReady() || !$subscriber) {
      return;
    }

    $automateWooCustomer = $this->getAutomateWooCustomer($subscriber->getEmail());
    if (!$automateWooCustomer && $createCustomer) {
      $automateWooCustomer = $this->getAutomateWooCustomer($subscriber->getEmail(), true);
      // syncTrackingConsent() had no customer to update when the subscriber denied tracking.
      // An existing customer is left alone, they can change the choice in AutomateWoo.
      if (
        $automateWooCustomer
        && $subscriber->getTrackingConsent() === SubscriberEntity::TRACKING_CONSENT_DENIED
        && $this->areTrackingMethodsAvailable()
      ) {
        $automateWooCustomer->opt_out_of_tracking();
      }
    }
    if (!$automateWooCustomer) {
      return;
    }

    $automateWooCustomer->opt_in();
  }

  public function syncSubscriber(int $subscriberId): void {
    $subscriber = $this->subscribersRepository->findOneById($subscriberId);
    if (!$subscriber || !$subscriber->getEmail()) {
      return;
    }

    if ($this->isWooCommerceSubscribed($subscriber)) {
      $this->optInSubscriber($subscriber);
    } else {
      $this->optOutSubscriber($subscriber);
    }
  }

  /**
   * Opt in the AutomateWoo customer once the subscriber confirms their subscription.
   * The checkout leaves AutomateWoo's own confirmation out when MailPoet sends one.
   */
  public function optInConfirmedSubscriber(SubscriberEntity $subscriber): void {
    if ($this->isWooCommerceSubscribed($subscriber)) {
      // The checkout didn't pass the opt-in to AutomateWoo, so it may have no customer yet
      $this->optInSubscriber($subscriber, true);
    }
  }

  /**
   * Opt in the AutomateWoo customer when a subscriber confirms the WooCommerce Customers
   * list they had left. Lists wait in the unconfirmed data until then. The list can also be
   * added without a confirmation, for example at checkout, and AutomateWoo then confirms
   * the address itself.
   */
  public function maybeOptInSubscriber(SubscriberSegmentEntity $subscriberSegment) {
    $segment = $subscriberSegment->getSegment();
    $subscriber = $subscriberSegment->getSubscriber();
    if (!$segment || !$subscriber || $segment->getType() !== SegmentEntity::TYPE_WC_USERS) {
      return;
    }
    $unconfirmedData = json_decode((string)$subscriber->getUnconfirmedData(), true);
    $segmentIdsToConfirm = is_array($unconfirmedData) ? SubscriberActions::readSegmentIdsToConfirm($unconfirmedData) : [];
    if (in_array((int)$segment->getId(), $segmentIdsToConfirm, true)) {
      $this->optInSubscriber($subscriber, true);
    }
  }

  private function isWooCommerceSubscribed(SubscriberEntity $subscriber) {
    return $subscriber->getStatus() === SubscriberEntity::STATUS_SUBSCRIBED
      && $this->subscribersRepository->getWooCommerceSegmentSubscriber($subscriber->getEmail());
  }
}
