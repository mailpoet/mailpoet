<?php declare(strict_types = 1);

namespace MailPoet\Test\Segments;

use MailPoet\Config\Env;
use MailPoet\Entities\SegmentEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Entities\SubscriberSegmentEntity;
use MailPoet\Segments\SegmentsRepository;
use MailPoet\Segments\SubscribersFinder;
use MailPoet\Segments\WooCommerce as WooCommerceSegment;
use MailPoet\Settings\SettingsController;
use MailPoet\Subscribers\SegmentsCountRecalculator;
use MailPoet\Subscribers\Source;
use MailPoet\Subscribers\SubscriberSegmentRepository;
use MailPoet\Subscribers\SubscribersRepository;
use MailPoet\Subscribers\WPUserSubscriberLink;
use MailPoet\WooCommerce\Helper as WooCommerceHelper;
use MailPoet\WP\Functions as WPFunctions;
use MailPoetVendor\Carbon\Carbon;

require_once('WPTestUser.php');

/**
 * @group woo
 */
class WooCommerceTest extends \MailPoetTest {
  /** @var bool */
  public $customerRoleAdded = false;

  /** @var string[] */
  private $userEmails = [];

  /** @var WooCommerceSegment */
  private $wooCommerceSegment;

  /** @var SettingsController */
  private $settings;

  /** @var SubscribersRepository */
  private $subscribersRepository;

  /** @var SegmentsRepository */
  private $segmentsRepository;

  /** @var SubscriberSegmentRepository */
  private $subscriberSegmentsRepository;

  public function _before(): void {
    $this->subscribersRepository = $this->diContainer->get(SubscribersRepository::class);
    $this->segmentsRepository = $this->diContainer->get(SegmentsRepository::class);
    $this->subscriberSegmentsRepository = $this->diContainer->get(SubscriberSegmentRepository::class);
    $this->wooCommerceSegment = $this->diContainer->get(WooCommerceSegment::class);
    $this->settings = $this->diContainer->get(SettingsController::class);
    $this->cleanData();
    $this->addCustomerRole();
  }

  public function testItSynchronizesNewRegisteredCustomer(): void {
    $firstName = 'Test First';
    $lastName = 'Test Last';
    $user = $this->insertRegisteredCustomerWithOrder(null, ['first_name' => $firstName, 'last_name' => $lastName]);
    $this->createSubscriber(
      'Mike',
      'Mike',
      $user->user_email, // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      SubscriberEntity::STATUS_SUBSCRIBED,
      $user->ID,
      Source::WORDPRESS_USER
    );
    $hook = 'woocommerce_new_customer';
    $this->wooCommerceSegment->synchronizeRegisteredCustomer($user->ID, $hook);
    $subscriber = $this->findWCSubscriberByWpUserId($user->ID);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber)->notEmpty();
    verify($subscriber->getEmail())->equals($user->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($subscriber->getFirstName())->equals($firstName);
    verify($subscriber->getLastName())->equals($lastName);
    verify($subscriber->getIsWoocommerceUser())->equals(true);
    verify($subscriber->getSource())->equals(Source::WOOCOMMERCE_USER);
    verify($subscriber->getDeletedAt())->equals(null);
  }

  public function testItKeepsNamesOfSubscriberWithUnconfirmedLinkWhenSynchronizingCustomer(): void {
    $user = $this->insertRegisteredCustomerWithOrder(null, ['first_name' => 'Test First', 'last_name' => 'Test Last']);
    $this->createSubscriber(
      'Mike',
      'Mike',
      $user->user_email, // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      SubscriberEntity::STATUS_SUBSCRIBED,
      $user->ID,
      Source::WORDPRESS_USER
    );
    $this->diContainer->get(WPUserSubscriberLink::class)->markUnconfirmed($user->ID, $user->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps

    $this->wooCommerceSegment->synchronizeRegisteredCustomer($user->ID, 'woocommerce_update_customer');

    $subscriber = $this->findWCSubscriberByWpUserId($user->ID);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getFirstName())->equals('Mike');
    verify($subscriber->getLastName())->equals('Mike');
  }

  public function testItKeepsSubscriberOfUnconfirmedLinkAfterTheCustomerIsDeleted(): void {
    $user = $this->insertRegisteredCustomer();
    $subscriber = $this->createSubscriber(
      'Earlier',
      'Subscriber',
      $user->user_email, // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      SubscriberEntity::STATUS_UNSUBSCRIBED,
      $user->ID,
      Source::FORM
    );
    $this->diContainer->get(WPUserSubscriberLink::class)->markUnconfirmed($user->ID, $user->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $this->wooCommerceSegment->synchronizeRegisteredCustomer($user->ID, 'woocommerce_new_customer');

    $this->tester->deleteWordPressUser($user->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $this->synchronizeAllCustomers();

    $this->entityManager->clear();
    $kept = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $kept);
    verify($kept->getWpUserId())->null();
    verify($kept->getIsWoocommerceUser())->false();
    verify($kept->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);
    verify($kept->getSource())->equals(Source::FORM);
    verify($kept->getDeletedAt())->null();
  }

  /**
   * @dataProvider providerSourcesOfSubscriberWithUnconfirmedLink
   */
  public function testItKeepsSourceOfSubscriberWithUnconfirmedLinkWhenSynchronizingNewCustomer(string $source, string $expectedSource): void {
    $user = $this->insertRegisteredCustomer();
    $this->createSubscriber(
      'Earlier',
      'Subscriber',
      $user->user_email, // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      SubscriberEntity::STATUS_SUBSCRIBED,
      $user->ID,
      $source
    );
    $this->diContainer->get(WPUserSubscriberLink::class)->markUnconfirmed($user->ID, $user->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps

    $this->wooCommerceSegment->synchronizeRegisteredCustomer($user->ID, 'woocommerce_new_customer');

    $subscriber = $this->findWCSubscriberByWpUserId($user->ID);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getIsWoocommerceUser())->true();
    verify($subscriber->getSource())->equals($expectedSource);
  }

  /**
   * @dataProvider providerSourcesOfSubscriberWithUnconfirmedLink
   */
  public function testItKeepsSourceOfSubscriberWithUnconfirmedLinkWhenSynchronizingAllCustomers(string $source, string $expectedSource): void {
    $user = $this->insertRegisteredCustomer();
    $subscriber = $this->createSubscriber(
      'Earlier',
      'Subscriber',
      $user->user_email, // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      SubscriberEntity::STATUS_SUBSCRIBED,
      $user->ID,
      $source
    );
    $this->diContainer->get(WPUserSubscriberLink::class)->markUnconfirmed($user->ID, $user->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps

    $this->synchronizeAllCustomers();

    $this->entityManager->clear();
    $synchronized = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $synchronized);
    verify($synchronized->getIsWoocommerceUser())->true();
    verify($synchronized->getSource())->equals($expectedSource);
  }

  public static function providerSourcesOfSubscriberWithUnconfirmedLink(): array {
    return [
      'subscriber of its own' => [Source::FORM, Source::FORM],
      'subscriber the WP user sync created' => [Source::WORDPRESS_USER, Source::WOOCOMMERCE_USER],
    ];
  }

  public function testItKeepsWooCommerceListOfGuestCustomerAfterTheUnconfirmedLinkIsDeleted(): void {
    $guest = $this->insertGuestCustomer();
    $this->synchronizeAllCustomers();
    $subscriber = $this->subscribersRepository->findOneBy(['email' => $guest['email']]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriberId = (int)$subscriber->getId();
    $wcSegment = $this->segmentsRepository->getWooCommerceSegment();
    $subscriberSegment = $this->subscriberSegmentsRepository->findOneBy(['subscriber' => $subscriber, 'segment' => $wcSegment]);
    $this->assertInstanceOf(SubscriberSegmentEntity::class, $subscriberSegment);
    // A confirmed subscriber who left the WooCommerce Customers list
    $subscriber->setConfirmedAt(Carbon::now());
    $subscriberSegment->setStatus(SubscriberEntity::STATUS_UNSUBSCRIBED);
    $this->entityManager->flush();
    // A WP user linked to the guest's subscriber without confirming the address
    $user = $this->insertRegisteredCustomer();
    $subscriber->setWpUserId($user->ID);
    $this->entityManager->flush();
    $this->diContainer->get(WPUserSubscriberLink::class)->markUnconfirmed($user->ID, (string)$subscriber->getEmail());

    $this->tester->deleteWordPressUser($user->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $this->synchronizeAllCustomers();

    $this->entityManager->clear();
    $kept = $this->subscribersRepository->findOneById($subscriberId);
    $this->assertInstanceOf(SubscriberEntity::class, $kept);
    verify($kept->getWpUserId())->null();
    verify($kept->getIsWoocommerceUser())->true();
    verify($kept->getSource())->equals(Source::WOOCOMMERCE_USER);
    $keptSegment = $this->subscriberSegmentsRepository->findOneBy(['subscriber' => $kept, 'segment' => $wcSegment]);
    $this->assertInstanceOf(SubscriberSegmentEntity::class, $keptSegment);
    verify($keptSegment->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);
  }

  public function testItSynchronizesUpdatedRegisteredCustomer(): void {
    $firstName = 'Test First';
    $lastName = 'Test Last';
    $user = $this->insertRegisteredCustomerWithOrder(null, ['first_name' => $firstName, 'last_name' => $lastName]);
    $this->createSubscriber(
      'Mike',
      'Mike',
      $user->user_email, // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      SubscriberEntity::STATUS_UNSUBSCRIBED,
      $user->ID,
      Source::WORDPRESS_USER
    );
    $hook = 'woocommerce_update_customer';
    $this->wooCommerceSegment->synchronizeRegisteredCustomer($user->ID, $hook);
    $subscriber = $this->findWCSubscriberByWpUserId($user->ID);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber)->notEmpty();
    verify($subscriber->getEmail())->equals($user->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($subscriber->getFirstName())->equals($firstName);
    verify($subscriber->getLastName())->equals($lastName);
    verify($subscriber->getIsWoocommerceUser())->equals(true);
    verify($subscriber->getSource())->equals(Source::WORDPRESS_USER); // no overriding
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED); // no overriding
  }

  public function testItSynchronizesDeletedRegisteredCustomer(): void {
    $wooCommerceSegment = $this->segmentsRepository->getWooCommerceSegment();
    $user = $this->insertRegisteredCustomer();
    $subscriber = $this->createSubscriber(
      'Mike',
      'Mike',
      $user->user_email, // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      SubscriberEntity::STATUS_UNSUBSCRIBED,
      $user->ID,
      Source::WORDPRESS_USER
    );
    $association = $this->createSubscriberSegment($subscriber, $wooCommerceSegment);
    verify($this->subscriberSegmentsRepository->findOneById($association->getId()))->notEmpty();
    $hook = 'woocommerce_delete_customer';
    $this->wooCommerceSegment->synchronizeRegisteredCustomer($user->ID, $hook);
    verify($this->subscriberSegmentsRepository->findOneById($association->getId()))->notEmpty();
  }

  public function testItRefreshesSegmentsCountForSurvivingSubscriberOnDelete(): void {
    // Regression: unsubscribeUsersFromSegment() DELETEs the membership row of a
    // non-WC/invalid subscriber. recalculateForSegment() could no longer see the
    // surviving subscriber afterwards, leaving a stale segments_count, so the
    // delete path must capture the affected ids before the DELETE and recompute.
    $wooCommerceSegment = $this->segmentsRepository->getWooCommerceSegment();
    $user = $this->insertRegisteredCustomer();
    $subscriber = $this->createSubscriber(
      'Mike',
      'Mike',
      $user->user_email, // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      SubscriberEntity::STATUS_SUBSCRIBED,
      $user->ID,
      Source::WORDPRESS_USER
    );
    // is_woocommerce_user defaults to 0, so its WC-segment membership matches the
    // DELETE condition in unsubscribeUsersFromSegment() while the subscriber row
    // itself survives this isolated call (no WP-users sync runs to delete it).
    $this->createSubscriberSegment($subscriber, $wooCommerceSegment);
    $this->diContainer->get(SegmentsCountRecalculator::class)
      ->recalculateForSubscribers([(int)$subscriber->getId()]);
    $this->entityManager->refresh($subscriber);
    verify($subscriber->getSegmentsCount())->equals(1);

    $this->wooCommerceSegment->synchronizeRegisteredCustomer($user->ID, 'woocommerce_delete_customer');

    $this->entityManager->refresh($subscriber);
    verify($subscriber->getSegmentsCount())->equals(0);
  }

  public function testItReportsWhetherTheGuestSyncActuallyCreatedTheRow(): void {
    // The signal WooCommerce\Subscription reads to decide whether an unticked consent
    // box at classic checkout is a first answer or a protected earlier choice. Tested
    // through the real sync, because passing the flag straight into handleSubscriberOptin()
    // proves nothing about this plumbing.
    $this->settings->set('signup_confirmation', ['enabled' => true]);
    $this->settings->set('woocommerce.optin_on_checkout', ['enabled' => false]);

    $guest = $this->insertGuestCustomer();
    verify($this->wooCommerceSegment->wasNewlyCreatedByGuestSync($guest['email']))->false();

    $this->wooCommerceSegment->synchronizeGuestCustomer($guest['order_id']);
    verify($this->wooCommerceSegment->wasNewlyCreatedByGuestSync($guest['email']))->true();

    // A second order for the same address finds the row already there.
    $secondOrderId = $this->createOrder(['email' => $guest['email']]);
    $this->wooCommerceSegment->synchronizeGuestCustomer($secondOrderId);
    verify($this->wooCommerceSegment->wasNewlyCreatedByGuestSync($guest['email']))->false();
  }

  public function testAnAddressAlreadyOnTheListIsNotReportedAsNewlyCreated(): void {
    // Someone who signed up through a form and later checks out as a guest: the sync
    // only flips their is_woocommerce_user flag, so their earlier consent must stand.
    $this->settings->set('signup_confirmation', ['enabled' => true]);
    $this->settings->set('woocommerce.optin_on_checkout', ['enabled' => false]);

    // Kept under the user-sync-test prefix so cleanData() removes it between runs.
    $email = 'user-sync-test-already-subscribed-guest' . rand() . '@example.com';
    $existing = new SubscriberEntity();
    $existing->setEmail($email);
    $existing->setStatus(SubscriberEntity::STATUS_SUBSCRIBED);
    $this->subscribersRepository->persist($existing);
    $this->subscribersRepository->flush();

    $orderId = $this->createOrder(['email' => $email]);
    $this->wooCommerceSegment->synchronizeGuestCustomer($orderId);

    verify($this->wooCommerceSegment->wasNewlyCreatedByGuestSync($email))->false();
  }

  /**
   * The block checkout syncs the order's guest before WooCommerce creates the account, in one request.
   *
   * @dataProvider providerSubscriberExistedBeforeCheckout
   */
  public function testHardDeleteFilterDeletesOnlySubscriberCreatedInCheckoutOfNewAccount(bool $existedBefore): void {
    require_once ABSPATH . 'wp-admin/includes/user.php';
    wp_set_current_user(0);
    $email = 'user-sync-test-checkout' . rand() . '@example.com';
    $orderId = $this->createOrder(['email' => $email]);
    if ($existedBefore) {
      $this->createSubscriber('', '', $email, SubscriberEntity::STATUS_SUBSCRIBED, null, Source::WOOCOMMERCE_USER);
    }
    $this->wooCommerceSegment->synchronizeGuestCustomer($orderId);
    $userId = wc_create_new_customer($email, '', 'password');
    $this->assertIsInt($userId);
    $subscriber = $this->findWCSubscriberByWpUserId($userId);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriberId = $subscriber->getId();

    add_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    try {
      wp_delete_user($userId);
    } finally {
      remove_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    }

    $this->entityManager->clear();
    $this->assertSame($existedBefore, $this->subscribersRepository->findOneById($subscriberId) !== null);
  }

  public static function providerSubscriberExistedBeforeCheckout(): array {
    return [
      'subscriber created in the checkout' => [false],
      'subscriber that existed before the checkout' => [true],
    ];
  }

  public function testItSynchronizesNewGuestCustomer(): void {
    $this->settings->set('signup_confirmation', ['enabled' => true]);
    $this->settings->set('woocommerce.optin_on_checkout', ['enabled' => false]);
    $guest = $this->insertGuestCustomer();
    $this->wooCommerceSegment->synchronizeGuestCustomer($guest['order_id']);
    $subscribers = $this->getWCSubscribersByEmails([$guest['email']]);
    verify($subscribers)->empty();
    $subscriber = $this->subscribersRepository->findOneBy(['email' => $guest['email']]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getFirstName())->equals($guest['first_name']);
    verify($subscriber->getLastName())->equals($guest['last_name']);
    verify($subscriber->getIsWoocommerceUser())->equals(true);
    verify($subscriber->getSource())->equals(Source::WOOCOMMERCE_USER);
  }

  public function testItSynchronizesNewGuestCustomerWithDoubleOptinDisabled(): void {
    $this->settings->set('signup_confirmation', ['enabled' => false]);
    $this->settings->set('woocommerce.optin_on_checkout', ['enabled' => false]);
    $this->settings->resetCache();
    $guest = $this->insertGuestCustomer();
    $this->wooCommerceSegment->synchronizeGuestCustomer($guest['order_id']);
    $subscribers = $this->getWCSubscribersByEmails([$guest['email']]);
    verify($subscribers)->empty();
    $subscriber = $this->subscribersRepository->findOneBy(['email' => $guest['email']]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getFirstName())->equals($guest['first_name']);
    verify($subscriber->getLastName())->equals($guest['last_name']);
    verify($subscriber->getIsWoocommerceUser())->equals(true);
    verify($subscriber->getSource())->equals(Source::WOOCOMMERCE_USER);
  }

  public function testItSynchronizesNewGuestCustomerWithOptinCheckoutEnabled(): void {
    $this->settings->set('signup_confirmation', ['enabled' => false]);
    $this->settings->set('woocommerce.optin_on_checkout', ['enabled' => true]);
    $this->settings->resetCache();
    $guest = $this->insertGuestCustomer();
    $this->wooCommerceSegment->synchronizeGuestCustomer($guest['order_id']);
    $subscribers = $this->getWCSubscribersByEmails([$guest['email']]);
    verify($subscribers)->empty();
    $subscriber = $this->subscribersRepository->findOneBy(['email' => $guest['email']]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getFirstName())->equals($guest['first_name']);
    verify($subscriber->getLastName())->equals($guest['last_name']);
    verify($subscriber->getIsWoocommerceUser())->equals(true);
    verify($subscriber->getSource())->equals(Source::WOOCOMMERCE_USER);
  }

  public function testItSynchronizesCustomers(): void {
    $this->settings->set('signup_confirmation', ['enabled' => true]);
    $this->settings->set('mailpoet_subscribe_old_woocommerce_customers', ['dummy' => '1', 'enabled' => '1']);
    $user = $this->insertRegisteredCustomer();
    $guest = $this->insertGuestCustomer();
    $this->synchronizeAllCustomers();
    $subscribersCount = $this->getSubscribersCount();
    verify($subscribersCount)->equals(2);

    $subscriber = $this->subscribersRepository->findOneBy(['email' => $user->user_email]); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_UNCONFIRMED);
    verify($subscriber->getSource())->equals(Source::WOOCOMMERCE_USER);
    $subscriber = $this->subscribersRepository->findOneBy(['email' => $guest['email']]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
    verify($subscriber->getSource())->equals(Source::WOOCOMMERCE_USER);
  }

  public function testItSynchronizesCustomersInBatches(): void {
    $user1 = $this->insertGuestCustomer();
    $deletedUser = $this->insertGuestCustomer();
    $invalidUser = $this->insertGuestCustomer();
    $user2 = $this->insertGuestCustomer();
    $this->tester->deleteTestWooOrder($deletedUser['order_id']);
    $this->setInvalidBillingEmail($invalidUser['order_id']);
    $emails = [$user1['email'], $user2['email']];
    $highestOrderId = $user2['order_id'];

    $lastOrderId = $this->wooCommerceSegment->synchronizeCustomers($user1['order_id'] - 1, $highestOrderId, 1);
    $this->assertSame($user1['order_id'], $lastOrderId);
    $this->assertSame(1, $this->getSubscribersCount());

    // The batch skips the ID without an order, and an order with an invalid email still moves it on
    $lastOrderId = $this->wooCommerceSegment->synchronizeCustomers($lastOrderId, $highestOrderId, 1);
    $this->assertSame($invalidUser['order_id'], $lastOrderId);
    $this->assertSame(0, $this->getWooCommerceListMembersCount($emails));

    // The batch with the highest order finishes the sync
    $lastOrderId = $this->wooCommerceSegment->synchronizeCustomers($lastOrderId, $highestOrderId, 1);
    $this->assertSame($highestOrderId, $lastOrderId);
    $this->assertSame(2, $this->getWooCommerceListMembersCount($emails));
  }

  public function testItFinishesSynchronizationWhenHighestOrderHasNoEmail(): void {
    $user = $this->insertGuestCustomer();
    $highestOrderId = $this->createOrder([]);

    $lastOrderId = $this->wooCommerceSegment->synchronizeCustomers($user['order_id'] - 1, $highestOrderId, 1);
    $this->assertSame($user['order_id'], $lastOrderId);
    $this->assertSame(0, $this->getWooCommerceListMembersCount([$user['email']]));

    $lastOrderId = $this->wooCommerceSegment->synchronizeCustomers($lastOrderId, $highestOrderId, 1);
    $this->assertSame($highestOrderId, $lastOrderId);
    $this->assertSame(1, $this->getWooCommerceListMembersCount([$user['email']]));
  }

  public function testItSynchronizesNewCustomers(): void {
    $this->insertRegisteredCustomer();
    $this->insertGuestCustomer();
    $this->synchronizeAllCustomers();
    $this->insertRegisteredCustomer();
    $this->insertGuestCustomer();
    $this->synchronizeAllCustomers();
    $subscribersCount = $this->getSubscribersCount();
    verify($subscribersCount)->equals(4);
  }

  public function testItSynchronizesPresubscribedRegisteredCustomers(): void {
    $randomNumber = 12345;
    $subscriber = $this->createSubscriber(
      'Mike',
      'Mike',
      'user-sync-test' . $randomNumber . '@example.com',
      SubscriberEntity::STATUS_UNSUBSCRIBED,
      null
    );
    $user = $this->insertRegisteredCustomer($randomNumber);
    $this->synchronizeAllCustomers();
    $wpSubscriber = $this->subscribersRepository->findOneBy([
      'wpUserId' => $user->ID,
      'isWoocommerceUser' => true,
    ]);
    $this->assertInstanceOf(SubscriberEntity::class, $wpSubscriber);
    verify($wpSubscriber)->notEmpty();
    verify($wpSubscriber->getId())->equals($subscriber->getId());
    verify($wpSubscriber->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);
  }

  public function testItSynchronizesPresubscribedGuestCustomers(): void {
    $randomNumber = 12345;
    $subscriber = $this->createSubscriber(
      'Mike',
      'Mike',
      'user-sync-test' . $randomNumber . '@example.com',
      SubscriberEntity::STATUS_UNSUBSCRIBED,
      null
    );
    $guest = $this->insertGuestCustomer($randomNumber);
    $this->synchronizeAllCustomers();
    $wpSubscriber = $this->subscribersRepository->findOneBy([
      'email' => $guest['email'],
      'isWoocommerceUser' => true,
    ]);
    $this->assertInstanceOf(SubscriberEntity::class, $wpSubscriber);
    verify($wpSubscriber)->notEmpty();
    verify($wpSubscriber->getEmail())->equals($subscriber->getEmail());
    verify($wpSubscriber->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);
  }

  public function testItDoesNotSynchronizeEmptyEmailsForNewUsers(): void {
    $guest = $this->insertGuestCustomer();
    update_post_meta($guest['order_id'], '_billing_email', '');
    $this->synchronizeAllCustomers();
    $subscriber = $this->subscribersRepository->findOneBy(['email' => '']);
    verify($subscriber)->empty();
    $this->tester->deleteTestWooOrders();
  }

  public function testItDoesNotSynchronizeInvalidEmailsForNewUsers(): void {
    $guest = $this->insertGuestCustomer();
    $invalidEmail = 'ivalid.@email.com';
    update_post_meta($guest['order_id'], '_billing_email', $invalidEmail);
    $this->synchronizeAllCustomers();
    $subscriber = $this->subscribersRepository->findOneBy(['email' => $invalidEmail]);
    verify($subscriber)->empty();
    $this->tester->deleteTestWooOrders();
  }

  public function testItSynchronizesFirstNamesForRegisteredCustomers(): void {
    $user = $this->insertRegisteredCustomerWithOrder(null, ['first_name' => '']);
    $this->synchronizeAllCustomers();
    update_post_meta($user->orderId, '_billing_first_name', 'First name');
    $this->createOrder(['email' => $user->user_email, 'first_name' => 'First name (newer)']); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $this->synchronizeAllCustomers();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $user->ID]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getFirstName())->equals('First name (newer)');
  }

  public function testItSynchronizesLastNamesForRegisteredCustomers(): void {
    $user = $this->insertRegisteredCustomerWithOrder(null, ['last_name' => '']);
    $this->synchronizeAllCustomers();
    update_post_meta($user->orderId, '_billing_last_name', 'Last name');
    $this->createOrder(['email' => $user->user_email, 'last_name' => 'Last name (newer)']); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $this->synchronizeAllCustomers();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $user->ID]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getLastName())->equals('Last name (newer)');
  }

  public function testItSynchronizesFirstNamesForGuestCustomers(): void {
    $guest = $this->insertGuestCustomer(null, ['first_name' => '', 'last_name' => '']);
    $this->synchronizeAllCustomers();
    update_post_meta($guest['order_id'], '_billing_first_name', 'First name');
    $this->createOrder(['email' => $guest['email'], 'first_name' => 'First name (newer)']);
    $this->synchronizeAllCustomers();
    $subscriber = $this->subscribersRepository->findOneBy(['email' => $guest['email']]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getFirstName())->equals('First name (newer)');
  }

  public function testItSynchronizesLastNamesForGuestCustomers(): void {
    $guest = $this->insertGuestCustomer(null, ['first_name' => '', 'last_name' => '']);
    $this->synchronizeAllCustomers();
    update_post_meta($guest['order_id'], '_billing_last_name', 'Last name');
    $this->createOrder(['email' => $guest['email'], 'last_name' => 'Last name (newer)']);
    $this->synchronizeAllCustomers();
    $subscriber = $this->subscribersRepository->findOneBy(['email' => $guest['email']]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getLastName())->equals('Last name (newer)');
  }

  public function testAGuestOrderDoesNotUseInvalidNames(): void {
    $this->settings->set('signup_confirmation', ['enabled' => false]);
    $this->settings->set('woocommerce.optin_on_checkout', ['enabled' => false]);
    $guest = $this->insertGuestCustomer(null, ['first_name' => 'Jane > Doe', 'last_name' => 'Smith']);
    $this->wooCommerceSegment->synchronizeGuestCustomer($guest['order_id']);

    $subscriber = $this->subscribersRepository->findOneBy(['email' => $guest['email']]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getFirstName())->equals('');
    verify($subscriber->getLastName())->equals('Smith');
  }

  public function testSynchronizingGuestCustomersDoesNotUseInvalidNames(): void {
    $guest = $this->insertGuestCustomer(null, ['first_name' => 'Anna', 'last_name' => 'Doe >']);
    $this->synchronizeAllCustomers();

    $subscriber = $this->subscribersRepository->findOneBy(['email' => $guest['email']]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getFirstName())->equals('Anna');
    verify($subscriber->getLastName())->equals('');
  }

  public function testAGuestOrderKeepsNamesOfExistingSubscriber(): void {
    $email = 'user-sync-test-existing-names' . rand() . '@example.com';
    $this->createSubscriber('Jane', 'Doe', $email, SubscriberEntity::STATUS_SUBSCRIBED);

    $orderId = $this->createOrder(['email' => $email, 'first_name' => 'Anna', 'last_name' => 'Smith']);
    $this->wooCommerceSegment->synchronizeGuestCustomer($orderId);

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneBy(['email' => $email]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getFirstName())->equals('Jane');
    verify($subscriber->getLastName())->equals('Doe');
  }

  public function testAGuestOrderKeepsNamesOfSubscriberWithOnlyLastName(): void {
    $email = 'user-sync-test-last-name-only' . rand() . '@example.com';
    $this->createSubscriber('', 'Doe', $email, SubscriberEntity::STATUS_SUBSCRIBED);

    $orderId = $this->createOrder(['email' => $email, 'first_name' => 'Anna', 'last_name' => 'Smith']);
    $this->wooCommerceSegment->synchronizeGuestCustomer($orderId);

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneBy(['email' => $email]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getFirstName())->equals('');
    verify($subscriber->getLastName())->equals('Doe');
  }

  public function testAGuestOrderSetsNamesOfExistingSubscriberWithoutName(): void {
    $email = 'user-sync-test-no-name' . rand() . '@example.com';
    $this->createSubscriber('', '', $email, SubscriberEntity::STATUS_SUBSCRIBED);

    $orderId = $this->createOrder(['email' => $email, 'first_name' => 'Anna', 'last_name' => 'Smith']);
    $this->wooCommerceSegment->synchronizeGuestCustomer($orderId);

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneBy(['email' => $email]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getFirstName())->equals('Anna');
    verify($subscriber->getLastName())->equals('Smith');
  }

  public function testSynchronizingCustomersKeepsNamesOfExistingSubscriber(): void {
    $email = 'user-sync-test-existing-names' . rand() . '@example.com';
    $this->createSubscriber('Jane', 'Doe', $email, SubscriberEntity::STATUS_SUBSCRIBED);
    $this->createOrder(['email' => $email, 'first_name' => 'Anna', 'last_name' => 'Smith']);

    $this->synchronizeAllCustomers();

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneBy(['email' => $email]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getFirstName())->equals('Jane');
    verify($subscriber->getLastName())->equals('Doe');
  }

  public function testSynchronizingCustomersKeepsNamesOfSubscriberWithOnlyFirstName(): void {
    $email = 'user-sync-test-first-name-only' . rand() . '@example.com';
    $this->createSubscriber('Jane', '', $email, SubscriberEntity::STATUS_SUBSCRIBED);
    $this->createOrder(['email' => $email, 'first_name' => 'Anna', 'last_name' => 'Smith']);

    $this->synchronizeAllCustomers();

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneBy(['email' => $email]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getFirstName())->equals('Jane');
    verify($subscriber->getLastName())->equals('');
  }

  public function testSynchronizingCustomersSetsNamesOfExistingSubscriberWithoutName(): void {
    $email = 'user-sync-test-no-name' . rand() . '@example.com';
    $this->createSubscriber('', '', $email, SubscriberEntity::STATUS_SUBSCRIBED);
    $this->createOrder(['email' => $email, 'first_name' => 'Anna', 'last_name' => 'Smith']);

    $this->synchronizeAllCustomers();

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneBy(['email' => $email]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getFirstName())->equals('Anna');
    verify($subscriber->getLastName())->equals('Smith');
    verify($subscriber->getWoocommerceSyncedAt())->notNull();
  }

  public function testItSynchronizesSegment(): void {
    $this->insertRegisteredCustomer();
    $this->insertRegisteredCustomer();
    $this->insertGuestCustomer();
    $this->insertGuestCustomer();
    $this->synchronizeAllCustomers();
    $subscribers = $this->getWCSubscribersByEmails($this->userEmails);
    verify($subscribers)->arrayCount(4);
  }

  public function testItKeepsCustomerWithOrdersUnderTheirAccountWhenTheAccountLeavesTheSite(): void {
    global $wpdb;
    $user = $this->insertRegisteredCustomer();
    $this->createOrder(['email' => 'user-sync-test-billing' . mt_rand() . '@example.com', 'user_id' => $user->ID]);
    $this->synchronizeAllCustomers();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $user->ID]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getIsWoocommerceUser())->true();

    delete_user_meta($user->ID, $wpdb->get_blog_prefix() . 'capabilities');
    $this->synchronizeAllCustomers();

    $subscriber = $this->reloadSubscriber($subscriber);
    verify($subscriber->getWpUserId())->equals(is_multisite() ? null : $user->ID);
    verify($subscriber->getIsWoocommerceUser())->true();
    verify($subscriber->getDeletedAt())->null();
    $this->assertCount(1, $this->subscriberSegmentsRepository->findBy([
      'subscriber' => $subscriber->getId(),
      'segment' => $this->segmentsRepository->getWooCommerceSegment()->getId(),
    ]));
  }

  public function testItDoesntRemoveRegisteredCustomersFromTrash(): void {
    $user = $this->insertRegisteredCustomer();
    $this->synchronizeAllCustomers();
    $subscriber = $this->subscribersRepository->findOneBy([
      'email' => $user->user_email, // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      'isWoocommerceUser' => true,
    ]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriber->setDeletedAt(Carbon::now());
    $this->subscribersRepository->flush();
    $this->synchronizeAllCustomers();
    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneBy([
      'email' => $user->user_email, // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      'isWoocommerceUser' => true,
    ]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getDeletedAt())->notNull();
  }

  public function testItDoesntRemoveGuestCustomersFromTrash(): void {
    $guest = $this->insertGuestCustomer();
    $this->synchronizeAllCustomers();
    $subscriber = $this->subscribersRepository->findOneBy([
      'email' => $guest['email'],
      'isWoocommerceUser' => true,
    ]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriber->setDeletedAt(Carbon::now());
    $this->entityManager->flush();
    $this->synchronizeAllCustomers();
    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneBy([
      'email' => $guest['email'],
      'isWoocommerceUser' => true,
    ]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getDeletedAt())->notNull();
  }

  public function testItRemovesOrphanedSubscribers(): void {
    $this->insertRegisteredCustomer();
    $this->insertGuestCustomer();
    $user = $this->insertRegisteredCustomerWithOrder();
    $guest = $this->insertGuestCustomer();
    $this->synchronizeAllCustomers();
    $user->remove_role('customer');
    $this->tester->deleteTestWooOrder((int)$user->orderId);
    $this->tester->deleteTestWooOrder((int)$guest['order_id']);
    $this->synchronizeAllCustomers();
    $subscribers = $this->getWCSubscribersByEmails($this->userEmails);
    verify($subscribers)->arrayCount(2);
  }

  public function testItTrashesFormerGuestCustomersInsteadOfDeletingThem(): void {
    $trashedAt = new Carbon('2026-01-15 10:00:00');
    $active = $this->createFormerGuestCustomer();
    $trashed = $this->createFormerGuestCustomer();
    $trashed->setDeletedAt($trashedAt);
    $onOtherList = $this->createFormerGuestCustomer();
    $otherList = $this->createSegment();
    $this->createSubscriberSegment($onOtherList, $otherList);
    $onDeletedList = $this->createFormerGuestCustomer();
    $deletedList = new SegmentEntity('Deleted', SegmentEntity::TYPE_DEFAULT, '');
    $deletedList->setDeletedAt(Carbon::now());
    $this->segmentsRepository->persist($deletedList);
    $this->segmentsRepository->flush();
    $this->createSubscriberSegment($onDeletedList, $deletedList);

    $this->synchronizeAllCustomers();

    $active = $this->reloadSubscriber($active);
    $this->assertNotWooCustomer($active);
    $this->assertNotNull($active->getDeletedAt());
    $this->assertSame(SubscriberEntity::STATUS_SUBSCRIBED, $active->getStatus());

    $trashed = $this->reloadSubscriber($trashed);
    $this->assertNotWooCustomer($trashed);
    $this->assertInstanceOf(\DateTimeInterface::class, $trashed->getDeletedAt());
    $this->assertSame('2026-01-15 10:00:00', $trashed->getDeletedAt()->format('Y-m-d H:i:s'));

    $onOtherList = $this->reloadSubscriber($onOtherList);
    $this->assertNotWooCustomer($onOtherList);
    $this->assertNull($onOtherList->getDeletedAt());
    $this->assertNotNull($this->subscriberSegmentsRepository->findOneBy(['subscriber' => $onOtherList->getId(), 'segment' => $otherList->getId()]));

    $this->assertNotNull($this->reloadSubscriber($onDeletedList)->getDeletedAt());
  }

  public function testItTakesFormerCustomerWithAnAccountOffTheListInOneSync(): void {
    $user = $this->insertRegisteredCustomer();
    $this->synchronizeAllCustomers();
    $subscriber = $this->findWCSubscriberByWpUserId($user->ID);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $user->remove_role('customer');

    $this->synchronizeAllCustomers();

    $subscriber = $this->reloadSubscriber($subscriber);
    $this->assertNotWooCustomer($subscriber);
    $this->assertNull($subscriber->getDeletedAt());
  }

  public function testItTrashesCustomerWithoutOrdersWhenTheirAccountIsDeleted(): void {
    $user = $this->insertRegisteredCustomer();
    $subscriber = $this->createCustomerOfUser($user, SubscriberEntity::STATUS_SUBSCRIBED);

    $this->tester->deleteWordPressUser($user->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps

    $subscriber = $this->reloadSubscriber($subscriber);
    $this->assertNotWooCustomer($subscriber);
    $this->assertNotNull($subscriber->getDeletedAt());
    $this->assertSame(SubscriberEntity::STATUS_SUBSCRIBED, $subscriber->getStatus());
  }

  public function testItTakesTrashedCustomerOffTheListWhenTheirAccountIsDeleted(): void {
    $user = $this->insertRegisteredCustomer();
    $subscriber = $this->createCustomerOfUser($user, SubscriberEntity::STATUS_SUBSCRIBED);
    $subscriber->setDeletedAt(new Carbon('2026-01-15 10:00:00'));
    $this->entityManager->flush();

    $this->tester->deleteWordPressUser($user->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps

    $subscriber = $this->reloadSubscriber($subscriber);
    $this->assertNotWooCustomer($subscriber);
    $this->assertInstanceOf(\DateTimeInterface::class, $subscriber->getDeletedAt());
    $this->assertSame('2026-01-15 10:00:00', $subscriber->getDeletedAt()->format('Y-m-d H:i:s'));
  }

  public function testItTrashesCustomerOfUnconfirmedAccountWhenTheAccountIsDeleted(): void {
    $user = $this->insertRegisteredCustomer();
    $subscriber = $this->createCustomerOfUser($user, SubscriberEntity::STATUS_UNCONFIRMED);
    $this->diContainer->get(WPUserSubscriberLink::class)->markUnconfirmed($user->ID, $user->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps

    $this->tester->deleteWordPressUser($user->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps

    $subscriber = $this->reloadSubscriber($subscriber);
    $this->assertNotWooCustomer($subscriber);
    $this->assertNotNull($subscriber->getDeletedAt());
    // So an order brings them back
    $this->assertSame(Source::WOOCOMMERCE_USER, $subscriber->getSource());
  }

  public function testItKeepsTheSourceOfCustomerOfUnconfirmedAccountOnAnotherListWhenTheAccountIsDeleted(): void {
    $user = $this->insertRegisteredCustomer();
    $subscriber = $this->createCustomerOfUser($user, SubscriberEntity::STATUS_SUBSCRIBED);
    $this->createSubscriberSegment($subscriber, $this->createSegment());
    $this->diContainer->get(WPUserSubscriberLink::class)->markUnconfirmed($user->ID, $user->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps

    $this->tester->deleteWordPressUser($user->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps

    $subscriber = $this->reloadSubscriber($subscriber);
    $this->assertNull($subscriber->getDeletedAt());
    $this->assertSame(Source::WOOCOMMERCE_USER, $subscriber->getSource());
  }

  public function testItKeepsCustomerWithOrdersWhenTheirAccountIsDeleted(): void {
    $user = $this->insertRegisteredCustomerWithOrder();
    $subscriber = $this->createCustomerOfUser($user, SubscriberEntity::STATUS_SUBSCRIBED);

    $this->tester->deleteWordPressUser($user->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps

    $subscriber = $this->reloadSubscriber($subscriber);
    $this->assertNull($subscriber->getDeletedAt());
    $this->assertTrue($subscriber->getIsWoocommerceUser());
    $this->assertCount(1, $this->getWCSubscribersByEmails([(string)$subscriber->getEmail()]));
  }

  /**
   * @dataProvider providerHiddenOrderStatuses
   */
  public function testItKeepsCustomerWithHiddenOrderWhenTheirAccountIsDeleted(string $status): void {
    $user = $this->insertRegisteredCustomerWithOrder();
    $subscriber = $this->createCustomerOfUser($user, SubscriberEntity::STATUS_SUBSCRIBED);
    $order = wc_get_order((int)$user->orderId);
    $this->assertInstanceOf(\WC_Order::class, $order);
    if ($status === 'trash') {
      $order->delete();
    } else {
      $order->set_status($status);
      $order->save();
    }

    $this->tester->deleteWordPressUser($user->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps

    $subscriber = $this->reloadSubscriber($subscriber);
    $this->assertTrue($subscriber->getIsWoocommerceUser());
    $this->assertNull($subscriber->getDeletedAt());
  }

  public static function providerHiddenOrderStatuses(): array {
    return ['trashed' => ['trash'], 'unfinished checkout' => ['checkout-draft']];
  }

  public function testItKeepsCustomerWithACustomOrderStatusWhenTheirAccountIsDeleted(): void {
    $addStatus = function (array $statuses): array {
      return $statuses + ['wc-mp-packed' => 'Packed'];
    };
    $user = $this->insertRegisteredCustomerWithOrder();
    $subscriber = $this->createCustomerOfUser($user, SubscriberEntity::STATUS_SUBSCRIBED);
    $order = wc_get_order((int)$user->orderId);
    $this->assertInstanceOf(\WC_Order::class, $order);

    add_filter('wc_order_statuses', $addStatus);
    try {
      $order->set_status('mp-packed');
      $order->save();
      $this->tester->deleteWordPressUser($user->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    } finally {
      remove_filter('wc_order_statuses', $addStatus);
    }

    $subscriber = $this->reloadSubscriber($subscriber);
    $this->assertTrue($subscriber->getIsWoocommerceUser());
    $this->assertNull($subscriber->getDeletedAt());
  }

  /**
   * @dataProvider providerLinks
   */
  public function testItLeavesTheCustomerToTheSyncOnAnotherSiteOfTheNetwork(bool $isUnconfirmed): void {
    $user = $this->insertRegisteredCustomer();
    $subscriber = $this->createCustomerOfUser($user, SubscriberEntity::STATUS_SUBSCRIBED);
    if ($isUnconfirmed) {
      $this->diContainer->get(WPUserSubscriberLink::class)->markUnconfirmed($user->ID, $user->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    }

    // Tables with another prefix, as when WordPress switches to another site
    $pluginPrefix = Env::$pluginPrefix;
    Env::$pluginPrefix = 'other_site_';
    try {
      $this->tester->deleteWordPressUser($user->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    } finally {
      Env::$pluginPrefix = $pluginPrefix;
    }

    $subscriber = $this->reloadSubscriber($subscriber);
    $this->assertNull($subscriber->getWpUserId());
    $this->assertTrue($subscriber->getIsWoocommerceUser());
    $this->assertNull($subscriber->getDeletedAt());
  }

  public static function providerLinks(): array {
    return ['confirmed link' => [false], 'unconfirmed link' => [true]];
  }

  public function testItRestoresFormerCustomerWhoOrdersAgain(): void {
    $subscriber = $this->createTrashedFormerCustomer();

    $this->wooCommerceSegment->synchronizeGuestCustomer($this->createOrder(['email' => $subscriber->getEmail()]));

    $subscriber = $this->reloadSubscriber($subscriber);
    $this->assertNull($subscriber->getDeletedAt());
    $this->assertTrue($subscriber->getIsWoocommerceUser());
  }

  public function testItKeepsTrashedSubscriberFromAFormInTheTrashAfterTheyOrder(): void {
    $subscriber = $this->createSubscriber('Form', 'Subscriber', 'user-sync-test' . mt_rand() . '@example.com', SubscriberEntity::STATUS_SUBSCRIBED, null, Source::FORM);
    $subscriber->setDeletedAt(Carbon::now());
    $this->entityManager->flush();

    $this->wooCommerceSegment->synchronizeGuestCustomer($this->createOrder(['email' => $subscriber->getEmail()]));
    $this->assertNotNull($this->reloadSubscriber($subscriber)->getDeletedAt());
  }

  /**
   * @dataProvider providerAccountSyncs
   */
  public function testItKeepsTrashedSubscriberFromAFormInTheTrashWithANewAccount(bool $isFullSync): void {
    $user = $this->insertRegisteredCustomer();
    $subscriber = $this->createCustomerOfUser($user, SubscriberEntity::STATUS_SUBSCRIBED);
    $subscriber->setSource(Source::FORM);
    $subscriber->setIsWoocommerceUser(false);
    $subscriber->setDeletedAt(Carbon::now());
    $this->entityManager->flush();

    if ($isFullSync) {
      $this->synchronizeAllCustomers();
    } else {
      $this->wooCommerceSegment->synchronizeRegisteredCustomer($user->ID, 'woocommerce_created_customer');
    }

    $this->assertNotNull($this->reloadSubscriber($subscriber)->getDeletedAt());
  }

  public static function providerAccountSyncs(): array {
    return ['account created' => [false], 'full sync' => [true]];
  }

  public function testItKeepsAccountWithGuestOrdersOnTheList(): void {
    // An account without the customer role that bought as a guest with its own address
    $user = $this->insertRegisteredCustomer();
    $user->set_role('editor');
    $this->createOrder(['email' => $user->user_email]); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps

    $this->synchronizeAllCustomers();
    $this->synchronizeAllCustomers();

    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $user->ID]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriber = $this->reloadSubscriber($subscriber);
    $this->assertTrue($subscriber->getIsWoocommerceUser());
    $this->assertCount(1, $this->getWCSubscribersByEmails([$user->user_email])); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
  }

  /**
   * @dataProvider providerSignUps
   */
  public function testItRestoresFormerCustomerWhoSignsUp(bool $isFullSync, string $role): void {
    $subscriber = $this->createTrashedFormerCustomer();
    $email = (string)$subscriber->getEmail();

    if ($isFullSync) {
      // The same address as the former customer's
      $user = $this->insertRegisteredCustomer((int)str_replace(['user-sync-test', '@example.com'], '', $email));
      $this->assertSame($email, $user->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      $user->set_role($role);
      $this->synchronizeAllCustomers();
    } else {
      // Signs up, e.g. through wp-login.php or My account
      $userId = wp_insert_user(['user_login' => 'user-sync-test' . mt_rand(), 'user_email' => $email, 'user_pass' => wp_generate_password(), 'role' => $role]);
      $this->assertIsInt($userId);
    }

    $subscriber = $this->reloadSubscriber($subscriber);
    $this->assertNull($subscriber->getDeletedAt());
    $this->assertNotNull($subscriber->getWpUserId());

    $this->wooCommerceSegment->synchronizeGuestCustomer($this->createOrder(['email' => $email]));
    $this->synchronizeAllCustomers();
    $subscriber = $this->reloadSubscriber($subscriber);
    $this->assertNull($subscriber->getDeletedAt());
    $this->assertTrue($subscriber->getIsWoocommerceUser());
  }

  public function testItKeepsCustomerTrashedByAnAdminInTheTrashWhenTheySignUp(): void {
    $guest = $this->insertGuestCustomer();
    $this->synchronizeAllCustomers();
    $subscriber = $this->subscribersRepository->findOneBy(['email' => $guest['email']]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriber->setDeletedAt(Carbon::now());
    $this->entityManager->flush();

    $userId = wp_insert_user(['user_login' => 'user-sync-test' . mt_rand(), 'user_email' => $guest['email'], 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
    $this->assertIsInt($userId);

    $this->assertNotNull($this->reloadSubscriber($subscriber)->getDeletedAt());
  }

  public function testItRestoresFormerCustomerWithAnAccountAnAdminCreatesWhileTheWordPressUsersListIsOff(): void {
    $subscriber = $this->createTrashedFormerCustomer();
    $wpSegment = $this->segmentsRepository->getWPUsersSegment();
    $wpSegment->setDeletedAt(Carbon::now());
    $this->entityManager->flush();
    wp_set_current_user(1);

    try {
      $userId = wp_insert_user(['user_login' => 'user-sync-test' . mt_rand(), 'user_email' => $subscriber->getEmail(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
    } finally {
      wp_set_current_user(0);
    }
    $this->assertIsInt($userId);

    $subscriber = $this->reloadSubscriber($subscriber);
    $this->assertNull($subscriber->getDeletedAt());
    $this->assertSame(SubscriberEntity::STATUS_SUBSCRIBED, $subscriber->getStatus());
  }

  public static function providerSignUps(): array {
    return [
      'account created, no customer role' => [false, 'subscriber'],
      'account created, customer role' => [false, 'customer'],
      'full sync, no customer role' => [true, 'subscriber'],
      'full sync, customer role' => [true, 'customer'],
    ];
  }

  /**
   * @dataProvider providerTrashedBeforeDeletion
   */
  public function testItKeepsCustomerTrashedBeforeTheirAccountIsDeletedInTheTrashAfterAnOrder(bool $isUnconfirmed, string $source): void {
    $user = $this->insertRegisteredCustomer();
    $subscriber = $this->createCustomerOfUser($user, SubscriberEntity::STATUS_SUBSCRIBED);
    $subscriber->setSource($source);
    $subscriber->setDeletedAt(Carbon::now());
    $this->entityManager->flush();
    if ($isUnconfirmed) {
      $this->diContainer->get(WPUserSubscriberLink::class)->markUnconfirmed($user->ID, $user->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    }
    $this->tester->deleteWordPressUser($user->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps

    $this->wooCommerceSegment->synchronizeGuestCustomer($this->createOrder(['email' => $subscriber->getEmail()]));
    $this->synchronizeAllCustomers();

    $this->assertNotNull($this->reloadSubscriber($subscriber)->getDeletedAt());
  }

  public static function providerTrashedBeforeDeletion(): array {
    return [
      'confirmed link' => [false, Source::WOOCOMMERCE_USER],
      'unconfirmed link' => [true, Source::WOOCOMMERCE_USER],
      'unconfirmed link, checkout source' => [true, Source::WOOCOMMERCE_CHECKOUT],
    ];
  }

  public function testItRestoresCustomerWhoseAccountAndThenOrdersWereDeletedAfterAnOrder(): void {
    $user = $this->insertRegisteredCustomerWithOrder();
    $subscriber = $this->createCustomerOfUser($user, SubscriberEntity::STATUS_SUBSCRIBED);
    $this->tester->deleteWordPressUser($user->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $this->assertNull($this->reloadSubscriber($subscriber)->getDeletedAt());
    $this->tester->deleteTestWooOrder((int)$user->orderId);
    $this->synchronizeAllCustomers();
    $this->assertNotNull($this->reloadSubscriber($subscriber)->getDeletedAt());

    $this->wooCommerceSegment->synchronizeGuestCustomer($this->createOrder(['email' => $subscriber->getEmail()]));

    $subscriber = $this->reloadSubscriber($subscriber);
    $this->assertNull($subscriber->getDeletedAt());
    $this->assertSame(Source::WOOCOMMERCE_USER, $subscriber->getSource());
  }

  public function testItRestoresCustomerTrashedWhenTheirAccountWasDeletedAfterAnOrder(): void {
    $user = $this->insertRegisteredCustomer();
    $subscriber = $this->createCustomerOfUser($user, SubscriberEntity::STATUS_SUBSCRIBED);
    $this->tester->deleteWordPressUser($user->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $this->assertNotNull($this->reloadSubscriber($subscriber)->getDeletedAt());

    $this->wooCommerceSegment->synchronizeGuestCustomer($this->createOrder(['email' => $subscriber->getEmail()]));

    $subscriber = $this->reloadSubscriber($subscriber);
    $this->assertNull($subscriber->getDeletedAt());
    $this->assertSame(Source::WOOCOMMERCE_USER, $subscriber->getSource());
  }

  public function testItDoesntDeleteNonWCData(): void {
    $this->insertRegisteredCustomer();
    $this->insertGuestCustomer();
    // WP user
    $user = $this->insertRegisteredCustomer();
    $user->remove_role('customer');
    $this->createSubscriber(
      'John',
      'John',
      $user->user_email, // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      SubscriberEntity::STATUS_UNCONFIRMED,
      $user->ID
    );
    // Regular subscriber
    $this->createSubscriber(
      'Mike',
      'Mike',
      'user-sync-test2' . rand() . '@example.com',
      SubscriberEntity::STATUS_SUBSCRIBED
    );
    // email is empty
    $subscriber3 = $this->createSubscriber(
      'Dave',
      'Dave',
      'user-sync-test3' . rand() . '@example.com',
      SubscriberEntity::STATUS_SUBSCRIBED
    );
    $this->clearEmail($subscriber3);
    $this->synchronizeAllCustomers();
    $subscribersCount = $this->getSubscribersCount();
    verify($subscribersCount)->equals(4);
    $this->entityManager->clear();
    $dbSubscriber = $this->subscribersRepository->findOneById($subscriber3->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $dbSubscriber);
    verify($dbSubscriber)->notEmpty();
    $this->entityManager->remove($dbSubscriber);
    $this->entityManager->flush();
  }

  public function testItUnsubscribesSubscribersWithoutWCFlagFromWCSegment(): void {
    $wooCommerceSegment = $this->segmentsRepository->getWooCommerceSegment();
    $subscriber = $this->createSubscriber(
      'Mike',
      'Mike',
      'user-sync-test' . rand() . '@example.com',
      SubscriberEntity::STATUS_SUBSCRIBED
    );
    $association = $this->createSubscriberSegment($subscriber, $wooCommerceSegment);
    verify($this->subscriberSegmentsRepository->findOneById($association->getId()))->notEmpty();
    $this->synchronizeAllCustomers();
    $this->entityManager->clear();
    verify($this->subscriberSegmentsRepository->findOneById($association->getId()))->empty();
  }

  public function testItUnsubscribesSubscribersWithoutEmailFromWCSegment(): void {
    $wooCommerceSegment = $this->segmentsRepository->getWooCommerceSegment();
    $subscriber = $this->createSubscriber(
      'Mike',
      'Mike',
      'user-sync-test' . rand() . '@example.com', // need to pass validation
      SubscriberEntity::STATUS_SUBSCRIBED
    );
    $subscriber->setIsWoocommerceUser(true);
    $this->subscribersRepository->flush();
    $this->clearEmail($subscriber);
    $association = $this->createSubscriberSegment($subscriber, $wooCommerceSegment);
    verify($this->subscriberSegmentsRepository->findOneById($association->getId()))->notEmpty();
    $this->entityManager->clear();
    $this->synchronizeAllCustomers();
    verify($this->subscriberSegmentsRepository->findOneById($association->getId()))->empty();
  }

  public function testItSetGlobalStatusUnsubscribedForUsersUnsyncedFromWooCommerceSegment(): void {
    $guest = $this->insertGuestCustomer();
    $wooCommerceSegment = $this->segmentsRepository->getWooCommerceSegment();
    $subscriber = $this->createSubscriber(
      'Mike',
      'Mike',
      $guest['email'],
      SubscriberEntity::STATUS_SUBSCRIBED
    );
    $subscriber->setIsWoocommerceUser(true);
    $subscriber->setConfirmedIp('123');
    $this->subscribersRepository->flush();
    $this->createSubscriberSegment($subscriber, $wooCommerceSegment, SubscriberEntity::STATUS_UNSUBSCRIBED);
    $this->synchronizeAllCustomers();
    $this->entityManager->clear();
    $subscriberAfterUpdate = $this->subscribersRepository->findOneBy(['email' => $subscriber->getEmail()]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriberAfterUpdate);
    verify($subscriberAfterUpdate->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);
  }

  public function testItDoesntSetGlobalStatusUnsubscribedIfUserHasMoreLists(): void {
    $wooCommerceSegment = $this->segmentsRepository->getWooCommerceSegment();
    $guest = $this->insertGuestCustomer();
    $subscriber = $this->createSubscriber(
      'Mike',
      'Mike',
      $guest['email'],
      SubscriberEntity::STATUS_SUBSCRIBED
    );
    $subscriber->setIsWoocommerceUser(true);
    $subscriber->setConfirmedIp('123');
    $this->subscribersRepository->flush();
    $this->createSubscriberSegment(
      $subscriber,
      $wooCommerceSegment,
      SubscriberEntity::STATUS_UNSUBSCRIBED
    );
    $segment = $this->createSegment();
    $this->createSubscriberSegment(
      $subscriber,
      $segment
    );
    $this->synchronizeAllCustomers();
    $this->entityManager->clear();
    $subscriberAfterUpdate = $this->subscribersRepository->findOneBy(['email' => $subscriber->getEmail()]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriberAfterUpdate);
    verify($subscriberAfterUpdate->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
  }

  public function testItSubscribesSubscribersToWCListWhenSettingIsEnabled(): void {
    $wooCommerceSegment = $this->segmentsRepository->getWooCommerceSegment();
    $user1 = $this->insertRegisteredCustomer();
    $user2 = $this->insertRegisteredCustomer();

    $subscriber1 = $this->createSubscriber(
      'Mike',
      'Mike',
      $user1->user_email, // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      SubscriberEntity::STATUS_UNSUBSCRIBED
    );
    $subscriber1->setIsWoocommerceUser(true);
    $this->subscribersRepository->flush();
    $association1 = $this->createSubscriberSegment($subscriber1, $wooCommerceSegment, SubscriberEntity::STATUS_UNSUBSCRIBED);

    $subscriber2 = $this->createSubscriber(
      'Mike',
      'Mike',
      $user2->user_email, // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      SubscriberEntity::STATUS_UNSUBSCRIBED
    );
    $subscriber2->setIsWoocommerceUser(true);
    $subscriber2->setConfirmedIp('123');
    $this->subscribersRepository->flush();

    $association2 = $this->createSubscriberSegment($subscriber2, $wooCommerceSegment, SubscriberEntity::STATUS_UNSUBSCRIBED);

    $this->settings->set('mailpoet_subscribe_old_woocommerce_customers', ['dummy' => '1', 'enabled' => '1']);
    $this->synchronizeAllCustomers();

    $this->entityManager->clear();
    $subscriber1AfterUpdate = $this->subscribersRepository->findOneBy(['email' => $subscriber1->getEmail()]);
    $subscriber2AfterUpdate = $this->subscribersRepository->findOneBy(['email' => $subscriber2->getEmail()]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber1AfterUpdate);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber2AfterUpdate);
    verify($subscriber1AfterUpdate->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);
    verify($subscriber2AfterUpdate->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);

    $association1AfterUpdate = $this->subscriberSegmentsRepository->findOneById($association1->getId());
    $association2AfterUpdate = $this->subscriberSegmentsRepository->findOneById($association2->getId());
    $this->assertInstanceOf(SubscriberSegmentEntity::class, $association1AfterUpdate);
    $this->assertInstanceOf(SubscriberSegmentEntity::class, $association2AfterUpdate);
    verify($association1AfterUpdate->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
    verify($association2AfterUpdate->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);
  }

  public function testItUnsubscribesSubscribersFromWCListWhenSettingIsDisabled(): void {
    $wcSegment = $this->segmentsRepository->getWooCommerceSegment();
    $user1 = $this->insertRegisteredCustomer();
    $user2 = $this->insertRegisteredCustomer();

    $subscriber1 = $this->createSubscriber(
      'Mike',
      'Mike',
      $user1->user_email, // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      SubscriberEntity::STATUS_SUBSCRIBED
    );
    $subscriber1->setIsWoocommerceUser(true);
    $this->subscribersRepository->flush();
    $association1 = $this->createSubscriberSegment($subscriber1, $wcSegment);

    $subscriber2 = $this->createSubscriber(
      'Mike',
      'Mike',
      $user2->user_email, // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      SubscriberEntity::STATUS_SUBSCRIBED
    );
    $subscriber2->setIsWoocommerceUser(true);
    $subscriber2->setConfirmedIp('123');
    $this->subscribersRepository->flush();
    $association2 = $this->createSubscriberSegment($subscriber2, $wcSegment);

    $this->settings->set('mailpoet_subscribe_old_woocommerce_customers', ['dummy' => '1']);
    $this->synchronizeAllCustomers();
    $this->entityManager->clear();

    $subscriber1AfterUpdate = $this->subscribersRepository->findOneBy(['email' => $subscriber1->getEmail()]);
    $subscriber2AfterUpdate = $this->subscribersRepository->findOneBy(['email' => $subscriber2->getEmail()]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber1AfterUpdate);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber2AfterUpdate);
    verify($subscriber1AfterUpdate->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
    verify($subscriber2AfterUpdate->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);

    $association1AfterUpdate = $this->subscriberSegmentsRepository->findOneById($association1->getId());
    $association2AfterUpdate = $this->subscriberSegmentsRepository->findOneById($association2->getId());
    $this->assertInstanceOf(SubscriberSegmentEntity::class, $association1AfterUpdate);
    $this->assertInstanceOf(SubscriberSegmentEntity::class, $association2AfterUpdate);
    verify($association1AfterUpdate->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);
    verify($association2AfterUpdate->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
  }

  /**
   * @dataProvider providerSubscribersOnNoList
   */
  public function testItKeepsStatusOnlyOfBuyersOnNoListWhoWereAddedOnPurpose(string $source, string $status, string $expectedStatus, int $expectedRecipients): void {
    $this->settings->set('mailpoet_subscribe_old_woocommerce_customers', ['enabled' => '']);
    $guest = $this->insertGuestCustomer();
    $subscriber = $this->createSubscriber('Mike', 'Mike', $guest['email'], $status, null, $source);

    $this->synchronizeAllCustomers();
    $this->synchronizeAllCustomers();

    $this->entityManager->refresh($subscriber);
    $this->assertSame($expectedStatus, $subscriber->getStatus());
    $recipients = $this->diContainer->get(SubscribersFinder::class)->findAllSubscribers([(int)$subscriber->getId()]);
    $this->assertCount($expectedRecipients, $recipients);
  }

  public static function providerSubscribersOnNoList(): array {
    return [
      'added through the API' => [Source::API, SubscriberEntity::STATUS_SUBSCRIBED, SubscriberEntity::STATUS_SUBSCRIBED, 1],
      'inactive' => [Source::IMPORTED, SubscriberEntity::STATUS_INACTIVE, SubscriberEntity::STATUS_INACTIVE, 0],
      'not confirmed' => [Source::API, SubscriberEntity::STATUS_UNCONFIRMED, SubscriberEntity::STATUS_UNSUBSCRIBED, 0],
      'created by the customer sync' => [Source::WOOCOMMERCE_USER, SubscriberEntity::STATUS_SUBSCRIBED, SubscriberEntity::STATUS_UNSUBSCRIBED, 0],
      'left from a deleted account' => [Source::WORDPRESS_USER_DELETED, SubscriberEntity::STATUS_SUBSCRIBED, SubscriberEntity::STATUS_UNSUBSCRIBED, 0],
    ];
  }

  public function testItKeepsBuyersOnNoListSubscribedWhenSettingIsTurnedOff(): void {
    $guest = $this->insertGuestCustomer();
    $subscriber = $this->createSubscriber('Mike', 'Mike', $guest['email'], SubscriberEntity::STATUS_SUBSCRIBED, null, Source::API);
    $this->settings->set('mailpoet_subscribe_old_woocommerce_customers', ['enabled' => '1']);
    $this->synchronizeAllCustomers();
    $this->entityManager->refresh($subscriber);
    $this->assertCount(1, $this->getWCSubscribersByEmails([$guest['email']]));
    $this->assertSame(1, $subscriber->getSegmentsCount());

    $this->settings->set('mailpoet_subscribe_old_woocommerce_customers', ['enabled' => '']);
    $this->synchronizeAllCustomers();

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $this->assertSame(SubscriberEntity::STATUS_SUBSCRIBED, $subscriber->getStatus());
    $this->assertCount(0, $this->getWCSubscribersByEmails([$guest['email']]));
    $this->assertSame(0, $subscriber->getSegmentsCount());
  }

  public function testItKeepsBuyersOfOtherListsOnWooCommerceListWhenSettingIsDisabled(): void {
    $this->settings->set('mailpoet_subscribe_old_woocommerce_customers', ['enabled' => '']);
    $guest = $this->insertGuestCustomer();
    $subscriber = $this->createSubscriber('Mike', 'Mike', $guest['email'], SubscriberEntity::STATUS_SUBSCRIBED, null, Source::API);
    $this->createSubscriberSegment($subscriber, $this->createSegment());

    $this->synchronizeAllCustomers();

    $association = $this->subscriberSegmentsRepository->findOneBy([
      'subscriber' => $subscriber,
      'segment' => $this->segmentsRepository->getWooCommerceSegment(),
    ]);
    $this->assertInstanceOf(SubscriberSegmentEntity::class, $association);
    $this->assertSame(SubscriberEntity::STATUS_UNSUBSCRIBED, $association->getStatus());
  }

  public function testItKeepsConfirmedBuyersOnWooCommerceListWhenSettingIsDisabled(): void {
    $this->settings->set('mailpoet_subscribe_old_woocommerce_customers', ['enabled' => '']);
    $guest = $this->insertGuestCustomer();
    $subscriber = $this->createSubscriber('Mike', 'Mike', $guest['email'], SubscriberEntity::STATUS_SUBSCRIBED, null, Source::API);
    $subscriber->setConfirmedAt(Carbon::now());
    $subscriber->setConfirmedIp('127.0.0.1');
    $this->subscribersRepository->flush();

    $this->synchronizeAllCustomers();

    $association = $this->subscriberSegmentsRepository->findOneBy([
      'subscriber' => $subscriber,
      'segment' => $this->segmentsRepository->getWooCommerceSegment(),
    ]);
    $this->assertInstanceOf(SubscriberSegmentEntity::class, $association);
    $this->assertSame(SubscriberEntity::STATUS_SUBSCRIBED, $association->getStatus());
  }

  public function testItUnsubscribesBuyersWhoLeftAllListsBeforeTheListsWereDeleted(): void {
    $this->settings->set('mailpoet_subscribe_old_woocommerce_customers', ['enabled' => '']);
    $guest = $this->insertGuestCustomer();
    $subscriber = $this->createSubscriber('Mike', 'Mike', $guest['email'], SubscriberEntity::STATUS_SUBSCRIBED, null, Source::FORM);
    $segment = $this->createSegment();
    $this->createSubscriberSegment($subscriber, $segment, SubscriberEntity::STATUS_UNSUBSCRIBED);
    $this->diContainer->get(SegmentsCountRecalculator::class)->recalculateForSubscribers([(int)$subscriber->getId()]);
    $this->segmentsRepository->bulkDelete([(int)$segment->getId()]);

    $this->synchronizeAllCustomers();

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $this->assertSame(SubscriberEntity::STATUS_UNSUBSCRIBED, $subscriber->getStatus());
  }

  public function testItUnmarksBuyersOnNoListWhoseOrdersWereDeleted(): void {
    $this->settings->set('mailpoet_subscribe_old_woocommerce_customers', ['enabled' => '']);
    $guest = $this->insertGuestCustomer();
    $subscriber = $this->createSubscriber('Mike', 'Mike', $guest['email'], SubscriberEntity::STATUS_SUBSCRIBED, null, Source::API);
    $this->synchronizeAllCustomers();
    $this->entityManager->refresh($subscriber);
    $this->assertTrue($subscriber->getIsWoocommerceUser());

    $this->tester->deleteTestWooOrders();
    $this->synchronizeAllCustomers();

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $this->assertFalse($subscriber->getIsWoocommerceUser());
    $this->assertSame(SubscriberEntity::STATUS_SUBSCRIBED, $subscriber->getStatus());
    $this->assertNull($subscriber->getDeletedAt());
  }

  public function testItUnsubscribesBuyersWhoLeftWooCommerceListThemselves(): void {
    $this->settings->set('mailpoet_subscribe_old_woocommerce_customers', ['enabled' => '']);
    $guest = $this->insertGuestCustomer();
    $subscriber = $this->createSubscriber('Mike', 'Mike', $guest['email'], SubscriberEntity::STATUS_SUBSCRIBED, null, Source::API);
    $this->createSubscriberSegment($subscriber, $this->segmentsRepository->getWooCommerceSegment(), SubscriberEntity::STATUS_UNSUBSCRIBED);

    $this->synchronizeAllCustomers();

    $this->entityManager->refresh($subscriber);
    $this->assertSame(SubscriberEntity::STATUS_UNSUBSCRIBED, $subscriber->getStatus());
  }

  public function testGuestCustomerSubscribedWhenShouldSubscribeToWooSegment(): void {
    $this->settings->set('signup_confirmation', ['enabled' => false]);
    $this->settings->set(\MailPoet\WooCommerce\Subscription::OPTIN_ENABLED_SETTING_NAME, false);
    $this->settings->resetCache();

    $guest = $this->insertGuestCustomer();
    $this->wooCommerceSegment->synchronizeGuestCustomer($guest['order_id']);

    $subscriber = $this->subscribersRepository->findOneBy(['email' => $guest['email']]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
  }

  public function testGuestCustomerUnsubscribedWhenOnCheckoutWithOptinNotChecked(): void {
    $this->settings->set('signup_confirmation', ['enabled' => false]);
    $this->settings->set(\MailPoet\WooCommerce\Subscription::OPTIN_ENABLED_SETTING_NAME, true);
    $this->settings->resetCache();

    unset($_POST[\MailPoet\WooCommerce\Subscription::CHECKOUT_OPTIN_INPUT_NAME]);

    $wooHelper = $this->createMock(\MailPoet\WooCommerce\Helper::class);
    $wooHelper->method('isCheckoutRequest')->willReturn(true); // Simulate checkout
    $wooHelper->method('wcGetOrder')->willReturnCallback(function ($orderId) {
      return wc_get_order($orderId); // Use WooCommerce function directly
    });

    $wooSegment = new \MailPoet\Segments\WooCommerce(
      $this->settings,
      $this->diContainer->get(\MailPoet\WP\Functions::class),
      $wooHelper,
      $this->subscribersRepository,
      $this->segmentsRepository,
      $this->subscriberSegmentsRepository,
      $this->diContainer->get(\MailPoet\Subscribers\SubscriberSaveController::class),
      $this->diContainer->get(\MailPoet\Segments\WP::class),
      $this->entityManager,
      $this->entityManager->getConnection(),
      $this->createMock(\MailPoet\Config\SubscriberChangesNotifier::class),
      $this->diContainer->get(\MailPoet\Services\Validator::class),
      $this->diContainer->get(\MailPoet\Subscribers\SegmentsCountRecalculator::class),
      $this->diContainer->get(\MailPoet\Subscribers\WPUserSubscriberLink::class)
    );

    $guest = $this->insertGuestCustomer();
    $wooSegment->synchronizeGuestCustomer($guest['order_id']);

    $subscriber = $this->subscribersRepository->findOneBy(['email' => $guest['email']]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);

    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);
  }

  public function testGuestCustomerSubscribedWhenCheckoutOptinChecked(): void {
    $this->settings->set('signup_confirmation', ['enabled' => false]);
    $this->settings->set(\MailPoet\WooCommerce\Subscription::OPTIN_ENABLED_SETTING_NAME, true);
    $this->settings->resetCache();

    $_POST[\MailPoet\WooCommerce\Subscription::CHECKOUT_OPTIN_INPUT_NAME] = 'on';

    $guest = $this->insertGuestCustomer();
    $this->wooCommerceSegment->synchronizeGuestCustomer($guest['order_id']);

    $subscriber = $this->subscribersRepository->findOneBy(['email' => $guest['email']]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);

    unset($_POST[\MailPoet\WooCommerce\Subscription::CHECKOUT_OPTIN_INPUT_NAME]);
  }

  public function testGuestCustomerUnsubscribedWhenSignupConfirmationEnabled(): void {
    $this->settings->set('signup_confirmation', ['enabled' => true]);
    $this->settings->set(\MailPoet\WooCommerce\Subscription::OPTIN_ENABLED_SETTING_NAME, false);
    $this->settings->resetCache();

    $guest = $this->insertGuestCustomer();
    $this->wooCommerceSegment->synchronizeGuestCustomer($guest['order_id']);

    $subscriber = $this->subscribersRepository->findOneBy(['email' => $guest['email']]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);

    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);
  }

  public function testItSynchronizesCustomersWithMixedNullAndZeroCustomerIds(): void {
    global $wpdb;

    $guest1 = $this->insertGuestCustomer();
    $guest2 = $this->insertGuestCustomer();
    $this->insertGuestCustomer(); // Guest with customer_id = 0 (not modified)
    $user = $this->insertRegisteredCustomerWithOrder();

    // Set some orders to have NULL customer_id to simulate the real-world scenario
    // where guest orders can have either 0 or NULL as customer_id
    $wooHelper = $this->diContainer->get(\MailPoet\WooCommerce\Helper::class);
    if ($wooHelper->isWooCommerceCustomOrdersTableEnabled()) {
      $ordersTable = $wooHelper->getOrdersTableName();
      $this->entityManager->getConnection()->executeStatement(
        "UPDATE {$ordersTable} SET customer_id = NULL WHERE id = :orderId",
        ['orderId' => $guest1['order_id']]
      );
      $this->entityManager->getConnection()->executeStatement(
        "UPDATE {$ordersTable} SET customer_id = NULL WHERE id = :orderId",
        ['orderId' => $guest2['order_id']]
      );
    } else {
      // Legacy storage: update _customer_user post meta
      $this->entityManager->getConnection()->executeStatement(
        "UPDATE {$wpdb->postmeta} SET meta_value = NULL WHERE post_id = :orderId AND meta_key = '_customer_user'",
        ['orderId' => $guest1['order_id']]
      );
      $this->entityManager->getConnection()->executeStatement(
        "UPDATE {$wpdb->postmeta} SET meta_value = NULL WHERE post_id = :orderId AND meta_key = '_customer_user'",
        ['orderId' => $guest2['order_id']]
      );
    }

    $this->synchronizeAllCustomers();

    $subscribersCount = $this->getSubscribersCount();
    verify($subscribersCount)->equals(4);

    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $user->ID]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getIsWoocommerceUser())->equals(true);

    $wooCommerceSegment = $this->segmentsRepository->getWooCommerceSegment();
    $subscriberSegments = $subscriber->getSubscriberSegments();
    $inWooCommerceSegment = false;
    foreach ($subscriberSegments as $subscriberSegment) {
      if ($subscriberSegment->getSegment() && $subscriberSegment->getSegment()->getId() === $wooCommerceSegment->getId()) {
        $inWooCommerceSegment = true;
        break;
      }
    }
    verify($inWooCommerceSegment)->equals(true);
  }

  public function _after(): void {
    parent::_after();
    $this->cleanData();
    $this->removeCustomerRole();
  }

  private function addCustomerRole(): void {
    if (!get_role('customer')) {
      add_role('customer', 'Customer');
      $this->customerRoleAdded = true;
    }
  }

  private function removeCustomerRole(): void {
    if ($this->customerRoleAdded) {
      remove_role('customer');
    }
  }

  private function cleanData(): void {
    $this->tester->deleteTestWooOrders();
    $subscribersTable = $this->entityManager->getClassMetadata(SubscriberEntity::class)->getTableName();
    $segmentsTable = $this->entityManager->getClassMetadata(SegmentEntity::class)->getTableName();
    $subscriberSegmentTable = $this->entityManager->getClassMetadata(SubscriberSegmentEntity::class)->getTableName();
    $connection = $this->entityManager->getConnection();
    $connection->executeQuery('TRUNCATE ' . $segmentsTable);
    $connection->executeQuery('TRUNCATE ' . $subscriberSegmentTable);
    global $wpdb;
    $connection->executeQuery("
      DELETE FROM
        {$subscriberSegmentTable}
      WHERE
        subscriber_id IN (SELECT id FROM {$subscribersTable} WHERE email LIKE 'user-sync-test%')
    ");
    $connection->executeQuery("
      DELETE FROM
        {$wpdb->usermeta}
      WHERE
        user_id IN (select id from {$wpdb->users} WHERE user_email LIKE 'user-sync-test%')
    ");
    $connection->executeQuery("
      DELETE FROM
        {$wpdb->users}
      WHERE
        user_email LIKE 'user-sync-test%'
        OR user_login LIKE 'user-sync-test%'
    ");
    $connection->executeQuery("
      DELETE FROM
        {$subscribersTable}
      WHERE
        email LIKE 'user-sync-test%' OR email = ''
    ");
  }

  /** @param string[] $emails */
  private function getWooCommerceListMembersCount(array $emails): int {
    $this->entityManager->clear();
    return count($this->getWCSubscribersByEmails($emails));
  }

  private function getSubscribersCount(): int {
    $subscribersCount = $this->entityManager->createQueryBuilder()
      ->select('COUNT(s.id)')
      ->from(SubscriberEntity::class, 's')
      ->where('s.email LIKE :prefix')
      ->setParameter('prefix', 'user-sync-test%')
      ->getQuery()
      ->getSingleScalarResult();

    if (is_string($subscribersCount)) {
      return (int)$subscribersCount;
    }

    return 0;
  }

  /**
   * Insert a user without invoking wp hooks.
   * Those tests are testing user synchronisation, so we need data in wp_users table which has not been synchronised to
   * mailpoet database yet. We cannot use wp_insert_user functions because they would do the sync on insert.
   *
   * @return WPTestUser
   */
  private function insertRegisteredCustomer(?int $number = null, ?string $firstName = null, ?string $lastName = null): WPTestUser {
    global $wpdb;
    $connection = $this->entityManager->getConnection();
    $numberSql = !is_null($number) ? (int)$number : mt_rand();
    // add user
    $connection->executeQuery("
      INSERT INTO {$wpdb->users} (user_login, user_nicename, user_email, user_registered)
      VALUES (
        CONCAT('user-sync-test', :number),
        CONCAT('user-sync-test', :number),
        CONCAT('user-sync-test', :number, '@example.com'),
        '2017-01-02 12:31:12'
      )", ['number' => $numberSql]);
    $id = $connection->lastInsertId();
    if (!is_int($id)) {
      throw new \RuntimeException('Unexpected error when creating WP user.');
    }
    if ($firstName) {
      // add user first name
      $connection->executeQuery("
        INSERT INTO {$wpdb->usermeta} (user_id, meta_key, meta_value)
        VALUES (
          :id,
          'first_name',
          :firstName
        )
      ", ['id' => $id, 'firstName' => $firstName]);
    }
    if ($lastName) {
      // add user first name
      $connection->executeQuery("
        INSERT INTO {$wpdb->usermeta} (user_id, meta_key, meta_value)
        VALUES (
          :id,
          'last_name',
          :lastName
        )
      ", ['id' => $id, 'lastName' => $lastName]);
    }
    // add customer role
    $user = new WPTestUser($id);
    $user->add_role('customer');
    $this->userEmails[] = $user->user_email; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    return $user;
  }

  /**
   * A guest customer is whose data is only contained in an order
   */
  private function insertGuestCustomer(?int $number = null, ?array $data = null): array {
    $number = !is_null($number) ? (int)$number : mt_rand();
    // add order
    $guest = [
      'email' => isset($data['email']) ? $data['email'] : 'user-sync-test' . $number . '@example.com',
      'first_name' => isset($data['first_name']) ? $data['first_name'] : 'user-sync-test' . $number . ' first',
      'last_name' => isset($data['last_name']) ? $data['last_name'] : 'user-sync-test' . $number . ' last',
    ];
    $guest['order_id'] = $this->createOrder($guest);
    $this->userEmails[] = $guest['email'];
    return $guest;
  }

  private function insertRegisteredCustomerWithOrder(?int $number = null, ?array $data = null): WPTestUser {
    $number = !is_null($number) ? (int)$number : mt_rand();
    $data = is_array($data) ? $data : [];
    $user = $this->insertRegisteredCustomer($number, $data['first_name'] ?? null, $data['last_name'] ?? null);
    $data['email'] = $user->user_email; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $data['user_id'] = $user->ID;
    $user->orderId = $this->createOrder($data);
    return $user;
  }

  /**
   * @param array $data
   * @return int
   */
  private function createOrder(array $data): int {
    $order = $this->tester->createWooCommerceOrder();
    $order->set_billing_email($data['email'] ?? '');
    $order->set_billing_first_name($data['first_name'] ?? '');
    $order->set_billing_last_name($data['last_name'] ?? '');
    if (!empty($data['user_id'])) {
      $order->set_customer_id((int)$data['user_id']);
    }
    $order->save();
    return $order->get_id();
  }

  /**
   * A subscriber on the WooCommerce Customers list without an account or orders
   */
  private function createFormerGuestCustomer(): SubscriberEntity {
    $subscriber = $this->createSubscriber('Former', 'Customer', 'user-sync-test' . mt_rand() . '@example.com', SubscriberEntity::STATUS_SUBSCRIBED, null, Source::WOOCOMMERCE_USER);
    $subscriber->setIsWoocommerceUser(true);
    $subscriber->setConfirmedAt(Carbon::now());
    $this->createSubscriberSegment($subscriber, $this->segmentsRepository->getWooCommerceSegment());
    return $subscriber;
  }

  private function createTrashedFormerCustomer(): SubscriberEntity {
    $subscriber = $this->createFormerGuestCustomer();
    $this->synchronizeAllCustomers();
    $subscriber = $this->reloadSubscriber($subscriber);
    $this->assertNotNull($subscriber->getDeletedAt());
    return $subscriber;
  }

  private function createCustomerOfUser(WPTestUser $user, string $status): SubscriberEntity {
    $subscriber = $this->subscribersRepository->findOneBy(['email' => $user->user_email]) // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      ?? $this->createSubscriber('Registered', 'Customer', $user->user_email, $status); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $subscriber->setWpUserId($user->ID);
    $subscriber->setStatus($status);
    $subscriber->setSource(Source::WOOCOMMERCE_USER);
    $subscriber->setIsWoocommerceUser(true);
    $this->entityManager->flush();
    foreach ([$this->segmentsRepository->getWPUsersSegment(), $this->segmentsRepository->getWooCommerceSegment()] as $segment) {
      if (!$this->subscriberSegmentsRepository->findOneBy(['subscriber' => $subscriber, 'segment' => $segment])) {
        $this->createSubscriberSegment($subscriber, $segment);
      }
    }
    $this->diContainer->get(WPUserSubscriberLink::class)->clear($user->ID);
    return $subscriber;
  }

  private function reloadSubscriber(SubscriberEntity $subscriber): SubscriberEntity {
    $this->entityManager->clear();
    $reloaded = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $reloaded);
    return $reloaded;
  }

  private function assertNotWooCustomer(SubscriberEntity $subscriber): void {
    $this->assertFalse($subscriber->getIsWoocommerceUser());
    $this->assertCount(0, $this->subscriberSegmentsRepository->findBy([
      'subscriber' => $subscriber->getId(),
      'segment' => $this->segmentsRepository->getWooCommerceSegment()->getId(),
    ]));
  }

  // Set directly in the database because WooCommerce refuses invalid emails
  private function setInvalidBillingEmail(int $orderId): void {
    global $wpdb;
    $helper = $this->diContainer->get(WooCommerceHelper::class);
    if ($helper->isWooCommerceCustomOrdersTableEnabled()) {
      $wpdb->update($helper->getOrdersTableName(), ['billing_email' => 'invalid'], ['id' => $orderId]);
    } else {
      $this->diContainer->get(WPFunctions::class)->updatePostMeta($orderId, '_billing_email', 'invalid');
    }
  }

  private function clearEmail(SubscriberEntity $subscriber): void {
    $subscribersTable = $this->entityManager->getClassMetadata(SubscriberEntity::class)->getTableName();
    $this->entityManager->getConnection()->executeQuery('
      UPDATE ' . $subscribersTable . "
      SET `email` = '' WHERE `id` = " . $subscriber->getId());
  }

  private function createSubscriber(
    string $firstName,
    string $lastName,
    string $email,
    string $status,
    ?int $wpUserId = null,
    ?string $source = null
  ): SubscriberEntity {
    $subscriber = new SubscriberEntity();
    $subscriber->setLastName($lastName);
    $subscriber->setFirstName($firstName);
    if ($wpUserId) $subscriber->setWpUserId($wpUserId);
    $subscriber->setEmail($email);
    $subscriber->setStatus($status);
    if ($source) $subscriber->setSource($source);
    $this->entityManager->persist($subscriber);
    $this->entityManager->flush();
    return $subscriber;
  }

  private function createSegment(): SegmentEntity {
    $segment = new SegmentEntity('Segment', SegmentEntity::TYPE_DEFAULT, '');
    $this->segmentsRepository->persist($segment);
    $this->segmentsRepository->flush();
    return $segment;
  }

  private function createSubscriberSegment(
    SubscriberEntity $subscriber,
    SegmentEntity $segment,
    string $status = SubscriberEntity::STATUS_SUBSCRIBED
  ): SubscriberSegmentEntity {
    $subscriberSegment = new SubscriberSegmentEntity($segment, $subscriber, $status);
    $this->entityManager->persist($subscriberSegment);
    $this->entityManager->flush();
    return $subscriberSegment;
  }

  private function findWCSubscriberByWpUserId(int $wpUserId): ?SubscriberEntity {
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $wpUserId]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $wooCommerceSegment = $this->segmentsRepository->getWooCommerceSegment();
    foreach ($subscriber->getSegments() as $segment) {
      if ($segment->getId() === $wooCommerceSegment->getId()) {
        return $subscriber;
      }
    }
    return null;
  }

  /**
   * @param string[] $emails
   * @return array
   */
  private function getWCSubscribersByEmails(array $emails): array {
    $subscribers = $this->entityManager->createQueryBuilder()
      ->select('s')
      ->from(SubscriberEntity::class, 's')
      ->where('s.email IN (:emails)')
      ->andWhere('s.isWoocommerceUser = true')
      ->setParameter('emails', $emails)
      ->getQuery()
      ->getResult();
    $result = [];
    $wooCommerceSegment = $this->segmentsRepository->getWooCommerceSegment();
    foreach ($subscribers as $subscriber) {
      foreach ($subscriber->getSegments() as $segment) {
        if ($segment->getId() === $wooCommerceSegment->getId()) {
          $result[] = $subscriber;
        }
      }
    }
    return $result;
  }

  private function synchronizeAllCustomers(): void {
    $this->wooCommerceSegment->synchronizeCustomers(0, null, PHP_INT_MAX);
  }
}
