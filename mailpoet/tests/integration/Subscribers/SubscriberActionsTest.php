<?php declare(strict_types = 1);

namespace MailPoet\Subscribers;

use MailPoet\DI\ContainerWrapper;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\NewsletterOptionFieldEntity;
use MailPoet\Entities\ScheduledTaskEntity;
use MailPoet\Entities\SegmentEntity;
use MailPoet\Entities\SendingQueueEntity;
use MailPoet\Entities\SubscriberCustomFieldEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Newsletter\Sending\SendingQueuesRepository;
use MailPoet\Segments\SegmentsRepository;
use MailPoet\Settings\SettingsController;
use MailPoet\Test\DataFactories\CustomField;
use MailPoet\Test\DataFactories\NewsletterOption;
use MailPoet\Test\DataFactories\Segment as SegmentFactory;
use MailPoet\Test\DataFactories\Subscriber as SubscriberFactory;
use MailPoet\UnexpectedValueException;
use MailPoetVendor\Carbon\Carbon;

class SubscriberActionsTest extends \MailPoetTest {

  /** @var array */
  private $testData;

  /** @var SegmentsRepository */
  private $segmentsRepository;

  /** @var SendingQueuesRepository */
  private $sendingQueuesRepository;

  /** @var SubscriberActions */
  private $subscriberActions;

  /** @var SettingsController */
  private $settings;

  public function _before() {
    parent::_before();
    $this->testData = [
      'first_name' => 'John',
      'last_name' => 'Mailer',
      'email' => 'john@mailpoet.com',
    ];
    $this->segmentsRepository = ContainerWrapper::getInstance()->get(SegmentsRepository::class);
    $this->subscriberActions = ContainerWrapper::getInstance()->get(SubscriberActions::class);
    $this->sendingQueuesRepository = ContainerWrapper::getInstance()->get(SendingQueuesRepository::class);
    $this->settings = SettingsController::getInstance();
    $this->settings->set('sender', [
      'name' => 'John Doe',
      'address' => 'john.doe@example.com',
    ]);
  }

  public function testItCanSubscribe() {
    $segment = $this->segmentsRepository->createOrUpdate('List #1');
    $segment2 = $this->segmentsRepository->createOrUpdate('List #2');

    [$subscriber] = $this->subscriberActions->subscribe(
      $this->testData,
      [$segment->getId(), $segment2->getId()]
    );

    verify($subscriber->getId() > 0)->equals(true);
    verify($subscriber->getSegments()->count())->equals(2);
    verify($subscriber->getEmail())->equals($this->testData['email']);
    verify($subscriber->getFirstName())->equals($this->testData['first_name']);
    verify($subscriber->getLastName())->equals($this->testData['last_name']);
    // signup confirmation is enabled by default
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_UNCONFIRMED);
    verify($subscriber->getDeletedAt())->equals(null);
  }

  public function testItSchedulesWelcomeNotificationUponSubscriptionWhenSubscriptionConfirmationIsDisabled() {
    // create segment
    $segment = $this->segmentsRepository->createOrUpdate('List #1');

    // create welcome notification newsletter and relevant scheduling options
    $newsletter = $this->createNewsletter();

    $newsletterOptions = [
      NewsletterOptionFieldEntity::NAME_EVENT => 'segment',
      NewsletterOptionFieldEntity::NAME_SEGMENT => $segment->getId(),
      NewsletterOptionFieldEntity::NAME_AFTER_TIME_TYPE => 'days',
      NewsletterOptionFieldEntity::NAME_AFTER_TIME_NUMBER => 1,
    ];
    (new NewsletterOption())->createMultipleOptions($newsletter, $newsletterOptions);

    $this->settings->set('signup_confirmation.enabled', false);
    [$subscriber] = $this->subscriberActions->subscribe($this->testData, [$segment->getId()]);
    verify($subscriber->getId() > 0)->equals(true);
    verify($subscriber->getSegments())->arrayCount(1);

    $scheduledNotification = $this->sendingQueuesRepository->findOneByNewsletterAndTaskStatus(
      $newsletter,
      ScheduledTaskEntity::STATUS_SCHEDULED
    );
    verify($scheduledNotification)->instanceOf(SendingQueueEntity::class);
  }

  public function testItDoesNotScheduleWelcomeNotificationUponSubscriptionWhenSubscriptionConfirmationIsEnabled() {
    // create segment
    $segment = $this->segmentsRepository->createOrUpdate('List #1');

    // create welcome notification newsletter and relevant scheduling options
    $newsletter = $this->createNewsletter();

    $newsletterOptions = [
      'event' => 'segment',
      'segment' => $segment->getId(),
      'afterTimeType' => 'days',
      'afterTimeNumber' => 1,
    ];
    (new NewsletterOption())->createMultipleOptions($newsletter, $newsletterOptions);

    $this->settings->set('signup_confirmation.enabled', true);
    [$subscriber] = $this->subscriberActions->subscribe($this->testData, [$segment->getId()]);
    verify($subscriber->getId() > 0)->equals(true);
    verify($subscriber->getSegments())->arrayCount(1);
    $scheduledNotification = $this->sendingQueuesRepository->findOneByNewsletterAndTaskStatus(
      $newsletter,
      ScheduledTaskEntity::STATUS_SCHEDULED
    );
    verify($scheduledNotification)->null();
  }

  public function testItCannotSubscribeWithReservedColumns() {
    $segment = $this->segmentsRepository->createOrUpdate('List #1');

    [$subscriber] = $this->subscriberActions->subscribe(
      [
        'email' => 'donald@mailpoet.com',
        'first_name' => 'Donald',
        'last_name' => 'Trump',
        // the fields below should NOT be taken into account
        'id' => 1337,
        'wp_user_id' => 7331,
        'is_woocommerce_user' => 1,
        'status' => SubscriberEntity::STATUS_SUBSCRIBED,
        'created_at' => '1984-03-09 00:00:01',
        'updated_at' => '1984-03-09 00:00:02',
        'deleted_at' => '1984-03-09 00:00:03',
      ],
      [$segment->getId()]
    );

    verify($subscriber->getId() > 0)->equals(true);
    verify($subscriber->getId())->notEquals(1337);
    verify($subscriber->getSegments())->arrayCount(1);
    verify($subscriber->getEmail())->equals('donald@mailpoet.com');
    verify($subscriber->getFirstName())->equals('Donald');
    verify($subscriber->getLastName())->equals('Trump');

    $createdAt = $subscriber->getCreatedAt();
    $this->assertInstanceOf(\DateTimeInterface::class, $createdAt);
    verify($subscriber->getWpUserId())->null();
    verify($subscriber->getIsWoocommerceUser())->equals(0);
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_UNCONFIRMED);
    verify($createdAt->format('Y-m-d H:i:s'))->notEquals('1984-03-09 00:00:01');
    verify($subscriber->getUpdatedAt()->format('Y-m-d H:i:s'))->notEquals('1984-03-09 00:00:02');
    verify($createdAt->getTimestamp())->equalsWithDelta($subscriber->getUpdatedAt()->getTimestamp(), 2);
    verify($subscriber->getDeletedAt())->null();
  }

  public function testItOverwritesSubscriberDataWhenConfirmationIsDisabled() {
    $originalSettingValue = $this->settings->get('signup_confirmation.enabled');
    $this->settings->set('signup_confirmation.enabled', false);

    $segment = $this->segmentsRepository->createOrUpdate('List #1');
    $segment2 = $this->segmentsRepository->createOrUpdate('List #2');

    $data = [
      'email' => 'some@example.com',
      'first_name' => 'Some',
      'last_name' => 'Example',
    ];

    [$subscriber] = $this->subscriberActions->subscribe(
      $data,
      [$segment->getId()]
    );

    verify($subscriber->getId() > 0)->equals(true);
    verify($subscriber->getSegments())->arrayCount(1);
    verify($subscriber->getEmail())->equals($data['email']);
    verify($subscriber->getFirstName())->equals($data['first_name']);
    verify($subscriber->getLastName())->equals($data['last_name']);

    $data2 = $data;
    $data2['first_name'] = 'Aaa';
    $data2['last_name'] = 'Bbb';

    [$subscriber] = $this->subscriberActions->subscribe(
      $data2,
      [$segment->getId(), $segment2->getId()]
    );

    verify($subscriber->getId() > 0)->equals(true);
    verify($subscriber->getSegments())->arrayCount(2);
    verify($subscriber->getEmail())->equals($data2['email']);
    verify($subscriber->getFirstName())->equals($data2['first_name']);
    verify($subscriber->getLastName())->equals($data2['last_name']);

    $this->settings->set('signup_confirmation.enabled', $originalSettingValue);
  }

  public function testItStoresUnconfirmedSubscriberDataWhenConfirmationIsEnabled() {
    $originalSettingValue = $this->settings->get('signup_confirmation.enabled');
    $this->settings->set('signup_confirmation.enabled', true);
    $customField = (new CustomField())->withName('nickname')
      ->create();

    $segment = $this->segmentsRepository->createOrUpdate('List #1');
    $segment2 = $this->segmentsRepository->createOrUpdate('List #2');

    $data = [
      'email' => 'some@example.com',
      'first_name' => 'Some',
      'last_name' => 'Example',
      'cf_' . $customField->getId() => 'My Nickname',
    ];

    [$subscriber] = $this->subscriberActions->subscribe(
      $data,
      [$segment->getId()]
    );

    verify($subscriber->getId() > 0)->equals(true);
    verify($subscriber->getSegments())->arrayCount(1);
    verify($subscriber->getEmail())->equals($data['email']);
    verify($subscriber->getFirstName())->equals($data['first_name']);
    verify($subscriber->getLastName())->equals($data['last_name']);
    $subscriberCustomField = $subscriber->getSubscriberCustomField($customField);
    $this->assertInstanceOf(SubscriberCustomFieldEntity::class, $subscriberCustomField);
    verify($subscriberCustomField->getValue())->equals($data['cf_' . $customField->getId()]);

    verify($subscriber->getUnconfirmedData())->empty();

    $data2 = $data;
    $data2['first_name'] = 'Aaa';
    $data2['last_name'] = 'Bbb';
    $data2['cf_' . $customField->getId()] = 'Ccc';

    [$subscriber] = $this->subscriberActions->subscribe(
      $data2,
      [$segment->getId(), $segment2->getId()]
    );

    verify($subscriber->getId() > 0)->equals(true);
    verify($subscriber->getSegments())->arrayCount(2);
    // fields should be left intact
    verify($subscriber->getEmail())->equals($data['email']);
    verify($subscriber->getFirstName())->equals($data['first_name']);
    verify($subscriber->getLastName())->equals($data['last_name']);
    $subscriberCustomField = $subscriber->getSubscriberCustomField($customField);
    $this->assertInstanceOf(SubscriberCustomFieldEntity::class, $subscriberCustomField);
    verify($subscriberCustomField->getValue())->equals($data['cf_' . $customField->getId()]);

    verify($subscriber->getUnconfirmedData())->notEmpty();
    verify($subscriber->getUnconfirmedData())->equals(json_encode($data2));

    // Unconfirmed data should be wiped after any direct update
    // during confirmation, manual admin editing
    $saveController = ContainerWrapper::getInstance()->get(SubscriberSaveController::class);
    $subscriber = $saveController->createOrUpdate($data2, $subscriber);
    verify($subscriber->getUnconfirmedData())->empty();

    $this->settings->set('signup_confirmation.enabled', $originalSettingValue);
  }

  public function testItDoesNotSendConfirmationOrStoreDataForAlreadySubscribedSubscriber(): void {
    $originalConfirmationSettingValue = $this->settings->get('signup_confirmation.enabled');
    $originalTimeZoneSettingValue = $this->settings->get('collect_subscriber_timezones.enabled');
    $this->settings->set('signup_confirmation.enabled', true);
    $this->settings->set('collect_subscriber_timezones.enabled', true);
    $subscriber = (new SubscriberFactory())
      ->withEmail('already-subscribed@example.com')
      ->withFirstName('Original')
      ->withLastName('Subscriber')
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->withTimeZone('America/New_York')
      ->withUnconfirmedData('{"first_name":"Stale"}')
      ->create();
    $customField = (new CustomField())
      ->withName('favorite color')
      ->withSubscriber($subscriber->getId(), 'blue')
      ->create();
    $segment = $this->segmentsRepository->createOrUpdate('Already Subscribed List');
    $this->diContainer->get(SubscriberSegmentRepository::class)->subscribeToSegments($subscriber, [$segment]);

    $confirmationEmailMailer = $this->createMock(ConfirmationEmailMailer::class);
    $confirmationEmailMailer->expects($this->never())
      ->method('sendConfirmationEmailOnce');
    $subscriberActions = $this->getServiceWithOverrides(SubscriberActions::class, [
      'confirmationEmailMailer' => $confirmationEmailMailer,
    ]);

    [$subscriber, $meta] = $subscriberActions->subscribe([
      'email' => 'already-subscribed@example.com',
      'first_name' => 'Updated',
      'last_name' => 'Person',
      'cf_' . $customField->getId() => 'red',
      SubscriberEntity::TIME_ZONE_FIELD_NAME => 'Europe/Prague',
    ], [$segment->getId()]);

    $this->entityManager->refresh($subscriber);
    verify($meta['confirmationEmailResult'])->false();
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
    verify($subscriber->getSegments())->arrayCount(1);
    verify($subscriber->getFirstName())->equals('Original');
    verify($subscriber->getLastName())->equals('Subscriber');
    verify($subscriber->getTimeZone())->equals('America/New_York');
    verify($subscriber->getUnconfirmedData())->empty();
    $subscriberCustomField = $subscriber->getSubscriberCustomField($customField);
    $this->assertInstanceOf(SubscriberCustomFieldEntity::class, $subscriberCustomField);
    verify($subscriberCustomField->getValue())->equals('blue');

    $this->settings->set('signup_confirmation.enabled', $originalConfirmationSettingValue);
    $this->settings->set('collect_subscriber_timezones.enabled', $originalTimeZoneSettingValue);
  }

  public function testItAsksSubscribedSubscriberToConfirmListsTheyAreNotIn(): void {
    $this->settings->set('signup_confirmation.enabled', true);
    $keptSegment = $this->segmentsRepository->createOrUpdate('Product updates');
    $leftSegment = $this->segmentsRepository->createOrUpdate('Weekly digest');
    $newSegment = $this->segmentsRepository->createOrUpdate('Events');
    // only the waiting lists' confirmation settings apply
    $keptSegment->setConfirmationEmailId(42);
    $keptSegment->setConfirmationPageId(7);
    $newSegment->setConfirmationPageId(9);
    $subscriber = (new SubscriberFactory())
      ->withEmail('left-a-list@example.com')
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->withSegments([$keptSegment, $leftSegment])
      ->create();
    $subscriberSegmentRepository = $this->diContainer->get(SubscriberSegmentRepository::class);
    $subscriberSegmentRepository->unsubscribeFromSegments($subscriber, [$leftSegment]);
    // all confirmation emails were used up for the original sign-up
    $subscriber->setConfirmationsCount(ConfirmationEmailMailer::MAX_CONFIRMATION_EMAILS);
    $this->entityManager->flush();

    $confirmationEmailMailer = $this->createMock(ConfirmationEmailMailer::class);
    $confirmationEmailMailer->expects($this->once())
      ->method('sendConfirmationEmailOnce')
      ->with($this->isInstanceOf(SubscriberEntity::class), null, 9, true)
      ->willReturn(true);
    $subscriberActions = $this->getServiceWithOverrides(SubscriberActions::class, [
      'confirmationEmailMailer' => $confirmationEmailMailer,
    ]);

    [$subscriber, $meta] = $subscriberActions->subscribe(
      ['email' => 'left-a-list@example.com'],
      [$keptSegment->getId(), $leftSegment->getId(), $newSegment->getId()]
    );

    $this->entityManager->refresh($subscriber);
    verify($meta['confirmationEmailResult'])->true();
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
    $statuses = [];
    foreach ($subscriber->getSubscriberSegments() as $subscriberSegment) {
      $segment = $subscriberSegment->getSegment();
      $this->assertInstanceOf(SegmentEntity::class, $segment);
      $statuses[$segment->getName()] = $subscriberSegment->getStatus();
    }
    verify($statuses)->equals([
      'Product updates' => SubscriberEntity::STATUS_SUBSCRIBED,
      'Weekly digest' => SubscriberEntity::STATUS_UNSUBSCRIBED,
    ]);
    verify(json_decode((string)$subscriber->getUnconfirmedData(), true))->equals([
      SubscriberActions::SEGMENTS_TO_CONFIRM => [$leftSegment->getId(), $newSegment->getId()],
    ]);

    // Signing up again while the list waits for confirmation keeps the email limit
    $subscriber->setConfirmationsCount(ConfirmationEmailMailer::MAX_CONFIRMATION_EMAILS);
    $this->entityManager->flush();
    [, $meta] = $subscriberActions->subscribe(['email' => 'left-a-list@example.com'], [$leftSegment->getId()]);
    verify($meta['error'] ?? null)->notEmpty();
  }

  public function testItStartsNewEmailLimitWhenNoPreviousListWaitsAnymore(): void {
    $this->settings->set('signup_confirmation.enabled', true);
    $joinedSegment = $this->segmentsRepository->createOrUpdate('Weekly digest');
    $newSegment = $this->segmentsRepository->createOrUpdate('Events');
    // the list was waiting when an admin added the subscriber to it with the bulk action
    $subscriber = (new SubscriberFactory())
      ->withEmail('joined-meanwhile@example.com')
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->withUnconfirmedData((string)json_encode([SubscriberActions::SEGMENTS_TO_CONFIRM => [$joinedSegment->getId()]]))
      ->create();
    $subscriber->setConfirmationsCount(ConfirmationEmailMailer::MAX_CONFIRMATION_EMAILS);
    $this->entityManager->flush();
    $this->diContainer->get(SubscribersRepository::class)->bulkAddToSegment($joinedSegment, [(int)$subscriber->getId()]);
    $this->entityManager->refresh($subscriber);

    $confirmationEmailMailer = $this->createMock(ConfirmationEmailMailer::class);
    $confirmationEmailMailer->expects($this->once())
      ->method('sendConfirmationEmailOnce')
      ->willReturn(true);
    $subscriberActions = $this->getServiceWithOverrides(SubscriberActions::class, [
      'confirmationEmailMailer' => $confirmationEmailMailer,
    ]);

    [$subscriber, $meta] = $subscriberActions->subscribe(['email' => 'joined-meanwhile@example.com'], [$newSegment->getId()]);

    $this->assertArrayNotHasKey('error', $meta);
    verify(json_decode((string)$subscriber->getUnconfirmedData(), true))->equals([
      SubscriberActions::SEGMENTS_TO_CONFIRM => [$newSegment->getId()],
    ]);
  }

  public function testItIgnoresTrashedListsWhenItStartsNewEmailLimit(): void {
    $this->settings->set('signup_confirmation.enabled', true);
    $trashedSegment = (new SegmentFactory())->withName('Old news')->withDeleted()->create();
    $newSegment = $this->segmentsRepository->createOrUpdate('Events');
    $trashedId = (int)$trashedSegment->getId();
    $newId = (int)$newSegment->getId();
    $subscriber = (new SubscriberFactory())
      ->withEmail('trashed-list@example.com')
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->withUnconfirmedData((string)json_encode([SubscriberActions::SEGMENTS_TO_CONFIRM => [$trashedId]]))
      ->create();
    $subscriber->setConfirmationsCount(ConfirmationEmailMailer::MAX_CONFIRMATION_EMAILS);
    $subscriberActions = $this->diContainer->get(SubscriberActions::class);

    // a trashed list alone doesn't start the limit over
    $subscriberActions->holdSegmentsForConfirmation($subscriber, [$trashedId]);
    verify($subscriber->getConfirmationsCount())->equals(ConfirmationEmailMailer::MAX_CONFIRMATION_EMAILS);

    // a trashed list that waits doesn't block a new limit for another list
    $subscriberActions->holdSegmentsForConfirmation($subscriber, [$trashedId, $newId]);
    verify($subscriber->getConfirmationsCount())->equals(0);

    // the limit keeps counting while the other list waits
    $subscriber->setConfirmationsCount(ConfirmationEmailMailer::MAX_CONFIRMATION_EMAILS);
    $subscriberActions->holdSegmentsForConfirmation($subscriber, [$trashedId, $newId]);
    verify($subscriber->getConfirmationsCount())->equals(ConfirmationEmailMailer::MAX_CONFIRMATION_EMAILS);
  }

  public function testItUsesPublicConfirmationModeForPublicSubscribes(): void {
    $this->settings->set('signup_confirmation.enabled', true);
    $confirmationEmailMailer = $this->createMock(ConfirmationEmailMailer::class);
    $confirmationEmailMailer->expects($this->once())
      ->method('sendConfirmationEmailOnce')
      ->with($this->isInstanceOf(SubscriberEntity::class), null, null, true)
      ->willReturn(false);
    $subscriberActions = $this->getServiceWithOverrides(SubscriberActions::class, [
      'confirmationEmailMailer' => $confirmationEmailMailer,
    ]);

    $segment = $this->segmentsRepository->createOrUpdate('Public Confirmation Mode');
    [$subscriber, $meta] = $subscriberActions->subscribe([
      'email' => 'public-confirmation-mode@example.com',
    ], [$segment->getId()]);

    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_UNCONFIRMED);
    verify($meta['confirmationEmailResult'])->false();
  }

  public function testCappedPublicSubscribeDoesNotRefreshLastConfirmationEmailSentAt(): void {
    $this->settings->set('signup_confirmation.enabled', true);
    $lastConfirmationEmailSentAt = Carbon::now()->subDays(3);
    $subscriber = (new SubscriberFactory())
      ->withEmail('capped-public-subscribe@example.com')
      ->withStatus(SubscriberEntity::STATUS_UNCONFIRMED)
      ->withCountConfirmations(ConfirmationEmailMailer::MAX_CONFIRMATION_EMAILS)
      ->withLastConfirmationEmailSentAt($lastConfirmationEmailSentAt)
      ->create();

    [, $meta] = $this->subscriberActions->subscribe([
      'email' => 'capped-public-subscribe@example.com',
      'first_name' => 'Updated',
    ]);

    $this->entityManager->refresh($subscriber);
    verify($meta['confirmationEmailResult'])->false();
    $this->assertArrayHasKey('error', $meta);
    verify($meta['error'])->equals(__('We\'ve already sent you a confirmation email. Please check your inbox or spam folder.', 'mailpoet'));
    verify($subscriber->getConfirmationsCount())->equals(ConfirmationEmailMailer::MAX_CONFIRMATION_EMAILS);
    $this->assertInstanceOf(\DateTimeInterface::class, $subscriber->getLastConfirmationEmailSentAt());
    verify($subscriber->getLastConfirmationEmailSentAt()->format('Y-m-d H:i:s'))->equals($lastConfirmationEmailSentAt->format('Y-m-d H:i:s'));
    verify($subscriber->getUnconfirmedData())->equals(json_encode([
      'email' => 'capped-public-subscribe@example.com',
      'first_name' => 'Updated',
    ]));
  }

  public function testFailedResubscribeStartsNewUnconfirmedCleanupGracePeriod(): void {
    $this->settings->set('signup_confirmation.enabled', true);
    $old = Carbon::now()->millisecond(0)->subYear();
    $cutoff = Carbon::now()->millisecond(0)->subDays(30);
    $subscriber = (new SubscriberFactory())
      ->withEmail('failed-resubscribe-grace-period@example.com')
      ->withStatus(SubscriberEntity::STATUS_UNSUBSCRIBED)
      ->withCreatedAt($old)
      ->withLastSubscribedAt($old)
      ->withLastConfirmationEmailSentAt($old)
      ->create();

    $confirmationEmailMailer = $this->createMock(ConfirmationEmailMailer::class);
    $confirmationEmailMailer->expects($this->once())
      ->method('sendConfirmationEmailOnce')
      ->with($this->isInstanceOf(SubscriberEntity::class), null, null, true)
      ->willReturn(false);
    $subscriberActions = $this->getServiceWithOverrides(SubscriberActions::class, [
      'confirmationEmailMailer' => $confirmationEmailMailer,
    ]);

    [, $meta] = $subscriberActions->subscribe([
      'email' => 'failed-resubscribe-grace-period@example.com',
    ]);

    verify($meta['confirmationEmailResult'])->false();
    $subscribersRepository = ContainerWrapper::getInstance()->get(SubscribersRepository::class);
    $subscribersRepository->refresh($subscriber);
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_UNCONFIRMED);
    verify($subscriber->getConfirmationsCount())->equals(0);
    verify($subscriber->getLastConfirmationEmailSentAt())->null();
    $this->assertInstanceOf(\DateTimeInterface::class, $subscriber->getLastSubscribedAt());
    verify($subscriber->getLastSubscribedAt() > $cutoff)->true();

    $deletedIds = $subscribersRepository->deleteUnconfirmedSubscribersForCleanup($cutoff, 10);

    verify($deletedIds)->empty();
    verify($subscribersRepository->findOneById($subscriber->getId()))->notNull();
  }

  public function testItDoesNotSubscribeWhenTheEmailIsNotOneString(): void {
    $this->settings->set('signup_confirmation.enabled', true);
    $subscriber = (new SubscriberFactory())
      ->withEmail('trashed-subscriber@example.com')
      ->withStatus(SubscriberEntity::STATUS_UNSUBSCRIBED)
      ->withDeletedAt(Carbon::now()->subDay())
      ->create();

    try {
      $this->subscriberActions->subscribe(['email' => ['nobody@example.com', 'trashed-subscriber@example.com']]);
      $this->fail('Expected UnexpectedValueException was not thrown.');
    } catch (UnexpectedValueException $e) {
      verify($e->getMessage())->equals('Your email address is invalid!');
    }

    $this->entityManager->refresh($subscriber);
    verify($subscriber->getDeletedAt())->notNull();
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);
  }

  /**
   * @dataProvider dataForDifferentEmails
   */
  public function testItLeavesTheFoundSubscriberAloneWhenTheEmailIsDifferent(bool $confirmationEnabled, string $storedEmail, string $submittedEmail): void {
    $this->settings->set('signup_confirmation.enabled', $confirmationEnabled);
    $segment = $this->segmentsRepository->createOrUpdate('List #1');
    $subscriber = (new SubscriberFactory())
      ->withEmail($storedEmail)
      ->withFirstName('First')
      ->withStatus(SubscriberEntity::STATUS_UNCONFIRMED)
      ->create();
    $confirmationEmailMailer = $this->createMock(ConfirmationEmailMailer::class);
    $confirmationEmailMailer->expects($this->never())->method('sendConfirmationEmailOnce');
    $subscriberActions = $this->getServiceWithOverrides(SubscriberActions::class, [
      'confirmationEmailMailer' => $confirmationEmailMailer,
    ]);

    try {
      $subscriberActions->subscribe(['email' => $submittedEmail, 'first_name' => 'Second'], [$segment->getId()]);
      $this->fail('Expected UnexpectedValueException was not thrown.');
    } catch (UnexpectedValueException $e) {
      verify($e->getMessage())->stringContainsString('can’t be used to sign up');
    }

    $this->entityManager->refresh($subscriber);
    verify($subscriber->getEmail())->same($storedEmail);
    verify($subscriber->getFirstName())->same('First');
    verify($subscriber->getStatus())->same(SubscriberEntity::STATUS_UNCONFIRMED);
    verify($subscriber->getUnconfirmedData())->null();
    verify($subscriber->getSegments()->count())->same(0);
  }

  public static function dataForDifferentEmails(): array {
    return [
      'confirmation on' => [true, 'bob@exämple.com', 'bob@example.com'],
      'confirmation off' => [false, 'bob@example.com', 'bob@exämple.com'],
      'another first letter, confirmation on' => [true, 'kate@example.com', "\u{212A}ate@example.com"],
      'another first letter, confirmation off' => [false, 'kate@example.com', "\u{212A}ate@example.com"],
    ];
  }

  public function testItFindsTheSubscriberWhenOnlyCapitalLettersDiffer(): void {
    $this->settings->set('signup_confirmation.enabled', false);
    $existing = (new SubscriberFactory())->withEmail('Bob@Exämple.com')->withFirstName('First')->create();

    [$subscriber] = $this->subscriberActions->subscribe(['email' => 'bob@EXÄMPLE.com', 'first_name' => 'Second']);

    verify($subscriber->getId())->same($existing->getId());
    verify($subscriber->getFirstName())->same('Second');
  }

  private function createNewsletter(): NewsletterEntity {
    $newsletter = new NewsletterEntity();
    $newsletter->setType(NewsletterEntity::TYPE_WELCOME);
    $newsletter->setStatus(NewsletterEntity::STATUS_ACTIVE);
    $newsletter->setSubject('Subject');
    $this->entityManager->persist($newsletter);
    $this->entityManager->flush();
    return $newsletter;
  }
}
