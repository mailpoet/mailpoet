<?php declare(strict_types = 1);

namespace MailPoet\Test\Segments;

use Codeception\Stub;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\NewsletterOptionFieldEntity;
use MailPoet\Entities\SegmentEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Entities\SubscriberSegmentEntity;
use MailPoet\Newsletter\Scheduler\WelcomeScheduler;
use MailPoet\Newsletter\Sending\SendingQueuesRepository;
use MailPoet\Segments\SegmentsRepository;
use MailPoet\Segments\WP;
use MailPoet\Settings\SettingsController;
use MailPoet\Subscribers\ConfirmationEmailMailer;
use MailPoet\Subscribers\Source;
use MailPoet\Subscribers\SubscriberSegmentRepository;
use MailPoet\Subscribers\SubscribersRepository;
use MailPoet\Subscribers\WPUserSubscriberLink;
use MailPoet\Subscription\Registration;
use MailPoet\Test\DataFactories\CustomField as CustomFieldFactory;
use MailPoet\Test\DataFactories\Newsletter as NewsletterFactory;
use MailPoet\Test\DataFactories\Segment as SegmentFactory;
use MailPoet\Test\DataFactories\Subscriber as SubscriberFactory;
use MailPoet\WooCommerce\Helper;
use MailPoet\WooCommerce\Subscription;
use MailPoet\WP\Functions;
use MailPoetVendor\Carbon\Carbon;
use MailPoetVendor\Doctrine\DBAL\ParameterType;

class WPTest extends \MailPoetTest {
  /** @var array<int> */
  private $userIds = [];

  /** @var SettingsController */
  private $settings;

  /** @var WP */
  private $wpSegment;

  /** @var SubscriberFactory */
  private $subscriberFactory;

  /** @var SubscribersRepository */
  private $subscribersRepository;

  /** @var SegmentsRepository */
  private $segmentsRepository;

  /** @var SegmentFactory */
  private $segmentFactory;

  /** @var WPUserSubscriberLink */
  private $wpUserSubscriberLink;

  public function _before(): void {
    parent::_before();
    require_once ABSPATH . 'wp-admin/includes/user.php';
    $this->settings = $this->diContainer->get(SettingsController::class);
    $this->wpSegment = $this->diContainer->get(WP::class);
    $currentTime = Carbon::now();
    Carbon::setTestNow($currentTime);
    $this->cleanData();

    $this->segmentFactory = new SegmentFactory();
    $this->segmentsRepository = $this->diContainer->get(SegmentsRepository::class);
    $this->subscriberFactory = new SubscriberFactory();
    $this->subscribersRepository = $this->diContainer->get(SubscribersRepository::class);
    $this->wpUserSubscriberLink = $this->diContainer->get(WPUserSubscriberLink::class);
  }

  public function testSynchronizeUserKeepsStatusOfOldUser(): void {
    $randomNumber = rand();
    $id = $this->insertUser($randomNumber);
    $subscriber = $this->subscriberFactory
      ->withEmail('user-sync-test' . $randomNumber . '@example.com')
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->withWpUserId($id)
      ->create();
    $this->wpSegment->synchronizeUser($id);
    $dbSubscriber = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $dbSubscriber);
    verify($dbSubscriber->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
  }

  public function testSynchronizeUserKeepsStatusOfOldSubscriber(): void {
    $randomNumber = rand();
    $subscriber = $this->subscriberFactory
      ->withEmail('user-sync-test' . $randomNumber . '@example.com')
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->create();
    $id = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUser($id);
    $dbSubscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $dbSubscriber);
    verify($dbSubscriber->getStatus())->equals($subscriber->getStatus());
  }

  public function testSynchronizeUserMarksLinkUnconfirmedWhenExistingSubscriberIsLinkedWithoutLoggedInUser(): void {
    $randomNumber = rand();
    $this->subscriberFactory
      ->withEmail('user-sync-test' . $randomNumber . '@example.com')
      ->create();
    $id = $this->insertUser($randomNumber);

    $this->wpSegment->synchronizeUser($id);

    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->true();
  }

  public function testSynchronizeUserDoesNotMarkLinkWhenLoggedInUserCreatesUserForExistingSubscriber(): void {
    $randomNumber = rand();
    $this->subscriberFactory
      ->withEmail('user-sync-test' . $randomNumber . '@example.com')
      ->create();
    $id = $this->insertUser($randomNumber);
    $admin = get_user_by('login', 'admin');
    $this->assertInstanceOf(\WP_User::class, $admin);
    wp_set_current_user($admin->ID);

    $this->wpSegment->synchronizeUser($id);

    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->false();
  }

  /**
   * @dataProvider providerAccountCreators
   */
  public function testSynchronizeUserMarksLinkWhenItCreatesTheSubscriberForAnAccountTheUserSetUp(string $createdBy, bool $expectUnconfirmed): void {
    $randomNumber = rand();
    $id = $this->insertUser($randomNumber);
    $this->setCurrentUser($createdBy, $id);

    $this->wpSegment->synchronizeUser($id);

    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->equals($expectUnconfirmed);
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getEmail())->equals('user-sync-test' . $randomNumber . '@example.com');
  }

  public static function providerAccountCreators(): array {
    return [
      'guest' => ['guest', true],
      'the user' => ['self', true],
      'an admin' => ['admin', false],
    ];
  }

  /**
   * @dataProvider providerConfirmations
   */
  public function testSynchronizeUserKeepsEmailWhenUserChangesOwnEmailUntilTheyConfirmIt(string $confirmation): void {
    $randomNumber = rand();
    $email = 'user-sync-test' . $randomNumber . '@example.com';
    $id = $this->insertUser($randomNumber);
    $this->setCurrentUser('admin', $id);
    $this->wpSegment->synchronizeUser($id);
    $this->setCurrentUser('self', $id);

    wp_update_user(['ID' => $id, 'user_email' => 'changed-' . $email]);

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getEmail())->equals($email);
    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->true();

    $this->setCurrentUser('guest', $id);
    if ($confirmation === 'password_reset') {
      $wpUser = get_userdata($id);
      $this->assertInstanceOf(\WP_User::class, $wpUser);
      do_action('password_reset', $wpUser, 'new-password');
    } else {
      do_action('woocommerce_customer_email_verified', $id);
    }

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getEmail())->equals('changed-' . $email);
    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->false();
  }

  /**
   * @dataProvider providerConfirmations
   */
  public function testConfirmingPendingAddressDoesNotSendConfirmationEmail(string $confirmation): void {
    $this->settings->set('sender', ['address' => 'sender@mailpoet.com', 'name' => 'Sender']);
    $this->settings->set('signup_confirmation.enabled', '1');
    $this->settings->set('subscribe.on_register.enabled', '1');
    $randomNumber = rand();
    $email = 'user-sync-test' . $randomNumber . '@example.com';
    $id = $this->insertUser($randomNumber);
    $this->setCurrentUser('admin', $id);
    $this->wpSegment->synchronizeUser($id);
    $this->setCurrentUser('self', $id);
    wp_update_user(['ID' => $id, 'user_email' => 'changed-' . $email]);
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_UNCONFIRMED);
    $confirmationsCount = $subscriber->getConfirmationsCount();
    $this->diContainer->get(ConfirmationEmailMailer::class)->clearSentEmailsCache();

    $this->setCurrentUser('guest', $id);
    if ($confirmation === 'password_reset') {
      $wpUser = get_userdata($id);
      $this->assertInstanceOf(\WP_User::class, $wpUser);
      do_action('password_reset', $wpUser, 'new-password');
    } else {
      do_action('woocommerce_customer_email_verified', $id);
    }

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getEmail())->equals('changed-' . $email);
    verify($subscriber->getConfirmationsCount())->equals($confirmationsCount);
  }

  public static function providerConfirmations(): array {
    return [
      'password reset' => ['password_reset'],
      'WooCommerce email verification' => ['woocommerce_customer_email_verified'],
    ];
  }

  public function testSynchronizeUserCopiesEmailChangedByAdmin(): void {
    $randomNumber = rand();
    $email = 'user-sync-test' . $randomNumber . '@example.com';
    $id = $this->insertUser($randomNumber);
    $this->setCurrentUser('admin', $id);
    $this->wpSegment->synchronizeUser($id);

    wp_update_user(['ID' => $id, 'user_email' => 'changed-' . $email]);

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getEmail())->equals('changed-' . $email);
    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->false();
  }

  public function testSynchronizeUserCopiesEmailConfirmedThroughWordPressProfile(): void {
    $randomNumber = rand();
    $email = 'user-sync-test' . $randomNumber . '@example.com';
    $id = $this->insertUser($randomNumber);
    $this->setCurrentUser('admin', $id);
    $this->wpSegment->synchronizeUser($id);
    $this->setCurrentUser('self', $id);
    update_user_meta($id, '_new_email', ['hash' => 'confirmation-hash', 'newemail' => 'changed-' . $email]);
    $_GET['newuseremail'] = 'confirmation-hash';

    try {
      wp_update_user(['ID' => $id, 'user_email' => 'changed-' . $email]);
    } finally {
      unset($_GET['newuseremail']);
    }

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getEmail())->equals('changed-' . $email);
    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->false();
  }

  public function testPasswordResetConfirmsUnconfirmedLink(): void {
    $randomNumber = rand();
    $id = $this->insertUser($randomNumber);
    $this->wpUserSubscriberLink->markUnconfirmed($id, 'user-sync-test' . $randomNumber . '@example.com');
    $wpUser = get_userdata($id);
    $this->assertInstanceOf(\WP_User::class, $wpUser);

    do_action('password_reset', $wpUser, 'new-password');

    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->false();
  }

  public function testWooCommerceEmailVerificationConfirmsUnconfirmedLink(): void {
    $randomNumber = rand();
    $id = $this->insertUser($randomNumber);
    $this->wpUserSubscriberLink->markUnconfirmed($id, 'user-sync-test' . $randomNumber . '@example.com');

    do_action('woocommerce_customer_email_verified', $id);

    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->false();
  }

  public function testSynchronizeUserMarksLinkUnconfirmedWhenUserSyncsOwnAccount(): void {
    $randomNumber = rand();
    $this->subscriberFactory
      ->withEmail('user-sync-test' . $randomNumber . '@example.com')
      ->create();
    $id = $this->insertUser($randomNumber);
    wp_set_current_user($id);

    $this->wpSegment->synchronizeUser($id);

    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->true();
  }

  public function testSynchronizeUserKeepsEmailAndNamesOfSubscriberWithUnconfirmedLink(): void {
    $randomNumber = rand();
    $email = 'user-sync-test' . $randomNumber . '@example.com';
    $subscriber = $this->subscriberFactory
      ->withEmail($email)
      ->withFirstName('Original')
      ->withLastName('Name')
      ->create();
    $id = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUser($id);

    wp_update_user(['ID' => $id, 'user_email' => 'changed-' . $email, 'first_name' => 'Changed']);

    $this->entityManager->clear();
    $dbSubscriber = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $dbSubscriber);
    verify($dbSubscriber->getEmail())->equals($email);
    verify($dbSubscriber->getFirstName())->equals('Original');
    verify($dbSubscriber->getLastName())->equals('Name');
  }

  public function testSynchronizeUsersKeepsEmailAndNamesOfSubscriberWithUnconfirmedLink(): void {
    global $wpdb;
    $randomNumber = rand();
    $email = 'user-sync-test' . $randomNumber . '@example.com';
    $subscriber = $this->subscriberFactory->withEmail($email)->create();
    $id = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUser($id);
    $this->connection->executeStatement(
      "UPDATE {$wpdb->users} SET user_email = :email, display_name = 'Changed' WHERE ID = :id",
      ['email' => 'changed-' . $email, 'id' => $id]
    );
    update_user_meta($id, 'first_name', 'Changed');
    update_user_meta($id, 'last_name', 'Changed');

    $this->wpSegment->synchronizeUsers();

    $this->entityManager->clear();
    $dbSubscriber = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $dbSubscriber);
    verify($dbSubscriber->getEmail())->equals($email);
    verify($dbSubscriber->getFirstName())->equals('');
    verify($dbSubscriber->getLastName())->equals('');
  }

  /**
   * @dataProvider providerSubscriberExistedBeforeTheAccount
   */
  public function testUserChangingOwnEmailBeforeConfirmingLetsGoOfTheSubscriber(bool $subscriberExisted): void {
    $randomNumber = rand();
    $email = 'user-sync-test' . $randomNumber . '@example.com';
    $list = $this->segmentFactory->withName('List ' . $randomNumber)->create();
    if ($subscriberExisted) {
      $this->subscriberFactory->withEmail($email)->withSegments([$list])->create();
    }
    $id = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUser($id);
    $oldSubscriber = $this->subscribersRepository->findOneBy(['email' => $email]);
    $this->assertInstanceOf(SubscriberEntity::class, $oldSubscriber);
    $oldSubscriberId = $oldSubscriber->getId();

    wp_update_user(['ID' => $id, 'user_email' => 'changed-' . $email]);
    $wpUser = get_userdata($id);
    $this->assertInstanceOf(\WP_User::class, $wpUser);
    do_action('password_reset', $wpUser, 'new-password');

    $this->entityManager->clear();
    $oldSubscriber = $this->subscribersRepository->findOneById($oldSubscriberId);
    $this->assertInstanceOf(SubscriberEntity::class, $oldSubscriber);
    verify($oldSubscriber->getEmail())->equals($email);
    verify($oldSubscriber->getWpUserId())->null();
    $linkedSubscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $linkedSubscriber);
    verify($linkedSubscriber->getEmail())->equals('changed-' . $email);
    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->false();
  }

  public function testAdminChangingEmailOfUnconfirmedAccountLetsGoOfTheSubscriber(): void {
    $randomNumber = rand();
    $email = 'user-sync-test' . $randomNumber . '@example.com';
    $id = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUser($id);
    $oldSubscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $oldSubscriber);
    $oldSubscriberId = $oldSubscriber->getId();
    $this->setCurrentUser('admin', $id);

    wp_update_user(['ID' => $id, 'user_email' => 'changed-' . $email]);

    $this->entityManager->clear();
    $oldSubscriber = $this->subscribersRepository->findOneById($oldSubscriberId);
    $this->assertInstanceOf(SubscriberEntity::class, $oldSubscriber);
    verify($oldSubscriber->getWpUserId())->null();
    $linkedSubscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $linkedSubscriber);
    verify($linkedSubscriber->getEmail())->equals('changed-' . $email);
    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->false();
  }

  public function testAdminChangingEmailOfPendingAddressMovesTheSubscriber(): void {
    $randomNumber = rand();
    $email = 'user-sync-test' . $randomNumber . '@example.com';
    $id = $this->insertUser($randomNumber);
    $this->setCurrentUser('admin', $id);
    $this->wpSegment->synchronizeUser($id);
    $this->setCurrentUser('self', $id);
    wp_update_user(['ID' => $id, 'user_email' => 'pending-' . $email]);
    $this->setCurrentUser('admin', $id);

    wp_update_user(['ID' => $id, 'user_email' => 'admin-' . $email]);

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getEmail())->equals('admin-' . $email);
    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->false();
  }

  public function testUserChangingEmailBackToConfirmedAddressKeepsTheSubscriber(): void {
    $randomNumber = rand();
    $email = 'user-sync-test' . $randomNumber . '@example.com';
    $id = $this->insertUser($randomNumber);
    $this->setCurrentUser('admin', $id);
    $this->wpSegment->synchronizeUser($id);
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriberId = $subscriber->getId();
    $this->setCurrentUser('self', $id);

    wp_update_user(['ID' => $id, 'user_email' => 'typo-' . $email]);
    wp_update_user(['ID' => $id, 'user_email' => $email]);
    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->false();
    wp_update_user(['ID' => $id, 'user_email' => 'changed-' . $email]);

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneById($subscriberId);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getWpUserId())->equals($id);
    verify($subscriber->getEmail())->equals($email);
  }

  public static function providerSubscriberExistedBeforeTheAccount(): array {
    return [
      'subscriber created for the account' => [false],
      'subscriber that existed before the account' => [true],
    ];
  }

  public function testSynchronizeUserClearsMarkWhenAdminCreatesOwnSubscriber(): void {
    $randomNumber = rand();
    $id = $this->insertUser($randomNumber);
    $this->wpUserSubscriberLink->markUnconfirmed($id, 'user-sync-test' . $randomNumber . '@example.com');
    $this->setCurrentUser('admin', $id);

    $this->wpSegment->synchronizeUser($id);

    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->false();
  }

  public function testItUnlinksSubscriberOfUnconfirmedLinkWhenWpUserIsDeleted(): void {
    $randomNumber = rand();
    $list = $this->segmentFactory->withName('Earlier list ' . $randomNumber)->create();
    $subscriber = $this->subscriberFactory
      ->withEmail('user-sync-test' . $randomNumber . '@example.com')
      ->withStatus(SubscriberEntity::STATUS_UNSUBSCRIBED)
      ->withSource(Source::FORM)
      ->withSegments([$list])
      ->create();
    $id = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUser($id);
    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->true();
    $linkedSubscriber = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $linkedSubscriber);
    $linkedSubscriber->setIsWoocommerceUser(true);
    $this->subscribersRepository->flush();

    wp_delete_user($id);

    $this->entityManager->clear();
    $unlinked = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $unlinked);
    $this->assertNull($unlinked->getWpUserId());
    $this->assertFalse($unlinked->getIsWoocommerceUser());
    $this->assertNull($unlinked->getDeletedAt());
    $this->assertSame(SubscriberEntity::STATUS_UNSUBSCRIBED, $unlinked->getStatus());
    $this->assertSame(Source::FORM, $unlinked->getSource());
    $this->assertSame([$list->getId()], array_values(array_map(function (SubscriberSegmentEntity $subscriberSegment) {
      $segment = $subscriberSegment->getSegment();
      return $segment ? $segment->getId() : null;
    }, $unlinked->getSubscriberSegments()->toArray())));
  }

  public function testItKeepsSubscriberOfUnconfirmedLinkWhenWpUserIsDeletedWithHardDeleteFilter(): void {
    $randomNumber = rand();
    // The test user registered on 2017-01-02, after this subscriber signed up
    $subscriberId = (int)$this->subscriberFactory
      ->withEmail('user-sync-test' . $randomNumber . '@example.com')
      ->withCreatedAt(new Carbon('2016-12-01 10:00:00'))
      ->create()
      ->getId();
    $id = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUser($id);

    add_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    try {
      wp_delete_user($id);
    } finally {
      remove_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    }

    $this->entityManager->clear();
    $unlinked = $this->subscribersRepository->findOneById($subscriberId);
    $this->assertInstanceOf(SubscriberEntity::class, $unlinked);
    $this->assertNull($unlinked->getWpUserId());
  }

  public function testItDeletesSubscriberCreatedForSelfRegisteredUserWithHardDeleteFilter(): void {
    // Real time, so the subscriber isn't dated before the account the sign-up creates
    Carbon::setTestNow();
    $email = 'user-sync-test-self-registered' . rand() . '@example.com';
    $this->setCurrentUser('guest', 0);
    $id = wp_insert_user(['user_login' => 'self-registered' . rand(), 'user_email' => $email, 'user_pass' => 'password']);
    $this->assertIsInt($id);
    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->true();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriberId = $subscriber->getId();
    $list = $this->segmentFactory->withName('Newsletter list ' . rand())->create();
    $this->entityManager->persist(new SubscriberSegmentEntity($list, $subscriber, SubscriberEntity::STATUS_SUBSCRIBED));
    $this->entityManager->flush();

    add_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    try {
      wp_delete_user($id);
    } finally {
      remove_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    }

    $this->entityManager->clear();
    $this->assertNull($this->subscribersRepository->findOneById($subscriberId));
  }

  public function testItDeletesSubscriberCreatedForUnconfirmedNewAddressWithHardDeleteFilter(): void {
    Carbon::setTestNow();
    $randomNumber = rand();
    $this->setCurrentUser('guest', 0);
    $id = wp_insert_user(['user_login' => 'self-registered' . $randomNumber, 'user_email' => 'signed-up' . $randomNumber . '@example.com', 'user_pass' => 'password']);
    $this->assertIsInt($id);
    // A week later, the user changes the account to an address no subscriber has
    Carbon::setTestNow(Carbon::now()->addWeek());
    $this->setCurrentUser('self', $id);
    wp_update_user(['ID' => $id, 'user_email' => 'new-address' . $randomNumber . '@example.com']);
    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->true();
    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $this->assertSame('new-address' . $randomNumber . '@example.com', $subscriber->getEmail());
    $subscriberId = $subscriber->getId();
    $this->setCurrentUser('admin', $id);

    add_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    try {
      wp_delete_user($id);
    } finally {
      remove_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    }

    $this->entityManager->clear();
    $this->assertNull($this->subscribersRepository->findOneById($subscriberId));
  }

  public function testItDeletesSignUpSubscriberAfterUserChangesAddressAndBackWithHardDeleteFilter(): void {
    Carbon::setTestNow();
    $randomNumber = rand();
    $email = 'signed-up' . $randomNumber . '@example.com';
    $this->setCurrentUser('guest', 0);
    $id = wp_insert_user(['user_login' => 'self-registered' . $randomNumber, 'user_email' => $email, 'user_pass' => 'password']);
    $this->assertIsInt($id);
    $signUpSubscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $signUpSubscriber);
    $signUpSubscriberId = $signUpSubscriber->getId();
    $this->setCurrentUser('self', $id);
    wp_update_user(['ID' => $id, 'user_email' => 'new-address' . $randomNumber . '@example.com']);
    wp_update_user(['ID' => $id, 'user_email' => $email]);
    $this->entityManager->clear();
    $linked = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $linked);
    $this->assertSame($signUpSubscriberId, $linked->getId());
    $this->setCurrentUser('admin', $id);

    add_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    try {
      wp_delete_user($id);
    } finally {
      remove_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    }

    $this->entityManager->clear();
    $this->assertNull($this->subscribersRepository->findOneById($signUpSubscriberId));
  }

  /**
   * The registration form subscribes the address before WordPress creates the account, in one request.
   *
   * @dataProvider providerSubscriberExistedBeforeTheAccount
   */
  public function testHardDeleteFilterDeletesOnlySubscriberTheRegistrationFormCreated(bool $existedBefore): void {
    Carbon::setTestNow();
    $randomNumber = rand();
    $email = 'user-sync-test-registration-form' . $randomNumber . '@example.com';
    if ($existedBefore) {
      $this->subscriberFactory->withEmail($email)->withCreatedAt(new Carbon('2016-12-01 10:00:00'))->create();
    }
    $this->setCurrentUser('guest', 0);
    $_POST['mailpoet'] = ['subscribe_on_register' => '1'];
    try {
      $this->diContainer->get(Registration::class)->onRegister(new \WP_Error(), 'registration-form' . $randomNumber, $email);
      $id = wp_insert_user(['user_login' => 'registration-form' . $randomNumber, 'user_email' => $email, 'user_pass' => 'password']);
    } finally {
      unset($_POST['mailpoet']);
    }
    $this->assertIsInt($id);
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriberId = $subscriber->getId();
    $this->setCurrentUser('admin', $id);

    add_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    try {
      wp_delete_user($id);
    } finally {
      remove_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    }

    $this->entityManager->clear();
    $this->assertSame($existedBefore, $this->subscribersRepository->findOneById($subscriberId) !== null);
  }

  public function testItDeletesOwnSubscriberWaitingOnNewAddressWithHardDeleteFilter(): void {
    $randomNumber = rand();
    $id = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUsers();
    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->false();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriberId = $subscriber->getId();
    $this->setCurrentUser('self', $id);
    wp_update_user(['ID' => $id, 'user_email' => 'new-address' . $randomNumber . '@example.com']);
    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->true();
    $this->setCurrentUser('admin', $id);

    add_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    try {
      wp_delete_user($id);
    } finally {
      remove_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    }

    $this->entityManager->clear();
    $this->assertNull($this->subscribersRepository->findOneById($subscriberId));
  }

  public function testItDeletesSubscriberTheFullSyncCreatesForUnconfirmedUserWithHardDeleteFilter(): void {
    $randomNumber = rand();
    // Registered in 2017, so the subscriber created now isn't dated at sign-up
    $id = $this->insertUser($randomNumber);
    $this->wpUserSubscriberLink->markUnconfirmed($id, 'user-sync-test' . $randomNumber . '@example.com');
    $this->wpSegment->synchronizeUsers();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriberId = $subscriber->getId();
    $this->setCurrentUser('admin', $id);

    add_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    try {
      wp_delete_user($id);
    } finally {
      remove_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    }

    $this->entityManager->clear();
    $this->assertNull($this->subscribersRepository->findOneById($subscriberId));
  }

  public function testItDeletesSignUpSubscriberOf548LinkAfterAddressChangeAndBackWithHardDeleteFilter(): void {
    Carbon::setTestNow();
    $randomNumber = rand();
    $email = 'signed-up' . $randomNumber . '@example.com';
    $existingEmail = 'existing' . $randomNumber . '@example.com';
    $this->subscriberFactory->withEmail($existingEmail)->withCreatedAt(new Carbon('2016-12-01 10:00:00'))->create();
    $this->setCurrentUser('guest', 0);
    $id = wp_insert_user(['user_login' => 'self-registered' . $randomNumber, 'user_email' => $email, 'user_pass' => 'password']);
    $this->assertIsInt($id);
    $signUpSubscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $signUpSubscriber);
    $signUpSubscriberId = $signUpSubscriber->getId();
    // 5.48.0 marked the link without a list of the user's own subscribers
    delete_metadata('user', 0, $this->wpUserSubscriberLink->getOwnSubscriberMetaKey(), '', true);
    $this->setCurrentUser('self', $id);
    wp_update_user(['ID' => $id, 'user_email' => $existingEmail]);
    wp_update_user(['ID' => $id, 'user_email' => $email]);
    $this->setCurrentUser('admin', $id);

    add_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    try {
      wp_delete_user($id);
    } finally {
      remove_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    }

    $this->entityManager->clear();
    $this->assertNull($this->subscribersRepository->findOneById($signUpSubscriberId));
  }

  public function testItKeepsExistingSubscriberTheFullSyncLinksWithHardDeleteFilter(): void {
    $randomNumber = rand();
    // The test user registered on 2017-01-02 12:31:12, ten seconds before this guest order
    $subscriberId = (int)$this->subscriberFactory
      ->withEmail('user-sync-test' . $randomNumber . '@example.com')
      ->withCreatedAt(new Carbon('2017-01-02 12:31:22'))
      ->withSource(Source::WOOCOMMERCE_USER)
      ->create()
      ->getId();
    $id = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUsers();
    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->true();
    $this->setCurrentUser('admin', $id);

    add_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    try {
      wp_delete_user($id);
    } finally {
      remove_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    }

    $this->entityManager->clear();
    $this->assertInstanceOf(SubscriberEntity::class, $this->subscribersRepository->findOneById($subscriberId));
  }

  public function testItKeepsLaterSubscriberOfUserWhoSignedUpWithExistingAddressWithHardDeleteFilter(): void {
    Carbon::setTestNow();
    $randomNumber = rand();
    $email = 'existing' . $randomNumber . '@example.com';
    $this->subscriberFactory->withEmail($email)->withCreatedAt(new Carbon('2016-12-01 10:00:00'))->create();
    $this->setCurrentUser('guest', 0);
    $id = wp_insert_user(['user_login' => 'self-registered' . $randomNumber, 'user_email' => $email, 'user_pass' => 'password']);
    $this->assertIsInt($id);
    $laterEmail = 'joined-later' . $randomNumber . '@example.com';
    $laterSubscriberId = (int)$this->subscriberFactory
      ->withEmail($laterEmail)
      ->withCreatedAt(Carbon::now()->addSeconds(10))
      ->withSource(Source::WOOCOMMERCE_USER)
      ->create()
      ->getId();
    $this->setCurrentUser('self', $id);
    wp_update_user(['ID' => $id, 'user_email' => $laterEmail]);
    $this->entityManager->clear();
    $linked = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $linked);
    $this->assertSame($laterSubscriberId, $linked->getId());
    $this->setCurrentUser('admin', $id);

    add_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    try {
      wp_delete_user($id);
    } finally {
      remove_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    }

    $this->entityManager->clear();
    $this->assertInstanceOf(SubscriberEntity::class, $this->subscribersRepository->findOneById($laterSubscriberId));
  }

  public function testItKeepsSubscriberLinkedAfterSignUpWhenWpUserIsDeletedWithHardDeleteFilter(): void {
    Carbon::setTestNow();
    $randomNumber = rand();
    $this->setCurrentUser('guest', 0);
    $id = wp_insert_user(['user_login' => 'self-registered' . $randomNumber, 'user_email' => 'signed-up' . $randomNumber . '@example.com', 'user_pass' => 'password']);
    $this->assertIsInt($id);
    $laterEmail = 'joined-later' . $randomNumber . '@example.com';
    $laterSubscriberId = (int)$this->subscriberFactory
      ->withEmail($laterEmail)
      ->withCreatedAt(Carbon::now()->addSeconds(10))
      ->withSource(Source::WOOCOMMERCE_USER)
      ->create()
      ->getId();
    $this->setCurrentUser('self', $id);
    wp_update_user(['ID' => $id, 'user_email' => $laterEmail]);
    $this->entityManager->clear();
    $linked = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $linked);
    $this->assertSame($laterSubscriberId, $linked->getId());
    $this->setCurrentUser('admin', $id);

    add_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    try {
      wp_delete_user($id);
    } finally {
      remove_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    }

    $this->entityManager->clear();
    $kept = $this->subscribersRepository->findOneById($laterSubscriberId);
    $this->assertInstanceOf(SubscriberEntity::class, $kept);
    $this->assertNull($kept->getWpUserId());
  }

  public function testItTrashesSubscriberOfDeletedWpUserAgainWhenUnconfirmedLinkIsDeleted(): void {
    $randomNumber = rand();
    $deletedAt = Carbon::now()->subDays(10)->millisecond(0);
    $subscriberId = (int)$this->subscriberFactory
      ->withEmail('user-sync-test' . $randomNumber . '@example.com')
      ->withStatus(SubscriberEntity::STATUS_UNSUBSCRIBED)
      ->withSource(Source::WORDPRESS_USER_DELETED)
      ->withDeletedAt($deletedAt)
      ->create()
      ->getId();
    $id = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUser($id);
    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->true();
    $this->entityManager->clear();
    $linked = $this->subscribersRepository->findOneById($subscriberId);
    $this->assertInstanceOf(SubscriberEntity::class, $linked);
    $this->assertNull($linked->getDeletedAt());

    wp_delete_user($id);

    $this->entityManager->clear();
    $unlinked = $this->subscribersRepository->findOneById($subscriberId);
    $this->assertInstanceOf(SubscriberEntity::class, $unlinked);
    $this->assertNull($unlinked->getWpUserId());
    $this->assertNotNull($unlinked->getDeletedAt());
    $this->assertSame(Source::WORDPRESS_USER_DELETED, $unlinked->getSource());
    $this->assertSame(SubscriberEntity::STATUS_UNSUBSCRIBED, $unlinked->getStatus());
    $this->assertCount(0, $unlinked->getSubscriberSegments());
  }

  public function testItRestoresSourceOfDeletedWpUserSubscriberWithListsWhenUnconfirmedLinkIsDeleted(): void {
    $randomNumber = rand();
    $list = $this->segmentFactory->withName('Earlier list ' . $randomNumber)->create();
    $subscriberId = (int)$this->subscriberFactory
      ->withEmail('user-sync-test' . $randomNumber . '@example.com')
      ->withSource(Source::WORDPRESS_USER_DELETED)
      ->withSegments([$list])
      ->create()
      ->getId();
    $id = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUser($id);
    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->true();

    wp_delete_user($id);

    $this->entityManager->clear();
    $unlinked = $this->subscribersRepository->findOneById($subscriberId);
    $this->assertInstanceOf(SubscriberEntity::class, $unlinked);
    $this->assertNull($unlinked->getDeletedAt());
    $this->assertSame(Source::WORDPRESS_USER_DELETED, $unlinked->getSource());
    $this->assertSame([$list->getId()], array_values(array_map(function (SubscriberSegmentEntity $subscriberSegment) {
      $segment = $subscriberSegment->getSegment();
      return $segment ? $segment->getId() : null;
    }, $unlinked->getSubscriberSegments()->toArray())));
  }

  public function testItKeepsSubscriberWithoutListsUntouchedWhenUnconfirmedLinkIsDeleted(): void {
    $randomNumber = rand();
    $subscriberId = (int)$this->subscriberFactory
      ->withEmail('user-sync-test' . $randomNumber . '@example.com')
      ->withSource(Source::FORM)
      ->create()
      ->getId();
    $id = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUser($id);
    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->true();

    wp_delete_user($id);

    $this->entityManager->clear();
    $unlinked = $this->subscribersRepository->findOneById($subscriberId);
    $this->assertInstanceOf(SubscriberEntity::class, $unlinked);
    $this->assertNull($unlinked->getDeletedAt());
    $this->assertSame(Source::FORM, $unlinked->getSource());
  }

  public function testSynchronizeUserDoesNotLinkSubscriberOfAnotherWpUser(): void {
    $randomNumber = rand();
    $emailA = 'user-sync-test' . $randomNumber . '@example.com';
    $firstUserId = $this->insertUser($randomNumber);
    $this->setCurrentUser('admin', $firstUserId);
    $this->wpSegment->synchronizeUser($firstUserId);
    $this->setCurrentUser('guest', $firstUserId);
    $firstUserSubscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $firstUserId]);
    $this->assertInstanceOf(SubscriberEntity::class, $firstUserSubscriber);
    // The first user's subscriber keeps email A when the user moves to an email that is in use
    $this->subscriberFactory->withEmail('user-sync-test-other' . $randomNumber . '@example.com')->create();
    $this->updateWPUserEmail($firstUserId, 'user-sync-test-other' . $randomNumber . '@example.com');
    clean_user_cache($firstUserId);
    $this->entityManager->clear();
    $this->wpSegment->synchronizeUser($firstUserId);

    $secondUserId = $this->insertUser();
    $this->updateWPUserEmail($secondUserId, $emailA);
    $this->wpUserSubscriberLink->markUnconfirmed($secondUserId, $emailA);
    clean_user_cache($secondUserId);
    $this->entityManager->clear();
    $this->wpSegment->synchronizeUser($secondUserId);
    $this->assertTrue($this->entityManager->isOpen());

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneById($firstUserSubscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $this->assertSame($emailA, $subscriber->getEmail());
    $this->assertSame($firstUserId, $subscriber->getWpUserId());
    verify($this->wpUserSubscriberLink->isUnconfirmed($secondUserId))->false();
  }

  public function testSynchronizeUserLinksSubscriberOfAnotherUsersUnconfirmedLink(): void {
    $randomNumber = rand();
    $email = 'user-sync-test' . $randomNumber . '@example.com';
    $subscriber = $this->subscriberFactory->withEmail($email)->create();
    $firstUserId = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUser($firstUserId);
    // The first user moves to another email; their link was never confirmed
    $this->updateWPUserEmail($firstUserId, 'user-sync-test-moved' . $randomNumber . '@example.com');
    clean_user_cache($firstUserId);
    $this->entityManager->clear();
    $this->wpSegment->synchronizeUser($firstUserId);

    $secondUserId = $this->insertUser();
    $this->updateWPUserEmail($secondUserId, $email);
    clean_user_cache($secondUserId);
    $this->entityManager->clear();
    $this->wpSegment->synchronizeUser($secondUserId);

    $this->entityManager->clear();
    $linkedSubscriber = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $linkedSubscriber);
    $this->assertSame($email, $linkedSubscriber->getEmail());
    $this->assertSame($secondUserId, $linkedSubscriber->getWpUserId());
    verify($this->wpUserSubscriberLink->isUnconfirmed($secondUserId))->true();
  }

  public function testSynchronizeUsersLinksSubscriberOfAnotherUsersUnconfirmedLink(): void {
    $randomNumber = rand();
    $email = 'user-sync-test' . $randomNumber . '@example.com';
    $subscriber = $this->subscriberFactory->withEmail($email)->create();
    $firstUserId = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUsers();
    $this->updateWPUserEmail($firstUserId, 'user-sync-test-moved' . $randomNumber . '@example.com');
    $this->wpSegment->synchronizeUsers();

    $secondUserId = $this->insertUser();
    $this->updateWPUserEmail($secondUserId, $email);
    $this->wpSegment->synchronizeUsers();

    $this->entityManager->clear();
    $linkedSubscriber = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $linkedSubscriber);
    $this->assertSame($email, $linkedSubscriber->getEmail());
    $this->assertSame($secondUserId, $linkedSubscriber->getWpUserId());
    verify($this->wpUserSubscriberLink->isUnconfirmed($secondUserId))->true();
  }

  public function testSynchronizeUsersDoesNotLinkSubscriberOfAnotherWpUser(): void {
    $randomNumber = rand();
    $emailA = 'user-sync-test' . $randomNumber . '@example.com';
    $firstUserId = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUsers();
    $firstUserSubscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $firstUserId]);
    $this->assertInstanceOf(SubscriberEntity::class, $firstUserSubscriber);
    $this->subscriberFactory->withEmail('user-sync-test-other' . $randomNumber . '@example.com')->create();
    $this->updateWPUserEmail($firstUserId, 'user-sync-test-other' . $randomNumber . '@example.com');
    $this->wpSegment->synchronizeUsers();

    $secondUserId = $this->insertUser();
    $this->updateWPUserEmail($secondUserId, $emailA);
    $this->wpSegment->synchronizeUsers();

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneById($firstUserSubscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $this->assertSame($emailA, $subscriber->getEmail());
    $this->assertSame($firstUserId, $subscriber->getWpUserId());
    verify($this->wpUserSubscriberLink->isUnconfirmed($secondUserId))->false();
  }

  public function testItKeepsSubscriberOfUnconfirmedLinkWhenWpUsersListIsTrashed(): void {
    $wpSegment = $this->segmentsRepository->getWPUsersSegment();
    $wpSegment->setDeletedAt(Carbon::now());
    $this->segmentsRepository->flush();
    $randomNumber = rand();
    $email = 'user-sync-test' . $randomNumber . '@example.com';
    $subscriberId = (int)$this->subscriberFactory
      ->withEmail($email)
      ->withStatus(SubscriberEntity::STATUS_UNSUBSCRIBED)
      ->create()
      ->getId();

    $this->entityManager->clear();
    // Syncs on set_user_role and then on user_register, like a real registration
    $id = wp_insert_user(['user_login' => 'user-sync-test' . $randomNumber, 'user_email' => $email, 'user_pass' => 'password']);
    $this->assertIsInt($id);
    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->true();

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneById($subscriberId);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $this->assertNull($subscriber->getDeletedAt());
    $this->assertSame(SubscriberEntity::STATUS_UNSUBSCRIBED, $subscriber->getStatus());
  }

  public function testRemovingUserFromSiteClearsMark(): void {
    $randomNumber = rand();
    $email = 'user-sync-test' . $randomNumber . '@example.com';
    $this->subscriberFactory->withEmail($email)->create();
    $id = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUser($id);

    do_action('remove_user_from_blog', $id);

    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->false();
  }

  public function testSynchronizeUserStatusIsSubscribedForNewUserWithSignUpConfirmationDisabled(): void {
    $this->settings->set('signup_confirmation', ['enabled' => '0']);
    $randomNumber = rand();
    $id = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUser($id);
    $wpSubscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $wpSubscriber);
    verify($wpSubscriber->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
  }

  public function testSynchronizeUserStatusIsUnconfirmedForNewUserWithSignUpConfirmationEnabled(): void {
    $this->settings->set('signup_confirmation', ['enabled' => '1']);
    $randomNumber = rand();
    $id = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUser($id);
    $wpSubscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $wpSubscriber);
    verify($wpSubscriber->getStatus())->equals(SubscriberEntity::STATUS_UNCONFIRMED);
  }

  public function testSynchronizeUsersStatusIsSubscribedForNewUsersWithSignUpConfirmationDisabled(): void {
    $this->settings->set('signup_confirmation', ['enabled' => '0']);
    $this->insertUser();
    $this->insertUser();
    $this->wpSegment->synchronizeUsers();
    $subscribers = $this->entityManager
      ->getRepository(SubscriberEntity::class)
      ->createQueryBuilder('s')
      ->where('s.email LIKE :email')
      ->setParameter('email', 'user-sync-test%')
      ->getQuery()
      ->getResult();
    verify(count($subscribers))->equals(2);
    verify($subscribers[0]->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
    verify($subscribers[1]->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
  }

  public function testSynchronizeUsersStatusIsUnconfirmedForNewUsersWithSignUpConfirmationEnabled(): void {
    $this->settings->set('signup_confirmation', ['enabled' => '1']);
    $this->insertUser();
    $this->insertUser();
    $this->wpSegment->synchronizeUsers();
    $subscribers = $this->entityManager
      ->getRepository(SubscriberEntity::class)
      ->createQueryBuilder('s')
      ->where('s.email LIKE :email')
      ->setParameter('email', 'user-sync-test%')
      ->getQuery()
      ->getResult();

    verify(count($subscribers))->equals(2);
    verify($subscribers[0]->getStatus())->equals(SubscriberEntity::STATUS_UNCONFIRMED);
    verify($subscribers[1]->getStatus())->equals(SubscriberEntity::STATUS_UNCONFIRMED);
  }

  public function testSynchronizeUsersWorksWithMismatchedEmailColumnCollation(): void {
    // Regression test for STOMAIL-8067: when wp_users.user_email and
    // mailpoet_subscribers.email use different (but compatible) collations,
    // the LEFT JOIN added in 5.26.0's insertSubscribers() raised
    // "Illegal mix of collations" and broke plugin activation.
    global $wpdb;
    $originalCollation = $this->connection->executeQuery(
      "SELECT COLLATION_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = '{$wpdb->users}'
          AND COLUMN_NAME = 'user_email'"
    )->fetchOne();
    $this->assertIsString($originalCollation);

    $mismatchCollation = $originalCollation === 'utf8mb4_unicode_ci' ? 'utf8mb4_general_ci' : 'utf8mb4_unicode_ci';
    $this->connection->executeStatement(
      "ALTER TABLE {$wpdb->users} MODIFY user_email VARCHAR(100) CHARACTER SET utf8mb4 COLLATE {$mismatchCollation} NOT NULL DEFAULT ''"
    );
    $postAlterCollation = $this->connection->executeQuery(
      "SELECT COLLATION_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = '{$wpdb->users}'
          AND COLUMN_NAME = 'user_email'"
    )->fetchOne();
    $this->assertSame($mismatchCollation, $postAlterCollation, 'ALTER did not change column collation');
    $subscribersTable = $this->entityManager->getClassMetadata(SubscriberEntity::class)->getTableName();
    $subscribersEmailCollation = $this->connection->executeQuery(
      "SELECT COLLATION_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = '{$subscribersTable}'
          AND COLUMN_NAME = 'email'"
    )->fetchOne();
    $this->assertNotSame($postAlterCollation, $subscribersEmailCollation, 'Test setup: subscribers.email should not match wp_users.user_email collation');

    try {
      // A pre-existing subscriber row guarantees the LEFT JOIN on email actually
      // evaluates the cross-collation comparison instead of short-circuiting on
      // an empty right side.
      $this->subscriberFactory
        ->withEmail('pre-existing-subscriber@example.com')
        ->create();
      $this->insertUser();
      $this->insertUser();
      $this->wpSegment->synchronizeUsers();
      verify($this->getSubscribersCount())->equals(2);
    } finally {
      $this->connection->executeStatement(
        "ALTER TABLE {$wpdb->users} MODIFY user_email VARCHAR(100) NOT NULL DEFAULT '' COLLATE {$originalCollation}"
      );
    }
  }

  public function testSynchronizeUsersMarksLinkToExistingSubscriberWithMismatchedEmailColumnCollation(): void {
    global $wpdb;
    $originalCollation = $this->connection->executeQuery(
      "SELECT COLLATION_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = '{$wpdb->users}'
          AND COLUMN_NAME = 'user_email'"
    )->fetchOne();
    $this->assertIsString($originalCollation);
    $mismatchCollation = $originalCollation === 'utf8mb4_unicode_ci' ? 'utf8mb4_general_ci' : 'utf8mb4_unicode_ci';
    $this->connection->executeStatement(
      "ALTER TABLE {$wpdb->users} MODIFY user_email VARCHAR(100) CHARACTER SET utf8mb4 COLLATE {$mismatchCollation} NOT NULL DEFAULT ''"
    );
    $subscribersTable = $this->entityManager->getClassMetadata(SubscriberEntity::class)->getTableName();
    $subscribersEmailCollation = $this->connection->executeQuery(
      "SELECT COLLATION_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = '{$subscribersTable}'
          AND COLUMN_NAME = 'email'"
    )->fetchOne();
    $this->assertNotSame($mismatchCollation, $subscribersEmailCollation, 'Test setup: subscribers.email should not match wp_users.user_email collation');

    try {
      $randomNumber = rand();
      $this->subscriberFactory
        ->withEmail('user-sync-test' . $randomNumber . '@example.com')
        ->create();
      $id = $this->insertUser($randomNumber);

      $this->wpSegment->synchronizeUsers();

      verify($this->wpUserSubscriberLink->isUnconfirmed($id))->true();
    } finally {
      $this->connection->executeStatement(
        "ALTER TABLE {$wpdb->users} MODIFY user_email VARCHAR(100) NOT NULL DEFAULT '' COLLATE {$originalCollation}"
      );
    }
  }

  public function testSynchronizeUserKeepsOtherSubscriberOnEmailChange(): void {
    $randomNumber = rand();
    // Create a WP user with email A
    $id = $this->insertUser($randomNumber);
    $emailA = 'user-sync-test' . $randomNumber . '@example.com';

    // Synchronize to create subscriber A linked to the WP user
    $this->setCurrentUser('admin', $id);
    $this->wpSegment->synchronizeUser($id);
    $subscriberA = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriberA);
    $this->assertSame($emailA, $subscriberA->getEmail());

    // Create a second, unrelated subscriber with email B, a list and a custom field value
    $emailB = 'user-sync-test-other' . $randomNumber . '@example.com';
    $list = $this->segmentFactory->withName('Other list ' . $randomNumber)->create();
    $subscriberB = $this->subscriberFactory
      ->withEmail($emailB)
      ->withStatus(SubscriberEntity::STATUS_UNSUBSCRIBED)
      ->withSegments([$list])
      ->create();
    $subscriberBId = $subscriberB->getId();
    (new CustomFieldFactory())->withName('Phone ' . $randomNumber)->withSubscriber($subscriberBId, '555-0100')->create();

    // Change the WP user's email from A to B together with their first name
    $this->updateWPUserEmail($id, $emailB);
    update_user_meta($id, 'first_name', 'Changed name');
    clean_user_cache($id);
    $this->entityManager->clear();

    // Synchronize should not throw, but should skip the email update
    $this->wpSegment->synchronizeUser($id);
    // A failed flush on the unique email key would close the entity manager
    $this->assertTrue($this->entityManager->isOpen());

    // The WP subscriber should still have email A and get the other changes
    $this->entityManager->clear();
    $updatedSubscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $updatedSubscriber);
    $this->assertSame($emailA, $updatedSubscriber->getEmail());
    $this->assertSame('Changed name', $updatedSubscriber->getFirstName());

    // The other subscriber should keep its data
    $otherSubscriber = $this->subscribersRepository->findOneById($subscriberBId);
    $this->assertInstanceOf(SubscriberEntity::class, $otherSubscriber);
    $this->assertSame($emailB, $otherSubscriber->getEmail());
    $this->assertNull($otherSubscriber->getWpUserId());
    $this->assertSame(SubscriberEntity::STATUS_UNSUBSCRIBED, $otherSubscriber->getStatus());
    $this->assertSame([$list->getId()], array_map(function (SubscriberSegmentEntity $subscriberSegment) {
      $segment = $subscriberSegment->getSegment();
      return $segment ? $segment->getId() : null;
    }, $otherSubscriber->getSubscriberSegments()->toArray()));
    $this->assertCount(1, $otherSubscriber->getSubscriberCustomFields());
  }

  public function testSynchronizeUserSkipsEmailChangeWhenDuplicateIsWooCommerceCustomer(): void {
    $randomNumber = rand();
    // Create a WP user with email A
    $id = $this->insertUser($randomNumber);
    $emailA = 'user-sync-test' . $randomNumber . '@example.com';

    // Synchronize to create subscriber A linked to the WP user
    $this->setCurrentUser('admin', $id);
    $this->wpSegment->synchronizeUser($id);
    $subscriberA = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriberA);
    $this->assertSame($emailA, $subscriberA->getEmail());

    // Create a WooCommerce customer subscriber with email B (should not be deleted)
    $emailB = 'user-sync-test-woo' . $randomNumber . '@example.com';
    $this->subscriberFactory->withEmail($emailB)->withIsWooCommerceUser()->create();

    // Change the WP user's email from A to B
    $this->updateWPUserEmail($id, $emailB);
    clean_user_cache($id);

    // Synchronize should not throw, but should skip the email update
    $this->wpSegment->synchronizeUser($id);
    // A failed flush on the unique email key would close the entity manager
    $this->assertTrue($this->entityManager->isOpen());

    // The WP subscriber should still have email A (update was skipped)
    $this->entityManager->clear();
    $updatedSubscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $updatedSubscriber);
    $this->assertSame($emailA, $updatedSubscriber->getEmail());

    // The WooCommerce subscriber should still exist
    $wooSubscriber = $this->subscribersRepository->findOneBy(['email' => $emailB]);
    $this->assertInstanceOf(SubscriberEntity::class, $wooSubscriber);
  }

  public function testItSendsConfirmationEmailWhenSignupConfirmationAndSubscribeOnRegisterEnabled(): void {
    $registration = $this->diContainer->get(Registration::class);
    $confirmationEmailMailer = $this->diContainer->get(ConfirmationEmailMailer::class);
    // Prevent confirmation emails from previous tests from interfering with this test
    $confirmationEmailMailer->clearSentEmailsCache();
    $this->settings->set('sender', [
      'address' => 'sender@mailpoet.com',
      'name' => 'Sender',
    ]);

    // signup confirmation enabled, subscribe on-register enabled, checkbox in form is checked
    $_POST = ['mailpoet' => ['subscribe_on_register_active' => '1', 'subscribe_on_register' => '1']];
    $this->settings->set('signup_confirmation.enabled', '1');
    $this->settings->set('subscribe.on_register.enabled', '1');
    $randomNumber = rand();
    $id = $this->insertUser($randomNumber);
    $user = $this->getUser((int)$id);
    $registration->onRegister([], $user['user_login'], $user['user_email']);
    $this->wpSegment->synchronizeUser($id);
    $wpSubscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $wpSubscriber);
    verify($wpSubscriber->getConfirmationsCount())->equals(1);
    verify($wpSubscriber->getStatus())->equals(SubscriberEntity::STATUS_UNCONFIRMED);
    unset($_POST['mailpoet']);

    // signup confirmation enabled, subscribe on-register enabled, checkbox in form is unchecked
    $_POST = ['mailpoet' => ['subscribe_on_register_active' => '1']];
    $this->settings->set('signup_confirmation.enabled', '1');
    $this->settings->set('subscribe.on_register.enabled', '1');
    $randomNumber = rand();
    $id = $this->insertUser($randomNumber);
    $user = $this->getUser((int)$id);
    $registration->onRegister([], $user['user_login'], $user['user_email']);
    $this->wpSegment->synchronizeUser($id);
    $wpSubscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $wpSubscriber);
    verify($wpSubscriber->getConfirmationsCount())->equals(0);
    verify($wpSubscriber->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);
    unset($_POST['mailpoet']);

    // signup confirmation disabled, subscribe on-register enabled
    $this->settings->set('signup_confirmation.enabled', '0');
    $this->settings->set('subscribe.on_register.enabled', '1');
    $randomNumber = rand();
    $id = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUser($id);
    $user = $this->getUser((int)$id);
    $registration->onRegister([], $user['user_login'], $user['user_email']);
    $wpSubscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $wpSubscriber);
    verify($wpSubscriber->getConfirmationsCount())->equals(0);
    verify($wpSubscriber->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);

    // signup confirmation enabled, subscribe on-register disabled
    $this->settings->set('signup_confirmation.enabled', '1');
    $this->settings->set('subscribe.on_register.enabled', '0');
    $randomNumber = rand();
    $id = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUser($id);
    $wpSubscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $wpSubscriber);
    verify($wpSubscriber->getConfirmationsCount())->equals(0);
    verify($wpSubscriber->getStatus())->equals(SubscriberEntity::STATUS_UNCONFIRMED);
  }

  public function testItSynchronizeNewUsers(): void {
    $this->insertUser();
    $this->insertUser();
    $this->wpSegment->synchronizeUsers();
    $this->insertUser();
    $this->wpSegment->synchronizeUsers();
    $subscribersCount = $this->getSubscribersCount();
    verify($subscribersCount)->equals(3);
  }

  public function testItSynchronizesPresubscribedUsers(): void {
    $randomNumber = 12345;
    $subscriber = $this->subscriberFactory
      ->withEmail('user-sync-test' . $randomNumber . '@example.com')
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->create();
    $id = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUsers();
    $wpSubscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $wpSubscriber);
    verify($wpSubscriber)->notEmpty();
    verify($wpSubscriber->getId())->equals($subscriber->getId());
    verify($wpSubscriber->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
  }

  public function testSynchronizeUsersMarksLinkToExistingSubscriberUnconfirmed(): void {
    $randomNumber = rand();
    $this->subscriberFactory
      ->withEmail('user-sync-test' . $randomNumber . '@example.com')
      ->create();
    $id = $this->insertUser($randomNumber);

    $this->wpSegment->synchronizeUsers();

    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->true();
  }

  public function testSynchronizeUsersDoesNotMarkUserItCreatesSubscriberFor(): void {
    $id = $this->insertUser(rand());

    $this->wpSegment->synchronizeUsers();

    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->false();
  }

  public function testSynchronizeUsersKeepsMarkWhenItCreatesOwnSubscriber(): void {
    $randomNumber = rand();
    $id = $this->insertUser($randomNumber);
    $this->wpUserSubscriberLink->markUnconfirmed($id, 'stale-user-sync-test' . $randomNumber . '@example.com');

    $this->wpSegment->synchronizeUsers();

    verify(get_user_option('mailpoet_subscriber_link_unconfirmed', $id))->equals('user-sync-test' . $randomNumber . '@example.com');
  }

  public function testItSynchronizeEmails(): void {
    $id = $this->insertUser();
    $this->wpSegment->synchronizeUsers();
    $this->updateWPUserEmail($id, 'user-sync-test-xx@email.com');
    $this->wpSegment->synchronizeUsers();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getEmail())->equals('user-sync-test-xx@email.com');
  }

  public function testRemovesUsersWithEmptyEmailsFromSunscribersDuringSynchronization(): void {
    $id = $this->insertUser();
    $this->wpSegment->synchronizeUsers();
    $this->updateWPUserEmail($id, '');
    $this->wpSegment->synchronizeUsers();
    verify($this->subscribersRepository->findOneBy(['wpUserId' => $id]))->null();
    $this->tester->deleteWPUserFromDatabase($id);
  }

  public function testRemovesUsersWithInvalidEmailsFromSunscribersDuringSynchronization(): void {
    $id = $this->insertUser();
    $this->wpSegment->synchronizeUsers();
    $this->updateWPUserEmail($id, 'ivalid.@email.com');
    $this->wpSegment->synchronizeUsers();
    verify($this->subscribersRepository->findOneBy(['wpUserId' => $id]))->null();
    $this->tester->deleteWPUserFromDatabase($id);
  }

  public function testItDoesNotSynchronizeEmptyEmailsForNewUsers(): void {
    $id = $this->insertUser();
    $this->updateWPUserEmail($id, '');
    $this->wpSegment->synchronizeUsers();
    verify($this->subscribersRepository->findOneBy(['wpUserId' => $id]))->null();
    $this->tester->deleteWPUserFromDatabase($id);
  }

  public function testItSynchronizeFirstNames(): void {
    $firstName = 'Very long name over 255 characters lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum';
    $trucantedFirstName = substr($firstName, 0, 255);

    $id = $this->insertUser();
    $this->wpSegment->synchronizeUsers();
    update_user_meta((int)$id, 'first_name', $firstName);
    $this->wpSegment->synchronizeUsers();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getFirstName())->equals($trucantedFirstName);
  }

  public function testItSynchronizeLastNames(): void {
    $lastName = 'Very long name over 255 characters lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum lorem ipsum';
    $trucantedLastName = substr($lastName, 0, 255);

    $id = $this->insertUser();
    $this->wpSegment->synchronizeUsers();
    update_user_meta((int)$id, 'last_name', $lastName);
    $this->wpSegment->synchronizeUsers();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getLastName())->equals($trucantedLastName);
  }

  public function testItSynchronizeFirstNamesUsingDisplayName(): void {
    $id = $this->insertUser();
    $this->wpSegment->synchronizeUsers();
    $this->updateWPUserDisplayName($id, 'First name');
    $this->wpSegment->synchronizeUsers();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getFirstName())->equals('First name');
  }

  public function testItSynchronizeFirstNamesFromMetaNotDisplayName(): void {
    $id = $this->insertUser();
    update_user_meta((int)$id, 'first_name', 'First name');
    $this->updateWPUserDisplayName($id, 'display_name');
    $this->wpSegment->synchronizeUsers();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getFirstName())->equals('First name');
  }

  public function testItSynchronizeSegment(): void {
    $this->insertUser();
    $this->insertUser();
    $this->insertUser();
    $this->wpSegment->synchronizeUsers();
    $subscribers = $this->subscribersRepository->findBy(['wpUserId' => $this->userIds]);
    verify(count($subscribers))->equals(3);
  }

  public function testItDoesntRemoveUsersFromTrash(): void {
    $id = $this->insertUser();
    $this->wpSegment->synchronizeUsers();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriber->setDeletedAt(Carbon::now());
    $this->subscribersRepository->persist($subscriber);
    $this->subscribersRepository->flush();
    $this->wpSegment->synchronizeUsers();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getDeletedAt())->notNull();
  }

  public function testItUnlinksSubscriberWhenWPUserIsDeletedUsingHooks(): void {
    $id = $this->insertUser();
    $this->insertUser();
    $this->wpSegment->synchronizeUsers();
    $subscribersCount = $this->getSubscribersCount();
    verify($subscribersCount)->equals(2);

    wp_delete_user((int)$id);
    $this->entityManager->clear();

    // The subscriber row is preserved; only the WP linkage is dropped.
    $subscribersCount = $this->getSubscribersCount();
    verify($subscribersCount)->equals(2);
    $stillLinked = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertNull($stillLinked);
  }

  public function testItRemovesOnlyWpUsersSegmentMembershipWhenWPUserIsDeleted(): void {
    // Insert a user directly (no hooks) and sync to MailPoet tables.
    $id = $this->insertUser();
    $this->wpSegment->synchronizeUsers();

    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriberId = $subscriber->getId();
    $this->assertNotNull($subscriberId);

    $subscriberSegmentTable = $this->entityManager
      ->getClassMetadata(SubscriberSegmentEntity::class)
      ->getTableName();
    $segmentCountRaw = $this->entityManager->getConnection()
      ->executeQuery(
        "SELECT COUNT(*) FROM $subscriberSegmentTable WHERE subscriber_id = :id",
        ['id' => $subscriberId]
      )->fetchOne();
    $this->assertEquals(1, is_numeric($segmentCountRaw) ? (int)$segmentCountRaw : 0);

    wp_delete_user((int)$id);
    $this->entityManager->clear();

    // The subscriber row survives but is unlinked from the WP user.
    $reloaded = $this->subscribersRepository->findOneById($subscriberId);
    $this->assertInstanceOf(SubscriberEntity::class, $reloaded);
    $this->assertNull($reloaded->getWpUserId());
    $this->assertSame(\MailPoet\Subscribers\Source::WORDPRESS_USER_DELETED, $reloaded->getSource());

    // The WP-Users segment_subscriber row is gone.
    $orphanedCountRaw = $this->entityManager->getConnection()
      ->executeQuery(
        "SELECT COUNT(*) FROM $subscriberSegmentTable WHERE subscriber_id = :id",
        ['id' => $subscriberId]
      )->fetchOne();
    $this->assertEquals(0, is_numeric($orphanedCountRaw) ? (int)$orphanedCountRaw : 0);
  }

  public function testItKeepsSubscriberOnOtherSegmentsWhenWPUserIsDeleted(): void {
    $id = $this->insertUser();
    $this->wpSegment->synchronizeUsers();

    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriberId = $subscriber->getId();
    $this->assertNotNull($subscriberId);
    $subscriberStatus = $subscriber->getStatus();

    // Add the subscriber to a separate, non-WP list.
    $segment = $this->segmentFactory->withName('Newsletter list')->create();
    $subscriberSegment = new SubscriberSegmentEntity($segment, $subscriber, SubscriberEntity::STATUS_SUBSCRIBED);
    $this->entityManager->persist($subscriberSegment);
    $this->entityManager->flush();

    wp_delete_user((int)$id);
    $this->entityManager->clear();

    $reloaded = $this->subscribersRepository->findOneById($subscriberId);
    $this->assertInstanceOf(SubscriberEntity::class, $reloaded);
    $this->assertNull($reloaded->getDeletedAt());
    $this->assertSame($subscriberStatus, $reloaded->getStatus());

    $segments = $reloaded->getSegments()->toArray();
    $this->assertCount(1, $segments);
    $remainingSegment = reset($segments);
    $this->assertInstanceOf(SegmentEntity::class, $remainingSegment);
    $this->assertSame($segment->getId(), $remainingSegment->getId());
  }

  public function testItTrashesSubscriberOnlyOnWpUsersSegmentWhenWPUserIsDeleted(): void {
    $id = $this->insertUser();
    $this->wpSegment->synchronizeUsers();

    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriberId = $subscriber->getId();
    $this->assertNotNull($subscriberId);

    wp_delete_user((int)$id);
    $this->entityManager->clear();

    $reloaded = $this->subscribersRepository->findOneById($subscriberId);
    $this->assertInstanceOf(SubscriberEntity::class, $reloaded);
    $this->assertInstanceOf(\DateTimeInterface::class, $reloaded->getDeletedAt());
    $this->assertSame(SubscriberEntity::STATUS_UNCONFIRMED, $reloaded->getStatus());
  }

  public function testItPreservesManualTrashStateWhenWPUserIsDeleted(): void {
    $id = $this->insertUser();
    $this->wpSegment->synchronizeUsers();

    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriberId = $subscriber->getId();
    $this->assertNotNull($subscriberId);

    // Simulate a subscriber that was already trashed manually (e.g. by an admin)
    // with a meaningful status before the WP user is deleted.
    $manualDeletedAt = new Carbon('2026-01-15 10:00:00');
    $subscriber->setStatus(SubscriberEntity::STATUS_BOUNCED);
    $subscriber->setDeletedAt($manualDeletedAt);
    $this->subscribersRepository->persist($subscriber);
    $this->subscribersRepository->flush();

    wp_delete_user((int)$id);
    $this->entityManager->clear();

    $reloaded = $this->subscribersRepository->findOneById($subscriberId);
    $this->assertInstanceOf(SubscriberEntity::class, $reloaded);
    $reloadedDeletedAt = $reloaded->getDeletedAt();
    $this->assertInstanceOf(\DateTimeInterface::class, $reloadedDeletedAt);
    $this->assertSame($manualDeletedAt->format('Y-m-d H:i:s'), $reloadedDeletedAt->format('Y-m-d H:i:s'));
    $this->assertSame(SubscriberEntity::STATUS_BOUNCED, $reloaded->getStatus());
  }

  public function testSynchronizeUserRestoresDeletedSubscriberWhenWpUserIsRecreatedWithSameEmail(): void {
    $randomNumber = rand();
    $id = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUsers();

    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriberId = $subscriber->getId();
    $this->assertNotNull($subscriberId);

    wp_delete_user((int)$id);
    $this->entityManager->clear();

    $recreatedId = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUser($recreatedId);
    $this->entityManager->clear();

    $relinked = $this->subscribersRepository->findOneById($subscriberId);
    $this->assertInstanceOf(SubscriberEntity::class, $relinked);
    $this->assertSame($recreatedId, $relinked->getWpUserId());
    $this->assertNull($relinked->getDeletedAt());
    $this->assertSame(Source::WORDPRESS_USER, $relinked->getSource());
    $this->assertSame(SubscriberEntity::STATUS_UNCONFIRMED, $relinked->getStatus());
  }

  public function testSynchronizeUsersRestoresDeletedSubscriberWhenWpUserIsRecreatedWithSameEmail(): void {
    $randomNumber = rand();
    $id = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUsers();

    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriberId = $subscriber->getId();
    $this->assertNotNull($subscriberId);

    wp_delete_user((int)$id);
    $this->entityManager->clear();

    $recreatedId = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUsers();
    $this->entityManager->clear();

    $relinked = $this->subscribersRepository->findOneById($subscriberId);
    $this->assertInstanceOf(SubscriberEntity::class, $relinked);
    $this->assertSame($recreatedId, $relinked->getWpUserId());
    $this->assertNull($relinked->getDeletedAt());
    $this->assertSame(Source::WORDPRESS_USER, $relinked->getSource());
    $this->assertSame(SubscriberEntity::STATUS_UNCONFIRMED, $relinked->getStatus());
  }

  public function testSynchronizeUserPreservesStatusWhenRelinkingUntrashedDeletedWpUser(): void {
    $randomNumber = rand();
    $id = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUsers();

    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriberId = $subscriber->getId();
    $this->assertNotNull($subscriberId);

    $segment = $this->segmentFactory->withName('Newsletter list')->create();
    $subscriberSegment = new SubscriberSegmentEntity($segment, $subscriber, SubscriberEntity::STATUS_SUBSCRIBED);
    $subscriber->setStatus(SubscriberEntity::STATUS_UNSUBSCRIBED);
    $this->entityManager->persist($subscriberSegment);
    $this->subscribersRepository->persist($subscriber);
    $this->subscribersRepository->flush();

    wp_delete_user((int)$id);
    $this->entityManager->clear();

    $recreatedId = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUser($recreatedId);
    $this->entityManager->clear();

    $relinked = $this->subscribersRepository->findOneById($subscriberId);
    $this->assertInstanceOf(SubscriberEntity::class, $relinked);
    $this->assertSame($recreatedId, $relinked->getWpUserId());
    $this->assertNull($relinked->getDeletedAt());
    $this->assertSame(Source::WORDPRESS_USER, $relinked->getSource());
    $this->assertSame(SubscriberEntity::STATUS_UNSUBSCRIBED, $relinked->getStatus());
  }

  public function testSynchronizeUsersPreservesStatusWhenRelinkingUntrashedDeletedWpUser(): void {
    $randomNumber = rand();
    $id = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUsers();

    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriberId = $subscriber->getId();
    $this->assertNotNull($subscriberId);

    $segment = $this->segmentFactory->withName('Newsletter list')->create();
    $subscriberSegment = new SubscriberSegmentEntity($segment, $subscriber, SubscriberEntity::STATUS_SUBSCRIBED);
    $subscriber->setStatus(SubscriberEntity::STATUS_BOUNCED);
    $this->entityManager->persist($subscriberSegment);
    $this->subscribersRepository->persist($subscriber);
    $this->subscribersRepository->flush();

    wp_delete_user((int)$id);
    $this->entityManager->clear();

    $recreatedId = $this->insertUser($randomNumber);
    $this->wpSegment->synchronizeUsers();
    $this->entityManager->clear();

    $relinked = $this->subscribersRepository->findOneById($subscriberId);
    $this->assertInstanceOf(SubscriberEntity::class, $relinked);
    $this->assertSame($recreatedId, $relinked->getWpUserId());
    $this->assertNull($relinked->getDeletedAt());
    $this->assertSame(Source::WORDPRESS_USER, $relinked->getSource());
    $this->assertSame(SubscriberEntity::STATUS_BOUNCED, $relinked->getStatus());
  }

  public function testItRespectsHardDeleteFilterOnWPUserDeletion(): void {
    $id = $this->insertUser();
    $this->wpSegment->synchronizeUsers();

    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriberId = $subscriber->getId();

    add_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    try {
      wp_delete_user((int)$id);
    } finally {
      remove_filter('mailpoet_delete_subscriber_on_wp_user_delete', '__return_true');
    }
    $this->entityManager->clear();

    // Filter restores legacy behavior: subscriber row is gone entirely.
    $this->assertNull($this->subscribersRepository->findOneById($subscriberId));
  }

  public function testItSynchronizesNewUsersToDisabledWPSegmentAsUnconfirmedAndTrashed(): void {
    $this->disableWpSegment();
    $this->settings->set('signup_confirmation.enabled', '1');
    $id = $this->insertUser();
    $id2 = $this->insertUser();
    $this->wpSegment->synchronizeUsers();
    $subscribersCount = $this->getSubscribersCount();
    verify($subscribersCount)->equals(2);
    $subscriber1 = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber1);
    $deletedAt1 = $subscriber1->getDeletedAt();
    $this->assertInstanceOf(\DateTimeInterface::class, $deletedAt1);
    verify($subscriber1->getStatus())->equals(SubscriberEntity::STATUS_UNCONFIRMED);
    verify($deletedAt1->getTimestamp())->equalsWithDelta(Carbon::now()->timestamp, 1);
    $subscriber2 = $this->subscribersRepository->findOneBy(['wpUserId' => $id2]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber2);
    $deletedAt2 = $subscriber2->getDeletedAt();
    $this->assertInstanceOf(\DateTimeInterface::class, $deletedAt2);
    verify($subscriber2->getStatus())->equals(SubscriberEntity::STATUS_UNCONFIRMED);
    verify($deletedAt2->getTimestamp())->equalsWithDelta(Carbon::now()->timestamp, 1);
  }

  public function testItRemovesOrphanedSubscribers(): void {
    $this->insertUser();
    $id = $this->insertUser();
    $this->wpSegment->synchronizeUsers();
    $this->tester->deleteWPUserFromDatabase($id);
    $this->wpSegment->synchronizeUsers();
    $subscribers = $this->subscribersRepository->findBy(['wpUserId' => $this->userIds]);
    verify(count($subscribers))->equals(1);
  }

  public function testItDoesntDeleteNonWPData(): void {
    $this->insertUser();
    // wp_user_id is null
    $this->subscriberFactory
      ->withFirstName('John')
      ->withLastName('John')
      ->withEmail('user-sync-test' . rand() . '@example.com')
      ->withStatus(SubscriberEntity::STATUS_UNCONFIRMED)
      ->create();

    // wp_user_id is zero
    $this->subscriberFactory
      ->withFirstName('Mike')
      ->withLastName('Mike')
      ->withEmail('user-sync-test2' . rand() . '@example.com')
      ->withWpUserId(0)
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->create();

    // email is empty
    $subscriber3 = $this->subscriberFactory
      ->withFirstName('Dave')
      ->withLastName('Dave')
      ->withEmail('user-sync-test3' . rand() . '@example.com')
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->create();

    $this->clearEmail($subscriber3);
    $this->wpSegment->synchronizeUsers();
    $subscribersCount = $this->getSubscribersCount();
    verify($subscribersCount)->equals(3);
    $dbSubscriber = $this->subscribersRepository->findOneById($subscriber3->getId());
    verify($dbSubscriber)->notEmpty();
  }

  public function testItRemovesSubscribersInWPSegmentWithoutWPId(): void {
    $wpSegment = $this->segmentsRepository->getWPUsersSegment();
    $this->assertInstanceOf(SegmentEntity::class, $wpSegment);

    $subscriber = $this->subscriberFactory
      ->withFirstName('Mike')
      ->withLastName('Mike')
      ->withEmail('user-sync-test' . rand() . '@example.com')
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->withSegments([$wpSegment])
      ->create();

    $subscribersCount = $this->getSubscribersCount();
    verify($subscribersCount)->equals(1);
    $this->wpSegment->synchronizeUsers();
    $subscribersCount = $this->getSubscribersCount();
    verify($subscribersCount)->equals(0);
  }

  public function testItKeepsSubscribersWithoutWPIdOnOtherSegments(): void {
    $wpSegment = $this->segmentsRepository->getWPUsersSegment();
    $this->assertInstanceOf(SegmentEntity::class, $wpSegment);
    $segment = $this->segmentFactory->withName('Newsletter list')->create();

    $subscriber = $this->subscriberFactory
      ->withFirstName('Mike')
      ->withLastName('Mike')
      ->withEmail('user-sync-test' . rand() . '@example.com')
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->withSegments([$wpSegment, $segment])
      ->create();
    $subscriberId = $subscriber->getId();
    $this->assertNotNull($subscriberId);

    $this->wpSegment->synchronizeUsers();
    $this->entityManager->clear();

    $reloaded = $this->subscribersRepository->findOneById($subscriberId);
    $this->assertInstanceOf(SubscriberEntity::class, $reloaded);
    $this->assertNull($reloaded->getDeletedAt());
    $segments = $reloaded->getSegments()->toArray();
    $this->assertCount(1, $segments);
    $remainingSegment = reset($segments);
    $this->assertInstanceOf(SegmentEntity::class, $remainingSegment);
    $this->assertSame($segment->getId(), $remainingSegment->getId());
  }

  public function testItRemovesSubscribersInWPSegmentWithoutEmail(): void {
    $id = $this->insertUser();
    $this->updateWPUserEmail($id, '');
    $wpSegment = $this->segmentsRepository->getWPUsersSegment();
    $this->assertInstanceOf(SegmentEntity::class, $wpSegment);

    $subscriber = $this->subscriberFactory
      ->withFirstName('Mike')
      ->withLastName('Mike')
      ->withEmail('user-sync-test' . rand() . '@example.com')
      ->withWpUserId($id)
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->withSegments([$wpSegment])
      ->create();

    $this->clearEmail($subscriber);
    $dbSubscriber = $this->subscribersRepository->findOneById($subscriber->getId());
    verify($dbSubscriber)->notEmpty();
    $this->wpSegment->synchronizeUsers();
    $this->entityManager->clear();
    $dbSubscriber = $this->subscribersRepository->findOneById($subscriber->getId());
    verify($dbSubscriber)->empty();
  }

  public function testItAddsNewUserToDisabledWpSegmentAsUnconfirmedAndTrashed(): void {
    $this->disableWpSegment();
    $id = $this->insertUser();
    $wp = Stub::make(
      $this->diContainer->get(Functions::class),
      [
        'currentFilter' => 'user_register',
      ],
      $this
    );
    $wpSegment = $this->getServiceWithOverrides(WP::class, ['wp' => $wp]);
    $wpSegment->synchronizeUser($id);
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $deletedAt = $subscriber->getDeletedAt();
    $this->assertInstanceOf(\DateTimeInterface::class, $deletedAt);
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_UNCONFIRMED);
    verify($deletedAt->getTimestamp())->equalsWithDelta(Carbon::now()->timestamp, 1);
  }

  public function testItTrashesUserRegisteredByGuestWhenWpSegmentIsDisabled(): void {
    $this->disableWpSegment();
    $email = 'user-sync-test' . rand() . '@example.com';

    $id = wp_insert_user(['user_login' => $email, 'user_email' => $email, 'user_pass' => 'password', 'role' => 'subscriber']);
    $this->assertIsInt($id);
    $this->userIds[] = $id;

    $this->entityManager->clear();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $this->assertInstanceOf(\DateTimeInterface::class, $subscriber->getDeletedAt());
    verify($this->wpUserSubscriberLink->isUnconfirmed($id))->true();
  }

  public function testItKeepsExistingSubscriberLinkedDuringRegistrationWhenWpSegmentIsDisabled(): void {
    $this->disableWpSegment();
    $randomNumber = rand();
    $existingEmail = 'existing-user-sync-test' . $randomNumber . '@example.com';
    $existing = $this->subscriberFactory->withEmail($existingEmail)->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)->create();
    $id = $this->insertUser($randomNumber);
    $wp = Stub::make($this->diContainer->get(Functions::class), ['currentFilter' => 'user_register'], $this);
    $wpSegment = $this->getServiceWithOverrides(WP::class, ['wp' => $wp]);
    $wpSegment->synchronizeUser($id);
    $oldWpUser = get_userdata($id);
    $this->assertInstanceOf(\WP_User::class, $oldWpUser);
    $this->updateWPUserEmail($id, $existingEmail);
    clean_user_cache($id);

    $wpSegment->synchronizeUser($id, $oldWpUser);

    $this->entityManager->clear();
    $existing = $this->subscribersRepository->findOneById($existing->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $existing);
    verify($existing->getWpUserId())->equals($id);
    verify($existing->getDeletedAt())->null();
    verify($existing->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
  }

  public function testItAddsNewUserWhoUncheckedOptInOnCheckoutPageAsUnconfirmed(): void {
    $id = $this->insertUser();
    $wp = Stub::make(
      $this->diContainer->get(Functions::class),
      [
        'currentFilter' => 'user_register',
      ],
      $this
    );
    $wpSegment = $this->getServiceWithOverrides(WP::class, ['wp' => $wp]);
    $_POST[Subscription::CHECKOUT_OPTIN_PRESENCE_CHECK_INPUT_NAME] = 1;
    $wpSegment->synchronizeUser($id);
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_UNCONFIRMED);
  }

  public function testItDoesNotSendConfirmationEmailForNewUserWhenWPSegmentIsDisabledOnRegisterEnabled(): void {
    $this->disableWpSegment();
    $this->settings->set('sender', [
      'address' => 'sender@mailpoet.com',
      'name' => 'Sender',
    ]);

    // signup confirmation enabled, subscribe on-register enabled
    $this->settings->set('signup_confirmation.enabled', '1');
    $this->settings->set('subscribe.on_register.enabled', '1');
    $id = $this->insertUser();
    $wp = $worker = Stub::make(
      $this->diContainer->get(Functions::class),
      [
        'currentFilter' => 'user_register',
      ],
      $this
    );
    $wpSegment = $this->getServiceWithOverrides(WP::class, ['wp' => $wp]);
    $wpSegment->synchronizeUser($id);
    $wpSubscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $wpSubscriber);
    verify($wpSubscriber->getConfirmationsCount())->equals(0);
  }

  public function testItDecodesHtmlEntitesInFirstAndLastName(): void {
    $args = [
      'user_login' => 'html-entities',
      'user_email' => 'user-sync-test-html-entities@example.com',
      'first_name' => 'Family & friends',
      'last_name' => 'Family & friends lastname',
      'role' => 'subscriber',
      'user_pass' => 'password',
    ];
    $userId = wp_insert_user($args);
    $this->assertIsNumeric($userId);
    $subscriber = $this->subscribersRepository->findOneBy(['email' => 'user-sync-test-html-entities@example.com']);
    /**
     * @var SubscriberEntity $subscriber
     */
    $firstName = $subscriber->getFirstName();
    $this->assertEquals($args['first_name'], $subscriber->getFirstName());
    $this->assertEquals($args['last_name'], $subscriber->getLastName());
    wp_delete_user($userId);
  }

  public function testItDecodesHtmlEntitesInDisplayName(): void {
    $args = [
      'user_login' => 'entities-display-name',
      'user_email' => 'user-sync-test-html-entities-display-name@example.com',
      'first_name' => '',
      'last_name' => '',
      'display_name' => 'Family & Frieds',
      'role' => 'subscriber',
      'user_pass' => 'password',
    ];

    $userId = wp_insert_user($args);
    $this->assertIsNumeric($userId);
    $subscriber = $this->subscribersRepository->findOneBy(['email' => 'user-sync-test-html-entities-display-name@example.com']);
    /**
     * @var SubscriberEntity $subscriber
     */
    $this->assertEquals($args['display_name'], $subscriber->getFirstName());
    wp_delete_user($userId);
  }

  public function testItDoesNotStoreMarkupDecodedFromWpUserNames(): void {
    $args = [
      'user_login' => 'encoded-markup-name',
      'user_email' => 'user-sync-test-encoded-markup@example.com',
      'first_name' => '&lt;img src=x onerror=alert(1)&gt;',
      'last_name' => '&lt;script&gt;alert(1)&lt;/script&gt;',
      'role' => 'subscriber',
      'user_pass' => 'password',
    ];
    $userId = wp_insert_user($args);
    $this->assertIsNumeric($userId);

    $subscriber = $this->subscribersRepository->findOneBy(['email' => $args['user_email']]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $this->assertStringNotContainsString('<img', (string)$subscriber->getFirstName());
    $this->assertStringNotContainsString('<script', (string)$subscriber->getLastName());

    wp_delete_user((int)$userId);
  }

  public function testItDoesNotStoreMarkupDecodedFromWpUserDisplayName(): void {
    $args = [
      'user_login' => 'encoded-markup-display-name',
      'user_email' => 'user-sync-test-encoded-markup-display@example.com',
      'first_name' => '',
      'last_name' => '',
      'display_name' => '&lt;img src=x onerror=alert(1)&gt;',
      'role' => 'subscriber',
      'user_pass' => 'password',
    ];
    $userId = wp_insert_user($args);
    $this->assertIsNumeric($userId);

    $subscriber = $this->subscribersRepository->findOneBy(['email' => $args['user_email']]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $this->assertStringNotContainsString('<img', (string)$subscriber->getFirstName());

    wp_delete_user((int)$userId);
  }

  public function testItDoesNotTrashNewUsersWhoHaveSomeSegmentsToDisabledWPSegment(): void {
    $this->disableWpSegment();
    $randomNumber = rand();
    $id = $this->insertUser($randomNumber);
    $segment = $this->segmentFactory->create();
    $subscriber = $this->subscriberFactory
      ->withEmail('user-sync-test' . $randomNumber . '@example.com')
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->withSegments([$segment])
      ->create();

    $wp = $worker = Stub::make(
      $this->diContainer->get(Functions::class),
      [
        'currentFilter' => 'user_register',
      ],
      $this
    );
    $wpSegment = $this->getServiceWithOverrides(WP::class, ['wp' => $wp]);
    $wpSegment->synchronizeUser($id);
    $subscriber1 = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber1);
    verify($subscriber1->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
    verify($subscriber1->getDeletedAt())->null();
  }

  public function testItSchedulesWelcomeEmailsOnlyForNewUsersAndNewRoles(): void {
    $id = $this->insertUser();
    $allRoles = $this->createWelcomeEmailForRole(WelcomeScheduler::WORDPRESS_ALL_ROLES);
    $subscriberRole = $this->createWelcomeEmailForRole('subscriber');
    $authorRole = $this->createWelcomeEmailForRole('author');
    $editorRole = $this->createWelcomeEmailForRole('editor');
    $user = get_user_by('id', $id);
    $this->assertInstanceOf(\WP_User::class, $user);

    // An existing user gets another role
    $user->add_role('author');
    $this->assertSame([0, 0, 1, 0], $this->countScheduledEmails([$allRoles, $subscriberRole, $authorRole, $editorRole]));

    // An existing user changes to a different role
    $user->set_role('editor');
    $this->assertSame([0, 0, 1, 1], $this->countScheduledEmails([$allRoles, $subscriberRole, $authorRole, $editorRole]));

    // A new user registers
    $newId = wp_insert_user(['user_login' => 'user-sync-test-new', 'user_email' => 'user-sync-test-new@example.com', 'user_pass' => 'password', 'role' => 'subscriber']);
    $this->assertIsInt($newId);
    $this->userIds[] = $newId;
    $this->assertSame([1, 1, 1, 1], $this->countScheduledEmails([$allRoles, $subscriberRole, $authorRole, $editorRole]));
  }

  public function testItSchedulesWelcomeEmailsForExistingUserWithoutRole(): void {
    $id = $this->insertUser();
    $user = get_user_by('id', $id);
    $this->assertInstanceOf(\WP_User::class, $user);
    $user->set_role('');
    $allRoles = $this->createWelcomeEmailForRole(WelcomeScheduler::WORDPRESS_ALL_ROLES);
    $authorRole = $this->createWelcomeEmailForRole('author');
    $editorRole = $this->createWelcomeEmailForRole('editor');

    $user->set_role('author');
    $this->assertSame([1, 1, 0], $this->countScheduledEmails([$allRoles, $authorRole, $editorRole]));
  }

  public function testItDoesNotTrashNewUsersWhoIsWooCustomerToDisabledWPSegment(): void {
    $this->disableWpSegment();
    $randomNumber = rand();
    $id = $this->insertUser($randomNumber);
    add_role('customer', 'customer', []);
    $wpUser = get_user_by('id', $id);
    $this->assertInstanceOf(\WP_User::class, $wpUser);
    $wpUser->add_role('customer');

    $wp = Stub::make(
      $this->diContainer->get(Functions::class),
      [
        'currentFilter' => 'user_register',
      ],
      $this
    );
    $wooHelper = Stub::make(
      $this->diContainer->get(Helper::class),
      [
        'isWooCommerceActive' => true,
      ],
      $this
    );
    $wpSegment = $this->getServiceWithOverrides(WP::class, [
      'wp' => $wp,
      'wooHelper' => $wooHelper,
    ]);
    $wpSegment->synchronizeUser($id);
    $subscriber1 = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber1);
    verify($subscriber1->getStatus())->equals(SubscriberEntity::STATUS_UNCONFIRMED);
    verify($subscriber1->getDeletedAt())->null();
    remove_role('customer');
  }

  public function testItDoesntCreateSubscriberForWPUserWithInvalidEmail() {
    $userId = wp_create_user(
      'invalid-email',
      'password',
      'editor@localhost'
    );
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $userId]);
    $this->assertNull($subscriber);
  }

  public function testItCreatesSubscriberWhenWpUserIsCreated() {
    $userId = wp_create_user(
      'editor',
      'password',
      'editor@email.com'
    );
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $userId]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $this->assertSame('editor', $subscriber->getFirstName());
    $this->assertSame('editor@email.com', $subscriber->getEmail());
  }

  public function testSyncAddsOnlyUsersOfThisSite(): void {
    $memberId = $this->insertUser();
    $otherSiteUserId = $this->insertUser();
    $this->moveUserToAnotherSite($otherSiteUserId);

    $this->wpSegment->synchronizeUsers();
    $this->entityManager->clear();

    $this->assertInstanceOf(SubscriberEntity::class, $this->subscribersRepository->findOneBy(['wpUserId' => $memberId]));
    $otherSiteSubscriber = $this->subscribersRepository->findOneBy(['email' => $this->getUser($otherSiteUserId)['user_email']]);
    if (is_multisite()) {
      verify($otherSiteSubscriber)->null();
    } else {
      $this->assertInstanceOf(SubscriberEntity::class, $otherSiteSubscriber);
      verify($otherSiteSubscriber->getWpUserId())->equals($otherSiteUserId);
    }
  }

  public function testSyncAddsUserWithDuplicateRoleRowsOnce(): void {
    global $wpdb;
    $id = $this->insertUser();
    add_user_meta($id, $wpdb->get_blog_prefix() . 'capabilities', ['subscriber' => true]);

    $this->wpSegment->synchronizeUsers();
    $this->entityManager->clear();

    $subscribers = $this->subscribersRepository->findBy(['email' => $this->getUser($id)['user_email']]);
    verify($subscribers)->arrayCount(1);
    verify($subscribers[0]->getWpUserId())->equals($id);
    verify($subscribers[0]->getSource())->equals(Source::WORDPRESS_USER);
  }

  public function testSyncDoesNotLinkSubscriberToUserOfAnotherSite(): void {
    $otherSiteUserId = $this->insertUser();
    $this->moveUserToAnotherSite($otherSiteUserId);
    $subscriber = $this->subscriberFactory
      ->withEmail($this->getUser($otherSiteUserId)['user_email'])
      ->withSegments([$this->segmentFactory->withName('Form list')->create()])
      ->create();

    $this->wpSegment->synchronizeUsers();
    $this->entityManager->clear();

    $subscriber = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    if (is_multisite()) {
      verify($subscriber->getWpUserId())->null();
      verify($this->isOnWpUsersList($subscriber))->false();
    } else {
      verify($subscriber->getWpUserId())->equals($otherSiteUserId);
      verify($this->isOnWpUsersList($subscriber))->true();
    }
  }

  public function testSyncTakesOffUserWhoNoLongerBelongsToThisSiteAndBringsThemBack(): void {
    global $wpdb;
    $id = $this->insertUser();
    $this->wpSegment->synchronizeUsers();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriber->setStatus(SubscriberEntity::STATUS_SUBSCRIBED);
    $this->subscribersRepository->flush();
    $this->moveUserToAnotherSite($id);

    $this->wpSegment->synchronizeUsers();
    $this->entityManager->clear();

    $subscriber = $this->subscribersRepository->findOneBy(['email' => $this->getUser($id)['user_email']]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
    if (is_multisite()) {
      verify($subscriber->getWpUserId())->null();
      verify($subscriber->getDeletedAt())->notNull();
      verify($subscriber->getSource())->equals(Source::WORDPRESS_USER_DELETED);
      verify($this->isOnWpUsersList($subscriber))->false();
    } else {
      verify($subscriber->getWpUserId())->equals($id);
      verify($subscriber->getDeletedAt())->null();
      verify($this->isOnWpUsersList($subscriber))->true();
    }

    add_user_meta($id, $wpdb->get_blog_prefix() . 'capabilities', ['subscriber' => true]);
    $this->wpSegment->synchronizeUsers();
    $this->entityManager->clear();

    $subscriber = $this->subscribersRepository->findOneBy(['email' => $this->getUser($id)['user_email']]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getWpUserId())->equals($id);
    verify($subscriber->getDeletedAt())->null();
    verify($subscriber->getSource())->equals(Source::WORDPRESS_USER);
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
    verify($this->isOnWpUsersList($subscriber))->true();
  }

  public function testSyncMarksLinkUnconfirmedWhenReturningUserTakesEmailOfDeletedUsersSubscriber(): void {
    global $wpdb;
    $returningUserId = $this->insertUser();
    $deletedUserId = $this->insertUser();
    $this->wpSegment->synchronizeUsers();
    $deletedUserSubscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $deletedUserId]);
    $this->assertInstanceOf(SubscriberEntity::class, $deletedUserSubscriber);
    $takenEmail = $deletedUserSubscriber->getEmail();

    $this->moveUserToAnotherSite($returningUserId);
    $this->connection->executeStatement("DELETE FROM {$wpdb->usermeta} WHERE user_id = :id", ['id' => $deletedUserId]);
    $this->connection->executeStatement("DELETE FROM {$wpdb->users} WHERE ID = :id", ['id' => $deletedUserId]);
    $this->wpSegment->synchronizeUsers();

    $this->updateWPUserEmail($returningUserId, $takenEmail);
    add_user_meta($returningUserId, $wpdb->get_blog_prefix() . 'capabilities', ['subscriber' => true]);
    $this->wpSegment->synchronizeUsers();
    $this->entityManager->clear();

    $subscriber = $this->subscribersRepository->findOneById($deletedUserSubscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    if (is_multisite()) {
      verify($subscriber->getWpUserId())->equals($returningUserId);
      verify($this->wpUserSubscriberLink->isUnconfirmed($returningUserId))->true();
    } else {
      verify($subscriber->getWpUserId())->null();
    }
  }

  public function testSynchronizeUserKeepsWooCommerceListOfUserOfAnotherSite(): void {
    $id = $this->insertUser();
    $this->wpSegment->synchronizeUsers();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriber->setIsWoocommerceUser(true);
    $this->subscribersRepository->flush();
    $wooSegment = $this->segmentsRepository->getWooCommerceSegment();
    $this->diContainer->get(SubscriberSegmentRepository::class)->subscribeToSegments($subscriber, [$wooSegment]);
    $this->moveUserToAnotherSite($id);

    $this->wpSegment->synchronizeUser($id);
    $this->entityManager->clear();

    $subscriber = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getIsWoocommerceUser())->true();
    verify($subscriber->getDeletedAt())->null();
    $isOnWooList = $this->entityManager->getRepository(SubscriberSegmentEntity::class)->findOneBy([
      'subscriber' => $subscriber,
      'segment' => $this->segmentsRepository->getWooCommerceSegment(),
    ]) instanceof SubscriberSegmentEntity;
    verify($isOnWooList)->true();
    verify($subscriber->getWpUserId())->equals(is_multisite() ? null : $id);
    verify($this->isOnWpUsersList($subscriber))->equals(!is_multisite());
  }

  public function testSynchronizeUserTrashesSubscriberItMadeForUserOfAnotherSite(): void {
    $id = $this->insertUser();
    $this->wpSegment->synchronizeUsers();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriber->setStatus(SubscriberEntity::STATUS_SUBSCRIBED);
    $this->subscribersRepository->flush();
    $this->moveUserToAnotherSite($id);

    $this->wpSegment->synchronizeUser($id);
    $this->entityManager->clear();

    $subscriber = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
    if (is_multisite()) {
      verify($subscriber->getWpUserId())->null();
      verify($subscriber->getDeletedAt())->notNull();
      verify($subscriber->getSource())->equals(Source::WORDPRESS_USER_DELETED);
      verify($this->isOnWpUsersList($subscriber))->false();
    } else {
      verify($subscriber->getWpUserId())->equals($id);
      verify($subscriber->getDeletedAt())->null();
    }
  }

  public function testSynchronizeUserLeavesTrashedSubscriberOfUserOfAnotherSiteInTheTrash(): void {
    global $wpdb;
    $id = $this->insertUser();
    $this->wpSegment->synchronizeUsers();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriber->setDeletedAt(Carbon::now()->subDay());
    $this->subscribersRepository->flush();
    $this->moveUserToAnotherSite($id);

    $this->wpSegment->synchronizeUser($id);
    $this->entityManager->clear();

    $subscriber = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getDeletedAt())->notNull();
    verify($subscriber->getSource())->equals(Source::WORDPRESS_USER);

    add_user_meta($id, $wpdb->get_blog_prefix() . 'capabilities', ['subscriber' => true]);
    $this->wpSegment->synchronizeUser($id);
    $this->entityManager->clear();

    $subscriber = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getDeletedAt())->notNull();
    verify($subscriber->getWpUserId())->equals($id);
  }

  public function testSyncLeavesTrashedSubscriberOfUserOfAnotherSiteInTheTrash(): void {
    global $wpdb;
    $id = $this->insertUser();
    $this->wpSegment->synchronizeUsers();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriber->setDeletedAt(Carbon::now()->subDay());
    $this->subscribersRepository->flush();
    $this->moveUserToAnotherSite($id);

    $this->wpSegment->synchronizeUsers();
    $this->entityManager->clear();

    $subscriber = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getDeletedAt())->notNull();
    verify($subscriber->getSource())->equals(Source::WORDPRESS_USER);

    add_user_meta($id, $wpdb->get_blog_prefix() . 'capabilities', ['subscriber' => true]);
    $this->wpSegment->synchronizeUsers();
    $this->entityManager->clear();

    $subscriber = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getDeletedAt())->notNull();
    verify($subscriber->getWpUserId())->equals($id);
  }

  public function testSyncKeepsSourceAndStatusOfOwnSubscriberLinkedToUserOfAnotherSite(): void {
    $id = $this->insertUser();
    $subscriber = $this->subscriberFactory
      ->withEmail($this->getUser($id)['user_email'])
      ->withSource(Source::FORM)
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->create();
    $this->wpSegment->synchronizeUsers();
    $this->moveUserToAnotherSite($id);

    $this->wpSegment->synchronizeUsers();
    $this->entityManager->clear();

    $subscriber = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getSource())->equals(Source::FORM);
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
    verify($subscriber->getDeletedAt())->null();
    verify($subscriber->getWpUserId())->equals(is_multisite() ? null : $id);
    verify($this->isOnWpUsersList($subscriber))->equals(!is_multisite());
  }

  public function testSyncKeepsOtherListsOfUserWhoNoLongerBelongsToThisSite(): void {
    $id = $this->insertUser();
    $this->wpSegment->synchronizeUsers();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriber->setStatus(SubscriberEntity::STATUS_SUBSCRIBED);
    $this->subscribersRepository->flush();
    $this->diContainer->get(SubscriberSegmentRepository::class)->subscribeToSegments($subscriber, [$this->segmentFactory->withName('Form list')->create()]);
    $this->moveUserToAnotherSite($id);

    $this->wpSegment->synchronizeUsers();
    $this->entityManager->clear();

    $subscriber = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getDeletedAt())->null();
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
    verify($subscriber->getSegments()->count())->equals(is_multisite() ? 1 : 2);
    verify($subscriber->getWpUserId())->equals(is_multisite() ? null : $id);
  }

  public function testSynchronizeUserDoesNotAddUserOfAnotherSite(): void {
    $id = $this->insertUser();
    $this->moveUserToAnotherSite($id);

    $this->wpSegment->synchronizeUser($id);
    $this->entityManager->clear();

    $subscriber = $this->subscribersRepository->findOneBy(['email' => $this->getUser($id)['user_email']]);
    if (is_multisite()) {
      verify($subscriber)->null();
    } else {
      $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    }
  }

  public function testUserCreatedInNetworkAdminIsTakenOffThisSiteByTheNextSync(): void {
    $this->setCurrentUser('admin', 0);
    $userId = $this->createNetworkUser('network-user', 'network-user@example.com');
    $this->wpSegment->synchronizeUsers();
    $this->entityManager->clear();

    $subscriber = $this->subscribersRepository->findOneBy(['email' => 'network-user@example.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    if (is_multisite()) {
      verify($subscriber->getWpUserId())->null();
      verify($subscriber->getDeletedAt())->notNull();
      verify($this->isOnWpUsersList($subscriber))->false();
    } else {
      verify($subscriber->getWpUserId())->equals($userId);
      verify($this->isOnWpUsersList($subscriber))->true();
    }
  }

  public function testUserCreatedInNetworkAdminKeepsExistingSubscriberAsItWas(): void {
    $this->setCurrentUser('admin', 0);
    $subscriber = $this->subscriberFactory
      ->withEmail('network-form@example.com')
      ->withSource(Source::FORM)
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->create();

    $userId = $this->createNetworkUser('network-form', 'network-form@example.com');
    $this->wpSegment->synchronizeUsers();
    $this->entityManager->clear();

    $subscriber = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getSource())->equals(Source::FORM);
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
    verify($subscriber->getDeletedAt())->null();
    verify($subscriber->getWpUserId())->equals(is_multisite() ? null : $userId);
  }

  public function testUserCreatedAndAddedToThisSiteInOneRequestKeepsOneSubscriber(): void {
    $this->setCurrentUser('admin', 0);
    $userId = $this->createNetworkUser('site-user', 'site-user@example.com');
    $this->entityManager->clear();
    $firstSubscriber = $this->subscribersRepository->findOneBy(['email' => 'site-user@example.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $firstSubscriber);

    if (is_multisite()) {
      add_user_to_blog(get_current_blog_id(), $userId, 'subscriber');
    }
    $this->entityManager->clear();

    $subscribers = $this->subscribersRepository->findBy(['email' => 'site-user@example.com']);
    verify($subscribers)->arrayCount(1);
    verify($subscribers[0]->getId())->equals($firstSubscriber->getId());
    verify($subscribers[0]->getWpUserId())->equals($userId);
    verify($subscribers[0]->getDeletedAt())->null();
    verify($subscribers[0]->getSource())->equals(Source::WORDPRESS_USER);
    verify($this->isOnWpUsersList($subscribers[0]))->true();
  }

  public function testSyncWhileSwitchedToAnotherSiteKeepsThatSitesLinkMark(): void {
    $id = $this->insertUser();
    $this->wpSegment->synchronizeUsers();
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $id]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $this->moveUserToAnotherSite($id);
    if (!is_multisite()) {
      $this->wpSegment->synchronizeUser($id);
      $this->entityManager->clear();
      verify($this->subscribersRepository->findOneBy(['wpUserId' => $id]))->instanceOf(SubscriberEntity::class);
      return;
    }
    $otherSiteId = get_current_blog_id() === 1 ? 2 : 1;
    switch_to_blog($otherSiteId);
    try {
      $this->wpUserSubscriberLink->markUnconfirmed($id, $this->getUser($id)['user_email']);
      $this->wpSegment->synchronizeUser($id);
      $isStillMarked = $this->wpUserSubscriberLink->isUnconfirmed($id);
    } finally {
      restore_current_blog();
    }
    $this->entityManager->clear();

    verify($isStillMarked)->true();
    $subscriber = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getWpUserId())->null();
    verify($this->isOnWpUsersList($subscriber))->false();
  }

  public function testUserCreatedAndUpdatedBeforeJoiningThisSiteFiresSubscribedEventsOnce(): void {
    $this->settings->set('signup_confirmation', ['enabled' => '0']);
    $this->setCurrentUser('admin', 0);
    $firedBefore = did_action('mailpoet_segment_subscribed');

    $userId = $this->createNetworkUser('rest-user', 'rest-user@example.com');
    wp_update_user(['ID' => $userId, 'first_name' => 'Rest']);
    if (is_multisite()) {
      add_user_to_blog(get_current_blog_id(), $userId, '');
    }
    $this->entityManager->clear();

    verify(did_action('mailpoet_segment_subscribed') - $firedBefore)->equals(2);
    $subscribers = $this->subscribersRepository->findBy(['email' => 'rest-user@example.com']);
    verify($subscribers)->arrayCount(1);
    verify($subscribers[0]->getWpUserId())->equals($userId);
    verify($subscribers[0]->getDeletedAt())->null();
    verify($this->isOnWpUsersList($subscribers[0]))->true();
  }

  private function createNetworkUser(string $login, string $email): int {
    $userId = is_multisite()
      ? wpmu_create_user($login, wp_generate_password(), $email)
      : wp_create_user($login, wp_generate_password(), $email);
    $this->assertIsInt($userId);
    return $userId;
  }

  public function _after(): void {
    parent::_after();
    $this->cleanData();
  }

  private function cleanData(): void {
    $this->truncateEntity(SegmentEntity::class);
    $this->truncateEntity(SubscriberEntity::class);
    $this->truncateEntity(SubscriberSegmentEntity::class);
    global $wpdb;

    $this->entityManager->getConnection()->executeQuery(
      "DELETE FROM {$wpdb->users} WHERE user_login != 'admin'"
    );

    $this->entityManager->getConnection()->executeQuery(
      "DELETE FROM {$wpdb->usermeta} WHERE user_id NOT IN (select id from {$wpdb->users})",
    );
  }

  private function getSubscribersCount(): int {
    return count($this->entityManager
      ->getRepository(SubscriberEntity::class)
      ->createQueryBuilder('s')
      ->where('s.email LIKE :email')
      ->setParameter('email', 'user-sync-test%')
      ->getQuery()
      ->getResult());
  }

  private function createWelcomeEmailForRole(string $role): NewsletterEntity {
    return (new NewsletterFactory())
      ->withType(NewsletterEntity::TYPE_WELCOME)
      ->withActiveStatus()
      ->withOptions([
        NewsletterOptionFieldEntity::NAME_EVENT => 'user',
        NewsletterOptionFieldEntity::NAME_ROLE => $role,
        NewsletterOptionFieldEntity::NAME_AFTER_TIME_TYPE => 'immediate',
      ])
      ->create();
  }

  /**
   * @param NewsletterEntity[] $newsletters
   * @return int[]
   */
  private function countScheduledEmails(array $newsletters): array {
    $repository = $this->diContainer->get(SendingQueuesRepository::class);
    return array_map(function (NewsletterEntity $newsletter) use ($repository): int {
      return $repository->countBy(['newsletter' => $newsletter]);
    }, $newsletters);
  }

  /**
   * Insert a user without invoking wp hooks.
   * Those tests are testing user synchronisation, so we need data in wp_users table which has not been synchronised to
   * mailpoet database yet. We cannot use wp_insert_user functions because they would do the sync on insert.
   *
   * @param int|null $number
   * @return int
   */
  private function insertUser(?int $number = null): int {
    global $wpdb;
    $numberSql = !is_null($number) ? (int)$number : 'rand()';

    $sql =
      "INSERT INTO {$wpdb->users} (user_login, user_nicename, user_email, user_registered)
        VALUES (
          CONCAT('user-sync-test', {$numberSql}),
          CONCAT('user-sync-test', {$numberSql}),
          CONCAT('user-sync-test', {$numberSql}, '@example.com'),
          '2017-01-02 12:31:12'
        )";

    $this->connection->executeStatement($sql);
    $id = $this->connection->lastInsertId();
    add_user_meta((int)$id, $wpdb->get_blog_prefix() . 'capabilities', ['subscriber' => true]);

    $this->userIds[] = (int)$id;
    return (int)$id;
  }

  private function moveUserToAnotherSite(int $id): void {
    global $wpdb;
    delete_user_meta($id, $wpdb->get_blog_prefix() . 'capabilities');
    if (is_multisite()) {
      $otherSiteId = get_current_blog_id() === 1 ? 2 : 1;
      add_user_meta($id, $wpdb->get_blog_prefix($otherSiteId) . 'capabilities', ['subscriber' => true]);
    }
  }

  private function isOnWpUsersList(SubscriberEntity $subscriber): bool {
    return $this->entityManager->getRepository(SubscriberSegmentEntity::class)->findOneBy([
      'subscriber' => $subscriber,
      'segment' => $this->segmentsRepository->getWPUsersSegment(),
    ]) instanceof SubscriberSegmentEntity;
  }

  private function setCurrentUser(string $who, int $userId): void {
    if ($who === 'admin') {
      $admin = get_user_by('login', 'admin');
      $this->assertInstanceOf(\WP_User::class, $admin);
      wp_set_current_user($admin->ID);
    } elseif ($who === 'self') {
      wp_set_current_user($userId);
    } else {
      wp_set_current_user(0);
    }
  }

  private function getUser(int $id): array {
    global $wpdb;
    $user = $this->entityManager->getConnection()->executeQuery('
      SELECT user_login, user_email, user_registered
      FROM ' . $wpdb->users . '
      WHERE id = :id
    ', ['id' => $id])->fetchAssociative();
    $this->assertIsArray($user);
    return $user;
  }

  private function updateWPUserEmail(int $id, string $email): void {
    global $wpdb;

    $this->entityManager->getConnection()->executeQuery(
      "UPDATE {$wpdb->users} SET user_email = :userEmail WHERE id = :id",
      ['userEmail' => $email, 'id' => $id],
      [ParameterType::STRING, ParameterType::INTEGER]
    );
  }

  private function updateWPUserDisplayName(int $id, string $name): void {
    global $wpdb;

    $this->entityManager->getConnection()->executeQuery(
      "UPDATE {$wpdb->users} SET display_name = :displayName WHERE id = :id",
      ['displayName' => $name, 'id' => $id],
      [ParameterType::STRING, ParameterType::INTEGER]
    );
  }

  private function clearEmail(SubscriberEntity $subscriber): void {
    $subscribersTableName = $this->subscribersRepository->getTableName();
    $this->connection->executeStatement(
      'UPDATE ' . $subscribersTableName . "
      SET `email` = '' WHERE `id` = " . $subscriber->getId()
    );
  }

  private function disableWpSegment(): void {
    $segment = $this->segmentsRepository->getWPUsersSegment();
    $this->assertInstanceOf(SegmentEntity::class, $segment);
    $segment->setDeletedAt(Carbon::now());
    $this->segmentsRepository->persist($segment);
    $this->segmentsRepository->flush();
  }
}
