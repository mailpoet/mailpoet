<?php declare(strict_types = 1);

namespace MailPoet\WooCommerce;

use MailPoet\Entities\SegmentEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Entities\SubscriberSegmentEntity;
use MailPoet\Segments\SegmentsRepository;
use MailPoet\Segments\WP;
use MailPoet\Settings\SettingsController;
use MailPoet\Subscribers\ConfirmationEmailMailer;
use MailPoet\Subscribers\Source;
use MailPoet\Subscribers\SubscriberActions;
use MailPoet\Subscribers\SubscribersRepository;
use MailPoet\WP\Functions as WPFunctions;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * @group woo
 */
class SubscriptionTest extends \MailPoetTest {
  public $originalSettings;
  /** @var int */
  private $orderId;

  /** @var Subscription */
  private $subscription;

  /** @var SettingsController */
  private $settings;

  /** @var SegmentEntity */
  private $wcSegment;

  /** @var SubscriberEntity */
  private $subscriber;

  /** @var ConfirmationEmailMailer & MockObject */
  private $confirmationEmailMailer;

  /** @var WP */
  private $wp;

  /** @var SubscribersRepository */
  private $subscribersRepository;

  /** @var SegmentsRepository */
  private $segmentsRepository;

  public function _before() {
    $this->orderId = 123; // dummy
    $this->settings = SettingsController::getInstance();
    $this->subscribersRepository = $this->diContainer->get(SubscribersRepository::class);
    $this->segmentsRepository = $this->diContainer->get(SegmentsRepository::class);
    $this->confirmationEmailMailer = $this->createMock(ConfirmationEmailMailer::class);
    $this->subscription = $this->getServiceWithOverrides(
      Subscription::class,
      ['confirmationEmailMailer' => $this->confirmationEmailMailer]
    );
    $this->wcSegment = $this->segmentsRepository->getWooCommerceSegment();
    $this->wp = $this->diContainer->get(WP::class);

    $subscriber = new SubscriberEntity();
    $subscriber->setEmail('john.doe@example.com');
    $subscriber->setFirstName('John');
    $subscriber->setLastName('Doe');
    $subscriber->setIsWoocommerceUser(true);
    $subscriber->setStatus(SubscriberEntity::STATUS_SUBSCRIBED);
    $this->subscribersRepository->persist($subscriber);
    $this->subscribersRepository->flush();
    $this->subscriber = $subscriber;
    // back up settings
    $this->originalSettings = $this->settings->get('woocommerce');
  }

  public function testItDisplaysAnUncheckedCheckboxIfCurrentUserIsSubscribed() {
    $this->wp->synchronizeUsers();
    $wpUsers = get_users();
    wp_set_current_user($wpUsers[0]->ID);
    $subscriber = $this->subscribersRepository->getCurrentWPUser();
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $this->subscribeToSegment($subscriber, $this->wcSegment);
    verify($this->getRenderedOptinField())->stringNotContainsString('checked');
  }

  public function testItDisplaysAnUncheckedCheckboxIfCurrentUserIsNotSubscribed() {
    $this->wp->synchronizeUsers();
    $wpUsers = get_users();
    wp_set_current_user($wpUsers[0]->ID);
    $subscriber = $this->subscribersRepository->getCurrentWPUser();
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $this->unsubscribeToSegment($subscriber, $this->wcSegment);
    verify($this->getRenderedOptinField())->stringNotContainsString('checked');
  }

  public function testItDisplaysAnUncheckedCheckboxIfCurrentUserIsNotLoggedIn() {
    wp_set_current_user(0);
    verify($this->getRenderedOptinField())->stringNotContainsString('checked');
  }

  public function testItDisplaysCheckboxOptinMessageFromSettings() {
    $newMessage = 'This is a test message.';
    $this->settings->set(Subscription::OPTIN_MESSAGE_SETTING_NAME, $newMessage);
    verify($this->getRenderedOptinField())->stringContainsString($newMessage);
  }

  public function testItsTemplateCanBeOverriddenByAHook() {
    $newTemplate = 'This is a new template';
    add_filter(
      'mailpoet_woocommerce_checkout_optin_template',
      function ($template, $inputName, $checked, $labelString) use ($newTemplate) {
        return $newTemplate . $inputName . $checked . $labelString;
      },
      10,
      4
    );
    $result = $this->getRenderedOptinField();
    verify($result)->stringContainsString($newTemplate);
    verify($result)->stringContainsString(Subscription::CHECKOUT_OPTIN_INPUT_NAME);
  }

  public function testItDoesNotTryToSubscribeIfThereIsNoEmailInOrderData() {
    $data = [];
    $subscribed = $this->subscription->subscribeOnCheckout($this->orderId, $data);
    verify($subscribed)->equals(null);
  }

  public function testItDoesNotTryToSubscribeIfSubscriberWithTheEmailWasNotSynced() {
    // non-existent
    $data['billing_email'] = 'non-existent-subscriber@example.com';
    $subscribed = $this->subscription->subscribeOnCheckout($this->orderId, $data);
    verify($subscribed)->equals(null);
    // not a WooCommerce user
    $this->subscriber->setIsWoocommerceUser(false);
    $this->subscribersRepository->flush();
    $data['billing_email'] = $this->subscriber->getEmail();
    $subscribed = $this->subscription->subscribeOnCheckout($this->orderId, $data);
    verify($subscribed)->equals(null);
  }

  public function testItPrintsTheTimeZoneFieldOnlyWhenCollectionIsOn() {
    ob_start();
    $this->subscription->renderTimeZoneField();
    verify((string)ob_get_clean())->stringContainsString('name="mailpoet_subscriber_timezone"');

    $this->settings->set('collect_subscriber_timezones.enabled', '');
    ob_start();
    $this->subscription->renderTimeZoneField();
    $this->assertSame('', ob_get_clean());
  }

  public function testItSavesTheTimeZoneFromCheckout() {
    $_POST[SubscriberEntity::TIME_ZONE_FIELD_NAME] = 'Asia/Tokyo';
    $this->subscription->subscribeOnCheckout($this->orderId, ['billing_email' => $this->subscriber->getEmail()]);
    unset($_POST[SubscriberEntity::TIME_ZONE_FIELD_NAME]);

    $this->entityManager->refresh($this->subscriber);
    verify($this->subscriber->getTimeZone())->equals('Asia/Tokyo');
    verify($this->subscriber->getTimeZoneSource())->equals(SubscriberEntity::TIME_ZONE_SOURCE_WOOCOMMERCE_CHECKOUT);
  }

  public function testItKeepsSubscribedStatusWhenOptinIsDisabledAndSignUpConfirmationIsEnabled() {
    $this->subscriber->setStatus(SubscriberEntity::STATUS_SUBSCRIBED);
    $this->subscribeToSegment($this->subscriber, $this->wcSegment);
    $this->entityManager->refresh($this->subscriber);
    $subscribedSegments = $this->subscriber->getSegments();
    verify($subscribedSegments)->arrayCount(1);

    $this->settings->set(Subscription::OPTIN_ENABLED_SETTING_NAME, false);
    $this->settings->set('signup_confirmation', ['enabled' => true]);
    $data['billing_email'] = $this->subscriber->getEmail();

    $subscribedInWooSegment = $this->subscription->subscribeOnCheckout($this->orderId, $data);
    verify($subscribedInWooSegment)->equals(false);

    $this->entityManager->refresh($this->subscriber);
    $subscribedSegments = $this->subscriber->getSegments();
    verify($subscribedSegments)->arrayCount(1);
    verify($this->subscriber->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
  }

  public function testItIgnoresTheCheckboxWhenOptinIsDisabled() {
    $this->settings->set('signup_confirmation', ['enabled' => false]);
    $this->subscriber->setStatus(SubscriberEntity::STATUS_UNSUBSCRIBED);
    $this->subscribersRepository->flush();

    $this->settings->set(Subscription::OPTIN_ENABLED_SETTING_NAME, false);
    $_POST[Subscription::CHECKOUT_OPTIN_INPUT_NAME] = 'on';
    $data['billing_email'] = $this->subscriber->getEmail();

    $subscribed = $this->subscription->subscribeOnCheckout($this->orderId, $data);
    unset($_POST[Subscription::CHECKOUT_OPTIN_INPUT_NAME]);

    verify($subscribed)->equals(false);
    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneById($this->subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);
    verify($subscriber->getSegments())->arrayCount(0);
  }

  public function testItDoesNotPassTheCheckboxToAutomateWooWhenOptinIsDisabled() {
    $this->settings->set(Subscription::OPTIN_ENABLED_SETTING_NAME, false);
    $_POST[Subscription::CHECKOUT_OPTIN_INPUT_NAME] = 'on';

    $this->getSubscriptionWithAutomateWoo()->subscribeOnCheckout($this->orderId, []);
    $automateWooOptin = $_POST['automatewoo_optin'] ?? null;
    unset($_POST[Subscription::CHECKOUT_OPTIN_INPUT_NAME], $_POST['automatewoo_optin']);

    verify($automateWooOptin)->null();
  }

  public function testItPassesTheCheckboxToAutomateWooWhenOptinIsEnabled() {
    $this->settings->set(Subscription::OPTIN_ENABLED_SETTING_NAME, true);
    $_POST[Subscription::CHECKOUT_OPTIN_INPUT_NAME] = 'on';

    $this->getSubscriptionWithAutomateWoo()->subscribeOnCheckout($this->orderId, []);
    $automateWooOptin = $_POST['automatewoo_optin'] ?? null;
    unset($_POST[Subscription::CHECKOUT_OPTIN_INPUT_NAME], $_POST['automatewoo_optin']);

    verify($automateWooOptin)->equals('On');
  }

  public function testItDoesNotPassTheCheckboxToAutomateWooWhenMailPoetAsksForConfirmation() {
    $this->settings->set('signup_confirmation', ['enabled' => true]);
    $this->confirmationEmailMailer->method('sendConfirmationEmailOnce')->willReturn(true);
    $this->settings->set(Subscription::OPTIN_ENABLED_SETTING_NAME, true);
    $this->subscriber->setStatus(SubscriberEntity::STATUS_UNSUBSCRIBED);
    $this->subscribersRepository->flush();
    $_POST[Subscription::CHECKOUT_OPTIN_INPUT_NAME] = 'on';

    $this->getSubscriptionWithAutomateWoo()->subscribeOnCheckout($this->orderId, ['billing_email' => $this->subscriber->getEmail()]);
    $automateWooOptin = $_POST['automatewoo_optin'] ?? null;
    unset($_POST[Subscription::CHECKOUT_OPTIN_INPUT_NAME], $_POST['automatewoo_optin']);

    verify($this->subscriber->getStatus())->equals(SubscriberEntity::STATUS_UNCONFIRMED);
    verify($automateWooOptin)->null();
  }

  public function testItPassesTheCheckboxToAutomateWooWhenTheOrderBelongsToAnAccountWithAnotherEmail() {
    // AutomateWoo opts in the account, MailPoet's confirmation goes to the billing email
    $this->settings->set('signup_confirmation', ['enabled' => true]);
    $this->settings->set(Subscription::OPTIN_ENABLED_SETTING_NAME, true);
    $this->confirmationEmailMailer->method('sendConfirmationEmailOnce')->willReturn(true);
    $this->subscriber->setStatus(SubscriberEntity::STATUS_UNSUBSCRIBED);
    $this->subscribersRepository->flush();
    $order = $this->tester->createWooCommerceOrder(['billing_email' => $this->subscriber->getEmail()]);
    $order->set_customer_id($this->tester->createCustomer('account@example.com'));
    $order->save();
    $_POST[Subscription::CHECKOUT_OPTIN_INPUT_NAME] = 'on';

    $this->getSubscriptionWithAutomateWoo()->subscribeOnCheckout($order->get_id(), ['billing_email' => $this->subscriber->getEmail()]);
    $automateWooOptin = $_POST['automatewoo_optin'] ?? null;
    unset($_POST[Subscription::CHECKOUT_OPTIN_INPUT_NAME], $_POST['automatewoo_optin']);

    verify($this->subscriber->getStatus())->equals(SubscriberEntity::STATUS_UNCONFIRMED);
    verify($automateWooOptin)->equals('On');
  }

  public function testItForgetsAnEarlierConfirmationInTheSameProcess() {
    $this->settings->set('signup_confirmation', ['enabled' => true]);
    $this->confirmationEmailMailer->method('sendConfirmationEmailOnce')->willReturn(true);
    $this->subscriber->setStatus(SubscriberEntity::STATUS_UNSUBSCRIBED);
    $this->subscribersRepository->flush();
    $this->subscription->handleSubscriberOptin($this->subscriber, true);
    verify($this->subscription->shouldPassOptinToAutomateWoo($this->subscriber, null))->false();

    $this->settings->set('signup_confirmation', ['enabled' => false]);
    $this->subscription->handleSubscriberOptin($this->subscriber, true);
    verify($this->subscription->shouldPassOptinToAutomateWoo($this->subscriber, null))->true();
  }

  public function testItPassesTheCheckboxToAutomateWooWhenMailPoetCouldNotSendTheConfirmation() {
    // For example after the confirmation email limit: the customer still gets AutomateWoo's
    $this->settings->set('signup_confirmation', ['enabled' => true]);
    $this->settings->set(Subscription::OPTIN_ENABLED_SETTING_NAME, true);
    $this->confirmationEmailMailer->method('sendConfirmationEmailOnce')->willReturn(false);
    $this->subscriber->setStatus(SubscriberEntity::STATUS_UNSUBSCRIBED);
    $this->subscribersRepository->flush();
    $_POST[Subscription::CHECKOUT_OPTIN_INPUT_NAME] = 'on';

    $this->getSubscriptionWithAutomateWoo()->subscribeOnCheckout($this->orderId, ['billing_email' => $this->subscriber->getEmail()]);
    $automateWooOptin = $_POST['automatewoo_optin'] ?? null;
    unset($_POST[Subscription::CHECKOUT_OPTIN_INPUT_NAME], $_POST['automatewoo_optin']);

    verify($this->subscriber->getStatus())->equals(SubscriberEntity::STATUS_UNCONFIRMED);
    verify($automateWooOptin)->equals('On');
  }

  public function testItDoesNotPassTheCheckboxToAutomateWooWhenTheCustomersListTheyLeftWaitsForConfirmation() {
    $this->settings->set('signup_confirmation', ['enabled' => true]);
    $this->settings->set(Subscription::OPTIN_ENABLED_SETTING_NAME, true);
    $this->confirmationEmailMailer->method('sendConfirmationEmailOnce')->willReturn(true);
    $this->unsubscribeToSegment($this->subscriber, $this->wcSegment);
    $this->entityManager->refresh($this->subscriber);
    $_POST[Subscription::CHECKOUT_OPTIN_INPUT_NAME] = 'on';

    $this->getSubscriptionWithAutomateWoo()->subscribeOnCheckout($this->orderId, ['billing_email' => $this->subscriber->getEmail()]);
    $automateWooOptin = $_POST['automatewoo_optin'] ?? null;
    unset($_POST[Subscription::CHECKOUT_OPTIN_INPUT_NAME], $_POST['automatewoo_optin']);

    verify($automateWooOptin)->null();
  }

  public function testItPassesTheCheckboxToAutomateWooWhenOnlyAnotherListWaitsForConfirmation() {
    // Confirming that list doesn't touch the WooCommerce Customers list, so AutomateWoo wouldn't hear about it
    $this->settings->set('signup_confirmation', ['enabled' => true]);
    $this->settings->set(Subscription::OPTIN_ENABLED_SETTING_NAME, true);
    $this->confirmationEmailMailer->method('sendConfirmationEmailOnce')->willReturn(true);
    $newSegment = $this->segmentsRepository->createOrUpdate('Events');
    $this->settings->set(Subscription::OPTIN_SEGMENTS_SETTING_NAME, [$newSegment->getId()]);
    $this->subscribeToSegment($this->subscriber, $this->wcSegment);
    $_POST[Subscription::CHECKOUT_OPTIN_INPUT_NAME] = 'on';

    $this->getSubscriptionWithAutomateWoo()->subscribeOnCheckout($this->orderId, ['billing_email' => $this->subscriber->getEmail()]);
    $automateWooOptin = $_POST['automatewoo_optin'] ?? null;
    unset($_POST[Subscription::CHECKOUT_OPTIN_INPUT_NAME], $_POST['automatewoo_optin']);

    verify($automateWooOptin)->equals('On');
  }

  public function testItDoesNotUnsubscribesIfCheckboxIsNotChecked() {
    $this->subscribeToSegment($this->subscriber, $this->wcSegment);
    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneById($this->subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscribedSegments = $subscriber->getSegments();
    verify($subscribedSegments)->arrayCount(1);

    $this->settings->set(Subscription::OPTIN_ENABLED_SETTING_NAME, true);
    $_POST[Subscription::CHECKOUT_OPTIN_PRESENCE_CHECK_INPUT_NAME] = 1;
    $data['billing_email'] = $this->subscriber->getEmail();
    $subscribed = $this->subscription->subscribeOnCheckout($this->orderId, $data);
    verify($subscribed)->equals(false);

    $subscribedSegments = $this->subscriber->getSegments();
    verify($subscribedSegments)->arrayCount(0);

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneById($this->subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
  }

  public function testItSubscribesIfCheckboxIsChecked() {
    // double opt-in disabled, no email
    $this->settings->set('signup_confirmation', ['enabled' => false]);
    $this->confirmationEmailMailer
      ->expects($this->never())
      ->method('sendConfirmationEmail');

    $this->subscriber->setStatus(SubscriberEntity::STATUS_UNSUBSCRIBED);
    $this->subscribersRepository->flush();

    $subscribedSegments = $this->subscriber->getSegments();
    verify($subscribedSegments)->arrayCount(0);

    // extra segment to subscribe to
    $segment = $this->segmentsRepository->createOrUpdate('some name', 'some description');
    $this->settings->set(Subscription::OPTIN_SEGMENTS_SETTING_NAME, [$segment->getId()]);

    $this->settings->set(Subscription::OPTIN_ENABLED_SETTING_NAME, true);
    $_POST[Subscription::CHECKOUT_OPTIN_INPUT_NAME] = 'on';
    $_POST[Subscription::CHECKOUT_OPTIN_PRESENCE_CHECK_INPUT_NAME] = 1;
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $data['billing_email'] = $this->subscriber->getEmail();

    $subscribed = $this->subscription->subscribeOnCheckout($this->orderId, $data);

    verify($subscribed)->equals(true);
    unset($_POST[Subscription::CHECKOUT_OPTIN_INPUT_NAME]);

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneById($this->subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscribedSegments = $subscriber->getSegments()->toArray();
    verify($subscribedSegments)->arrayCount(2);

    $subscribedSegmentIds = array_map(function (SegmentEntity $segment): int {
      return (int)$segment->getId();
    }, $subscribedSegments);
    verify(in_array($this->wcSegment->getId(), $subscribedSegmentIds))->true();
    verify(in_array($segment->getId(), $subscribedSegmentIds))->true();

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneById($this->subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getSource())->equals(Source::WOOCOMMERCE_CHECKOUT);
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
    verify($subscriber->getConfirmedIp())->notEmpty();
    verify($subscriber->getConfirmedAt())->notEmpty();
  }

  public function testItSendsConfirmationEmail() {
    // double opt-in enabled
    $this->settings->set('signup_confirmation', ['enabled' => true]);
    $this->confirmationEmailMailer
      ->expects($this->once())
      ->method('sendConfirmationEmailOnce')
      ->with($this->isInstanceOf(SubscriberEntity::class), null, null, true);

    $this->subscriber->setStatus(SubscriberEntity::STATUS_UNSUBSCRIBED);
    $this->subscribersRepository->flush();

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneById($this->subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscribedSegments = $subscriber->getSegments();
    verify($subscribedSegments)->arrayCount(0);

    $this->settings->set(Subscription::OPTIN_ENABLED_SETTING_NAME, true);
    $_POST[Subscription::CHECKOUT_OPTIN_INPUT_NAME] = 'on';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $data['billing_email'] = $this->subscriber->getEmail();

    $subscribed = $this->subscription->subscribeOnCheckout($this->orderId, $data);

    verify($subscribed)->equals(true);
    unset($_POST[Subscription::CHECKOUT_OPTIN_INPUT_NAME]);

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneById($this->subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscribedSegments = $subscriber->getSegments();
    verify($subscribedSegments)->arrayCount(1);

    $subscriber = $this->subscribersRepository->findOneById($this->subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getSource())->equals(Source::WOOCOMMERCE_CHECKOUT);
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_UNCONFIRMED);
  }

  public function testItAsksSubscribedCustomerToConfirmOptInListsTheyAreNotIn(): void {
    $this->settings->set('signup_confirmation', ['enabled' => true]);
    $leftSegment = $this->segmentsRepository->createOrUpdate('Weekly digest');
    $newSegment = $this->segmentsRepository->createOrUpdate('Events');
    $newSegment->setConfirmationEmailId(42);
    $newSegment->setConfirmationPageId(7);
    $this->entityManager->flush();
    $this->unsubscribeToSegment($this->subscriber, $leftSegment);
    $this->entityManager->refresh($this->subscriber);
    $this->confirmationEmailMailer
      ->expects($this->once())
      ->method('sendConfirmationEmailOnce')
      ->with($this->isInstanceOf(SubscriberEntity::class), 42, 7, true);

    $this->settings->set(Subscription::OPTIN_SEGMENTS_SETTING_NAME, [$leftSegment->getId(), $newSegment->getId()]);
    $this->settings->set(Subscription::OPTIN_ENABLED_SETTING_NAME, true);
    $_POST[Subscription::CHECKOUT_OPTIN_INPUT_NAME] = 'on';
    $data['billing_email'] = $this->subscriber->getEmail();

    $subscribed = $this->subscription->subscribeOnCheckout($this->orderId, $data);
    unset($_POST[Subscription::CHECKOUT_OPTIN_INPUT_NAME]);

    verify($subscribed)->equals(true);
    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneById($this->subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
    $statuses = [];
    foreach ($subscriber->getSubscriberSegments() as $subscriberSegment) {
      $segment = $subscriberSegment->getSegment();
      $this->assertInstanceOf(SegmentEntity::class, $segment);
      $statuses[(int)$segment->getId()] = $subscriberSegment->getStatus();
    }
    verify($statuses)->equals([
      $leftSegment->getId() => SubscriberEntity::STATUS_UNSUBSCRIBED,
      $this->wcSegment->getId() => SubscriberEntity::STATUS_SUBSCRIBED,
    ]);
    verify(json_decode((string)$subscriber->getUnconfirmedData(), true))->equals([
      SubscriberActions::SEGMENTS_TO_CONFIRM => [$leftSegment->getId(), $newSegment->getId()],
    ]);
  }

  public function testItAsksSubscribedCustomerToConfirmCustomersListTheyLeft(): void {
    $this->settings->set('signup_confirmation', ['enabled' => true]);
    $newSegment = $this->segmentsRepository->createOrUpdate('Events');
    $newSegment->setConfirmationEmailId(42);
    $newSegment->setConfirmationPageId(7);
    $this->entityManager->flush();
    $this->unsubscribeToSegment($this->subscriber, $this->wcSegment);
    $this->entityManager->refresh($this->subscriber);
    $this->confirmationEmailMailer
      ->expects($this->once())
      ->method('sendConfirmationEmailOnce')
      ->with($this->isInstanceOf(SubscriberEntity::class), 42, 7, true);

    $this->settings->set(Subscription::OPTIN_SEGMENTS_SETTING_NAME, [$newSegment->getId()]);
    $this->subscription->handleSubscriberOptin($this->subscriber, true);

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneById($this->subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getSegments()->count())->equals(1);
    $subscriberSegment = $subscriber->getSubscriberSegments()->first();
    $this->assertInstanceOf(SubscriberSegmentEntity::class, $subscriberSegment);
    verify($subscriberSegment->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);
    verify(json_decode((string)$subscriber->getUnconfirmedData(), true))->equals([
      SubscriberActions::SEGMENTS_TO_CONFIRM => [$this->wcSegment->getId(), $newSegment->getId()],
    ]);
  }

  private function subscribeToSegment(SubscriberEntity $subscriber, SegmentEntity $segment): void {
    $subscriberSegment = new SubscriberSegmentEntity($segment, $subscriber, SubscriberEntity::STATUS_SUBSCRIBED);
    $this->entityManager->persist($subscriberSegment);
    $this->entityManager->flush();
  }

  private function unsubscribeToSegment(SubscriberEntity $subscriber, SegmentEntity $segment): void {
    $subscriberSegment = new SubscriberSegmentEntity($segment, $subscriber, SubscriberEntity::STATUS_UNSUBSCRIBED);
    $this->entityManager->persist($subscriberSegment);
    $this->entityManager->flush();
  }

  private function getRenderedOptinField() {
    ob_start();
    $this->subscription->extendWooCommerceCheckoutForm();
    $result = ob_get_clean();
    return $result;
  }

  private function getSubscriptionWithAutomateWoo(): Subscription {
    return $this->getServiceWithOverrides(Subscription::class, [
      'confirmationEmailMailer' => $this->confirmationEmailMailer,
      'wp' => $this->make(WPFunctions::class, ['isPluginActive' => true]),
    ]);
  }
}
