<?php declare(strict_types = 1);

namespace MailPoet\Test\Subscription;

use Codeception\Stub;
use MailPoet\Config\Renderer;
use MailPoet\Cron\Workers\SendingQueue\Tasks\Links;
use MailPoet\Cron\Workers\StatsNotifications\NewsletterLinkRepository;
use MailPoet\DI\ContainerWrapper;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\SegmentEntity;
use MailPoet\Entities\SendingQueueEntity;
use MailPoet\Entities\StatisticsNewsletterEntity;
use MailPoet\Entities\StatisticsUnsubscribeEntity;
use MailPoet\Entities\SubscriberCustomFieldEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Entities\SubscriberSegmentEntity;
use MailPoet\Form\AssetsController;
use MailPoet\Newsletter\NewslettersRepository;
use MailPoet\Newsletter\Scheduler\WelcomeScheduler;
use MailPoet\Newsletter\Sending\ScheduledTasksRepository;
use MailPoet\Newsletter\Sending\SendingQueuesRepository;
use MailPoet\Router\Router;
use MailPoet\Segments\SegmentsRepository;
use MailPoet\Settings\SettingsController;
use MailPoet\Settings\TrackingConfig;
use MailPoet\Statistics\StatisticsClicksRepository;
use MailPoet\Statistics\StatisticsUnsubscribesRepository;
use MailPoet\Statistics\Track\SubscriberHandler;
use MailPoet\Statistics\Track\Unsubscribes;
use MailPoet\Statistics\UnsubscribeReasonTracker;
use MailPoet\Subscribers\LinkTokens;
use MailPoet\Subscribers\NewSubscriberNotificationMailer;
use MailPoet\Subscribers\SubscriberActions;
use MailPoet\Subscribers\SubscriberSaveController;
use MailPoet\Subscribers\SubscriberSegmentRepository;
use MailPoet\Subscribers\SubscribersRepository;
use MailPoet\Subscribers\SubscriberTimeZoneRecorder;
use MailPoet\Subscribers\TrackingConsentController;
use MailPoet\Subscribers\WPUserSubscriberLink;
use MailPoet\Subscription\ManageSubscriptionFormRenderer;
use MailPoet\Subscription\Pages;
use MailPoet\Subscription\SubscriptionUrlFactory;
use MailPoet\Test\DataFactories\CustomField;
use MailPoet\Test\DataFactories\Newsletter;
use MailPoet\Test\DataFactories\NewsletterLink;
use MailPoet\Test\DataFactories\NewsletterOption as NewsletterOptionFactory;
use MailPoet\Test\DataFactories\ScheduledTaskSubscriber as ScheduledTaskSubscriberFactory;
use MailPoet\Test\DataFactories\Segment as SegmentFactory;
use MailPoet\Test\DataFactories\StatisticsNewsletters;
use MailPoet\Test\DataFactories\Subscriber;
use MailPoet\Util\Request;
use MailPoet\WP\Functions as WPFunctions;
use MailPoetVendor\Carbon\Carbon;
use MailPoetVendor\Doctrine\ORM\EntityManager;

class PagesTest extends \MailPoetTest {
  private $testData = [];

  /** @var SubscriberEntity */
  private $subscriber;

  /** @var SubscribersRepository */
  private $subscribersRepository;

  /*** @var StatisticsUnsubscribesRepository */
  private $statisticsUnsubscribesRepository;

  /*** @var StatisticsClicksRepository */
  private $statisticsClicksRepository;

  /*** @var LinkTokens */
  private $linkTokens;

  /*** @var Links */
  private $links;

  /** @var WPUserSubscriberLink */
  private $wpUserSubscriberLink;

  /** @var int[] */
  private $wpUserIds = [];

  public function _before() {
    parent::_before();
    $this->subscribersRepository = $this->diContainer->get(SubscribersRepository::class);
    $this->statisticsUnsubscribesRepository = $this->diContainer->get(StatisticsUnsubscribesRepository::class);
    $this->statisticsClicksRepository = $this->diContainer->get(StatisticsClicksRepository::class);
    $this->subscriber = new SubscriberEntity();
    $this->subscriber->setEmail('jane.doe@example.com');
    $this->subscriber->setStatus(SubscriberEntity::STATUS_UNCONFIRMED);
    $this->subscribersRepository->persist($this->subscriber);
    $this->subscribersRepository->flush();
    $this->linkTokens = $this->diContainer->get(LinkTokens::class);
    $this->links = $this->diContainer->get(Links::class);
    $this->wpUserSubscriberLink = $this->diContainer->get(WPUserSubscriberLink::class);

    $this->testData = [
        'email' => $this->subscriber->getEmail(),

    ];
    $this->testData['email'] = $this->subscriber->getEmail();
    $this->testData['token'] = $this->linkTokens->getToken($this->subscriber);
  }

  public function _after() {
    parent::_after();
    require_once ABSPATH . 'wp-admin/includes/user.php';
    require_once ABSPATH . 'wp-admin/includes/ms.php';
    foreach ($this->wpUserIds as $wpUserId) {
      is_multisite() ? wpmu_delete_user($wpUserId) : wp_delete_user($wpUserId);
    }
    $this->wpUserIds = [];
  }

  public function testItConfirmsSubscription() {
    $newSubscriberNotificationSender = $this->makeEmpty(NewSubscriberNotificationMailer::class, ['sendWithSubscriberAndSegmentEntities' => Stub\Expected::once()]);
    $pages = $this->getPages($newSubscriberNotificationSender);
    $subscription = $pages->init(false, $this->testData, false, false);
    $subscription->confirm();

    $confirmedSubscriber = $this->subscribersRepository->findOneById($this->subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $confirmedSubscriber);
    verify($confirmedSubscriber->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
    $this->assertTrue(Carbon::parse($confirmedSubscriber->getLastSubscribedAt())->isToday());
  }

  public function testItDoesNotConfirmWhenTheEmailDiffersFromTheFoundSubscriber() {
    $pages = $this->getPages();
    $this->testData['email'] = 'jane.doe@exämple.com';

    $result = $pages->init(false, $this->testData, false, false)->confirm();

    $this->entityManager->refresh($this->subscriber);
    verify($result)->false();
    verify($this->subscriber->getStatus())->same(SubscriberEntity::STATUS_UNCONFIRMED);
  }

  public function testItConfirmsWithoutApplyingStoredDataForADifferentEmail() {
    $this->subscriber->setUnconfirmedData((string)json_encode([
      'first_name' => 'Second',
      'email' => 'jane.doe@exämple.com',
    ]));
    $this->entityManager->flush();

    $this->getPages()->init(false, $this->testData, false, false)->confirm();

    $this->entityManager->refresh($this->subscriber);
    verify($this->subscriber->getStatus())->same(SubscriberEntity::STATUS_SUBSCRIBED);
    verify($this->subscriber->getEmail())->same('jane.doe@example.com');
    verify($this->subscriber->getFirstName())->same('');
    verify($this->subscriber->getUnconfirmedData())->null();
  }

  public function testItUpdatesUnconfirmedDataWhenConfirmingSubscription() {
    $customField = (new CustomField())
      ->withName('nickname')
      ->create();

    $firstName = 'Jane';
    $lastName = 'Doe';
    $this->subscriber->setUnconfirmedData((string)json_encode([
      'first_name' => $firstName,
      'last_name' => $lastName,
      'email' => 'jane.doe@example.com',
      'cf_' . $customField->getId() => 'Nickname',
    ]));
    $this->entityManager->persist($this->subscriber);
    $this->entityManager->flush();

    $newSubscriberNotificationSender = $this->makeEmpty(NewSubscriberNotificationMailer::class, ['sendWithSubscriberAndSegmentEntities' => Stub\Expected::once()]);
    $pages = $this->getPages($newSubscriberNotificationSender);
    $subscription = $pages->init(false, $this->testData, false, false);

    $subscription->confirm();

    $confirmedSubscriber = $this->subscribersRepository->findOneById($this->subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $confirmedSubscriber);
    $this->assertSame(SubscriberEntity::STATUS_SUBSCRIBED, $confirmedSubscriber->getStatus());
    $this->assertSame($firstName, $confirmedSubscriber->getFirstName());
    $this->assertSame($lastName, $confirmedSubscriber->getLastName());
    $this->assertNull($confirmedSubscriber->getUnconfirmedData());
    $subscriberCustomField = $confirmedSubscriber->getSubscriberCustomField($customField);
    $this->assertInstanceOf(SubscriberCustomFieldEntity::class, $subscriberCustomField);
    $this->assertSame('Nickname', $subscriberCustomField->getValue());
  }

  public function testItTriggersSubscriptionConfirmedHookAfterStoredDataIsApplied() {
    $firstName = 'Jane';
    $this->subscriber->setUnconfirmedData((string)json_encode([
      'first_name' => $firstName,
      'email' => 'jane.doe@example.com',
    ]));
    $this->entityManager->persist($this->subscriber);
    $this->entityManager->flush();

    $hookCalls = 0;
    $hookSubscriberId = null;
    $hookFirstName = null;
    $wp = $this->diContainer->get(WPFunctions::class);
    $wp->removeAllActions('mailpoet_subscription_confirmed');
    $wp->addAction('mailpoet_subscription_confirmed', function (SubscriberEntity $subscriber) use (&$hookCalls, &$hookSubscriberId, &$hookFirstName) {
      $hookCalls++;
      $hookSubscriberId = $subscriber->getId();
      $hookFirstName = $subscriber->getFirstName();
    }, 10, 1);

    $newSubscriberNotificationSender = $this->makeEmpty(NewSubscriberNotificationMailer::class, ['sendWithSubscriberAndSegmentEntities' => Stub\Expected::once()]);
    $pages = $this->getPages($newSubscriberNotificationSender);
    $subscription = $pages->init(false, $this->testData, false, false);

    try {
      $subscription->confirm();
    } finally {
      $wp->removeAllActions('mailpoet_subscription_confirmed');
    }

    $this->assertSame(1, $hookCalls);
    $this->assertSame($this->subscriber->getId(), $hookSubscriberId);
    $this->assertSame($firstName, $hookFirstName);
  }

  public function testItUpdatesSubscriptionOnDuplicateAttemptButDoesntSendNotification() {
    $newSubscriberNotificationSender = $this->makeEmpty(NewSubscriberNotificationMailer::class, ['send' => Stub\Expected::never()]);
    $pages = $this->getPages($newSubscriberNotificationSender);
    $subscriber = $this->subscriber;
    $subscriber->setStatus(SubscriberEntity::STATUS_SUBSCRIBED);
    $subscriber->setFirstName('First name');
    $subscriber->setUnconfirmedData(null);
    $subscriber->setLastSubscribedAt(Carbon::now()->millisecond(0)->subDays(10));
    $subscriber->setConfirmedIp('111.111.111.111');
    $this->entityManager->flush();
    $subscription = $pages->init(false, $this->testData, false, false);

    $hookCalls = 0;
    $wp = $this->diContainer->get(WPFunctions::class);
    $wp->removeAllActions('mailpoet_subscription_confirmed');
    $wp->addAction('mailpoet_subscription_confirmed', function () use (&$hookCalls) {
      $hookCalls++;
    });
    try {
      $subscription->confirm();
    } finally {
      $wp->removeAllActions('mailpoet_subscription_confirmed');
    }

    $this->assertSame(0, $hookCalls);
    $this->entityManager->clear();
    $confirmedSubscriber = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $confirmedSubscriber);
    verify($confirmedSubscriber->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
    verify($confirmedSubscriber->getConfirmedAt())->greaterThanOrEqual(Carbon::now()->millisecond(0)->subSecond());
    verify($confirmedSubscriber->getConfirmedAt())->lessThanOrEqual(Carbon::now()->millisecond(0)->addSecond());
    verify($confirmedSubscriber->getLastSubscribedAt())->greaterThanOrEqual(Carbon::now()->millisecond(0)->subSecond());
    verify($confirmedSubscriber->getLastSubscribedAt())->lessThanOrEqual(Carbon::now()->millisecond(0)->addSecond());
    verify($confirmedSubscriber->getFirstName())->equals('First name');
  }

  public function testItAddsListsWaitingForConfirmationToSubscribedSubscriber() {
    $this->createSubscriberWithListWaitingForConfirmation();

    $newSubscriberNotificationSender = $this->makeEmpty(NewSubscriberNotificationMailer::class, ['send' => Stub\Expected::never()]);
    $pages = $this->getPages($newSubscriberNotificationSender);
    $subscription = $pages->init(false, $this->testData, false, false);

    $hookCalls = 0;
    $wp = $this->diContainer->get(WPFunctions::class);
    $wp->removeAllActions('mailpoet_subscription_confirmed');
    $wp->addAction('mailpoet_subscription_confirmed', function () use (&$hookCalls) {
      $hookCalls++;
    });
    try {
      $subscription->confirm();
    } finally {
      $wp->removeAllActions('mailpoet_subscription_confirmed');
    }

    $this->assertSame(0, $hookCalls);
    $this->entityManager->clear();
    $confirmedSubscriber = $this->subscribersRepository->findOneById($this->subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $confirmedSubscriber);
    $this->assertNull($confirmedSubscriber->getUnconfirmedData());
    $this->assertSame(0, $confirmedSubscriber->getConfirmationsCount());
    $statuses = [];
    foreach ($confirmedSubscriber->getSubscriberSegments() as $subscriberSegment) {
      $segment = $subscriberSegment->getSegment();
      $this->assertInstanceOf(SegmentEntity::class, $segment);
      $statuses[$segment->getName()] = $subscriberSegment->getStatus();
    }
    $this->assertSame([
      'Product updates' => SubscriberEntity::STATUS_SUBSCRIBED,
      'Weekly digest' => SubscriberEntity::STATUS_SUBSCRIBED,
      'Events' => SubscriberEntity::STATUS_SUBSCRIBED,
    ], $statuses);
  }

  public function testItAddsListsWaitingForConfirmationWhenTrackingFails() {
    $this->createSubscriberWithListWaitingForConfirmation();
    $subscriberHandler = $this->makeEmpty(SubscriberHandler::class, [
      'identifyByEmail' => function () {
        throw new \Exception('Cookie could not be set');
      },
    ]);
    $subscription = $this->getPages(null, null, null, $subscriberHandler)->init(false, $this->testData, false, false);

    $this->assertFalse($subscription->confirm());

    $this->entityManager->clear();
    $confirmedSubscriber = $this->subscribersRepository->findOneById($this->subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $confirmedSubscriber);
    $statuses = [];
    foreach ($confirmedSubscriber->getSubscriberSegments() as $subscriberSegment) {
      $segment = $subscriberSegment->getSegment();
      $this->assertInstanceOf(SegmentEntity::class, $segment);
      $statuses[$segment->getName()] = $subscriberSegment->getStatus();
    }
    $this->assertSame(SubscriberEntity::STATUS_SUBSCRIBED, $statuses['Weekly digest']);
  }

  private function createSubscriberWithListWaitingForConfirmation(): void {
    $keptSegment = (new SegmentFactory())->withName('Product updates')->create();
    $leftSegment = (new SegmentFactory())->withName('Weekly digest')->create();
    $newSegment = (new SegmentFactory())->withName('Events')->create();
    $subscriberSegmentRepository = $this->diContainer->get(SubscriberSegmentRepository::class);
    $subscriberSegmentRepository->subscribeToSegments($this->subscriber, [$keptSegment, $leftSegment]);
    $subscriberSegmentRepository->unsubscribeFromSegments($this->subscriber, [$leftSegment]);
    $this->subscriber->setStatus(SubscriberEntity::STATUS_SUBSCRIBED);
    $this->subscriber->setConfirmationsCount(2);
    $this->subscriber->setUnconfirmedData((string)json_encode([
      SubscriberActions::SEGMENTS_TO_CONFIRM => [$leftSegment->getId(), $newSegment->getId()],
    ]));
    $this->entityManager->flush();
  }

  public function testItSendsWelcomeNotificationUponConfirmingSubscription() {
    $scheduledTasksRepository = $this->diContainer->get(ScheduledTasksRepository::class);
    $newslettersRepository = $this->diContainer->get(NewslettersRepository::class);
    $newSubscriberNotificationSender = $this->makeEmpty(NewSubscriberNotificationMailer::class, ['sendWithSubscriberAndSegmentEntities' => Stub\Expected::once()]);
    $pages = $this->getPages($newSubscriberNotificationSender);
    $subscription = $pages->init($action = false, $this->testData, false, false);

    $segment = $this->createSegment();
    $this->createSubscriberSegment($segment);

    // create welcome notification newsletter and relevant scheduling options
    $newsletter = new NewsletterEntity();
    $newsletter->setSubject('Some subject');
    $newsletter->setType(NewsletterEntity::TYPE_WELCOME);
    $newsletter->setStatus(NewsletterEntity::STATUS_ACTIVE);
    $this->entityManager->persist($newsletter);

    $newsletterOptions = [
      'event' => 'segment',
      'segment' => $segment->getId(),
      'afterTimeType' => 'days',
      'afterTimeNumber' => 1,
    ];
    (new NewsletterOptionFactory())->createMultipleOptions($newsletter, $newsletterOptions);

    // confirm subscription and ensure that welcome email is scheduled
    $subscription->confirm();
    $newsletterEntity = $newslettersRepository->findOneById($newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $newsletterEntity);
    $scheduledNotifications = $scheduledTasksRepository->findByNewsletterAndStatus($newsletterEntity, SendingQueueEntity::STATUS_SCHEDULED);
    verify(count($scheduledNotifications))->equals(1);

    // Does not schedule another on repeated confirmation
    $subscription->confirm();
    $scheduledNotifications = $scheduledTasksRepository->findByNewsletterAndStatus($newsletterEntity, SendingQueueEntity::STATUS_SCHEDULED);
    verify(count($scheduledNotifications))->equals(1);
  }

  public function testItUnsubscribes() {
    $segment = $this->createSegment();
    $this->createSubscriberSegment($segment);

    $pages = $this->getPages()->init($action = 'unsubscribe', $this->testData);
    $pages->unsubscribe(StatisticsUnsubscribeEntity::METHOD_LINK);

    $updatedSubscriber = $this->subscribersRepository->findOneById($this->subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $updatedSubscriber);
    verify($updatedSubscriber->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);

    $subscriberSegments = $updatedSubscriber->getSubscriberSegments();
    foreach ($subscriberSegments as $subscriberSegment) {
      $this->assertSame(SubscriberEntity::STATUS_UNSUBSCRIBED, $subscriberSegment->getStatus());
    }
  }

  public function testItTrackUnsubscribeWhenTrackingIsEnabled() {
    $unsubscribesMock = $this->make(Unsubscribes::class, ['track' => Stub\Expected::once()]);
    $this->testData['queueId'] = 1;
    SettingsController::getInstance()->set('tracking.level', TrackingConfig::LEVEL_PARTIAL);
    $pages = $this->getPages(null, $unsubscribesMock)->init($action = 'unsubscribe', $this->testData);
    $pages->unsubscribe(StatisticsUnsubscribeEntity::METHOD_LINK);
  }

  public function testItTracksUnsubscribeWhenTrackingIsDisabled() {
    $unsubscribesMock = $this->make(Unsubscribes::class, ['track' => Stub\Expected::once()]);
    $this->testData['queueId'] = 1;
    SettingsController::getInstance()->set('tracking.level', TrackingConfig::LEVEL_BASIC);
    $pages = $this->getPages(null, $unsubscribesMock)->init($action = 'unsubscribe', $this->testData);
    $pages->unsubscribe(StatisticsUnsubscribeEntity::METHOD_LINK);
  }

  public function testItDoesntUnsubscribeWhenPreviewing() {
    $this->testData['preview'] = 1;
    $pages = $this->getPages()->init($action = 'unsubscribe', $this->testData);
    $pages->unsubscribe(StatisticsUnsubscribeEntity::METHOD_LINK);

    $updatedSubscriber = $this->subscribersRepository->findOneById($this->subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $updatedSubscriber);
    verify($updatedSubscriber->getStatus())->notEquals(SubscriberEntity::STATUS_UNSUBSCRIBED);
  }

  public function testItUnsubscribesAndTracksCorrectMethod() {
    SettingsController::getInstance()->set('tracking.level', TrackingConfig::LEVEL_PARTIAL);
    $subscriber = (new Subscriber())->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)->create();
    $testData = [
      'email' => $subscriber->getEmail(),
      'queueId' => 1, // just a random queueId,
      'token' => $this->linkTokens->getToken($subscriber),
    ];
    $pages = $this->getPages()->init('unsubscribe', $testData);

    // with link method
    $pages->unsubscribe(StatisticsUnsubscribeEntity::METHOD_LINK);
    $updatedSubscriber = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $updatedSubscriber);

    verify($updatedSubscriber->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);
    $unsubscriptionStat = $this->statisticsUnsubscribesRepository->findOneBy(['subscriber' => $updatedSubscriber->getId()]);
    verify($unsubscriptionStat->getMethod())->equals(StatisticsUnsubscribeEntity::METHOD_LINK);
    verify($unsubscriptionStat->getSource())->equals(StatisticsUnsubscribeEntity::SOURCE_NEWSLETTER);

    $this->statisticsUnsubscribesRepository->remove($unsubscriptionStat);
    $this->statisticsUnsubscribesRepository->flush();

    // with one-click method
    $subscriber = (new Subscriber())->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)->create();
    $testData = [
      'email' => $subscriber->getEmail(),
      'queueId' => 1, // just a random queueId,
      'token' => $this->linkTokens->getToken($subscriber),
    ];
    $pages = $this->getPages()->init('unsubscribe', $testData);
    $pages->unsubscribe(StatisticsUnsubscribeEntity::METHOD_ONE_CLICK);
    $updatedSubscriber = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $updatedSubscriber);

    verify($updatedSubscriber->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);
    $unsubscriptionStat = $this->statisticsUnsubscribesRepository->findOneBy(['subscriber' => $updatedSubscriber->getId()]);
    verify($unsubscriptionStat->getMethod())->equals(StatisticsUnsubscribeEntity::METHOD_ONE_CLICK);
    verify($unsubscriptionStat->getSource())->equals(StatisticsUnsubscribeEntity::SOURCE_NEWSLETTER);

  }

  public function testItUnsubscribesAndRecordsClickForOneClickMethod() {
    SettingsController::getInstance()->set('tracking.level', TrackingConfig::LEVEL_PARTIAL);
    $newsletter = (new Newsletter())->withSendingQueue()->create();
    $this->markSentToSubscriber($newsletter->getLatestQueue());
    $this->testData['queueId'] = $newsletter->getLatestQueue()->getId();
    (new NewsletterLink($newsletter))->withHash($newsletter->getHash())->create();
    $renderedNewsletter = ['html' => '', 'text' => ''];
    $this->links->process($renderedNewsletter, $newsletter, $newsletter->getLatestQueue());
    $pages = $this->getPages()->init('unsubscribe', $this->testData);

    // with one-click method
    $pages->unsubscribe(StatisticsUnsubscribeEntity::METHOD_ONE_CLICK);
    $updatedSubscriber = $this->subscribersRepository->findOneById($this->subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $updatedSubscriber);
    $clickStat = $this->statisticsClicksRepository->getAllForSubscriber($this->subscriber)->getQuery()->getResult();
    verify($updatedSubscriber->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);
    verify($clickStat)->arrayCount(1);
  }

  public function testItMarksTheSentRowTrackedWhenAOneClickUnsubscribeRecordsAClick() {
    SettingsController::getInstance()->set('tracking.level', TrackingConfig::LEVEL_PARTIAL);
    $newsletter = (new Newsletter())->withSendingQueue()->create();
    $queue = $newsletter->getLatestQueue();
    $this->assertInstanceOf(SendingQueueEntity::class, $queue);
    $this->markSentToSubscriber($queue);
    $this->testData['queueId'] = $queue->getId();
    (new NewsletterLink($newsletter))->withHash($newsletter->getHash())->create();
    $renderedNewsletter = ['html' => '', 'text' => ''];
    $this->links->process($renderedNewsletter, $newsletter, $queue);
    $sentRow = (new StatisticsNewsletters($newsletter, $this->subscriber))->withSentWithTracking(false)->create();
    $pages = $this->getPages()->init('unsubscribe', $this->testData);

    $pages->unsubscribe(StatisticsUnsubscribeEntity::METHOD_ONE_CLICK);

    $clickStat = $this->statisticsClicksRepository->getAllForSubscriber($this->subscriber)->getQuery()->getResult();
    verify($clickStat)->arrayCount(1);
    verify($this->getSentWithTracking((int)$sentRow->getId()))->equals(1);
  }

  public function testItLinksUnsubscribeToNewsletterSentToSubscriber() {
    $newsletter = (new Newsletter())->withSendingQueue()->create();
    $queue = $newsletter->getLatestQueue();
    $this->assertInstanceOf(SendingQueueEntity::class, $queue);
    $this->markSentToSubscriber($queue);
    $this->testData['queueId'] = $queue->getId();
    $pages = $this->getPages()->init('unsubscribe', $this->testData);

    $pages->unsubscribe(StatisticsUnsubscribeEntity::METHOD_LINK);

    $unsubscriptionStat = $this->statisticsUnsubscribesRepository->findOneBy(['subscriber' => $this->subscriber->getId()]);
    $this->assertInstanceOf(StatisticsUnsubscribeEntity::class, $unsubscriptionStat);
    $this->assertInstanceOf(SendingQueueEntity::class, $unsubscriptionStat->getQueue());
    verify($unsubscriptionStat->getQueue()->getId())->equals($queue->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $unsubscriptionStat->getNewsletter());
    verify($unsubscriptionStat->getNewsletter()->getId())->equals($newsletter->getId());
  }

  public function testItUnsubscribesWithoutNewsletterWhenQueueWasNotSentToSubscriber() {
    SettingsController::getInstance()->set('tracking.level', TrackingConfig::LEVEL_PARTIAL);
    $newsletter = (new Newsletter())->withSendingQueue()->create();
    $queue = $newsletter->getLatestQueue();
    $this->assertInstanceOf(SendingQueueEntity::class, $queue);
    $this->testData['queueId'] = $queue->getId();
    (new NewsletterLink($newsletter))->withHash($newsletter->getHash())->create();
    $renderedNewsletter = ['html' => '', 'text' => ''];
    $this->links->process($renderedNewsletter, $newsletter, $queue);
    $pages = $this->getPages()->init('unsubscribe', $this->testData);

    $pages->unsubscribe(StatisticsUnsubscribeEntity::METHOD_ONE_CLICK);

    $updatedSubscriber = $this->subscribersRepository->findOneById($this->subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $updatedSubscriber);
    verify($updatedSubscriber->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);
    $unsubscriptionStat = $this->statisticsUnsubscribesRepository->findOneBy(['subscriber' => $this->subscriber->getId()]);
    $this->assertInstanceOf(StatisticsUnsubscribeEntity::class, $unsubscriptionStat);
    verify($unsubscriptionStat->getQueue())->null();
    verify($unsubscriptionStat->getNewsletter())->null();
    $clickStat = $this->statisticsClicksRepository->getAllForSubscriber($this->subscriber)->getQuery()->getResult();
    verify($clickStat)->arrayCount(0);
  }

  private function markSentToSubscriber(SendingQueueEntity $queue): void {
    $task = $queue->getTask();
    $this->assertNotNull($task);
    (new ScheduledTaskSubscriberFactory())->createProcessed($task, $this->subscriber);
  }

  private function getSentWithTracking(int $rowId): int {
    $entityManager = $this->diContainer->get(EntityManager::class);
    $table = $entityManager->getClassMetadata(StatisticsNewsletterEntity::class)->getTableName();
    $value = $entityManager->getConnection()->fetchOne(
      "SELECT sent_with_tracking FROM `{$table}` WHERE id = ?",
      [$rowId]
    );
    $this->assertIsNumeric($value);
    return (int)$value;
  }

  public function testItRecordsNoClickForAOneClickUnsubscribeWithoutConsent() {
    SettingsController::getInstance()->set('tracking.level', TrackingConfig::LEVEL_PARTIAL);
    $this->subscriber->setTrackingConsent(SubscriberEntity::TRACKING_CONSENT_DENIED);
    $this->subscribersRepository->flush();
    $newsletter = (new Newsletter())->withSendingQueue()->create();
    $queue = $newsletter->getLatestQueue();
    $this->assertInstanceOf(SendingQueueEntity::class, $queue);
    $this->markSentToSubscriber($queue);
    $this->testData['queueId'] = $queue->getId();
    (new NewsletterLink($newsletter))->withHash($newsletter->getHash())->create();
    $renderedNewsletter = ['html' => '', 'text' => ''];
    $this->links->process($renderedNewsletter, $newsletter, $queue);
    $sentRow = (new StatisticsNewsletters($newsletter, $this->subscriber))->withSentWithTracking(false)->create();
    $pages = $this->getPages()->init('unsubscribe', $this->testData);

    $pages->unsubscribe(StatisticsUnsubscribeEntity::METHOD_ONE_CLICK);

    $clickStat = $this->statisticsClicksRepository->getAllForSubscriber($this->subscriber)->getQuery()->getResult();
    verify($clickStat)->arrayCount(0);
    verify($this->getSentWithTracking((int)$sentRow->getId()))->equals(0);
    $updatedSubscriber = $this->subscribersRepository->findOneById($this->subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $updatedSubscriber);
    verify($updatedSubscriber->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);
  }

  public function testItRendersSubscriberEmailOnConfirmUnsubscribePage() {
    $pages = $this->getPages()->init(Pages::ACTION_CONFIRM_UNSUBSCRIBE, $this->testData);

    $content = $pages->setPageContent('[mailpoet_page]');

    verify($content)->stringContainsString('You are about to unsubscribe this email address:');
    verify($content)->stringContainsString('jane.doe@example.com');
  }

  public function testItPrintsTheEmailAsPlainTextOnConfirmUnsubscribePage(): void {
    $this->subscriber->setEmail('jane[doe]@example.com');
    $this->subscribersRepository->flush();
    $this->testData['email'] = $this->subscriber->getEmail();
    $pages = $this->getPages()->init(Pages::ACTION_CONFIRM_UNSUBSCRIBE, $this->testData);

    $content = $pages->setPageContent('[mailpoet_page]');

    verify($content)->stringContainsString('<strong>jane&#91;doe&#93;@example.com</strong>');
  }

  public function testItRendersUnsubscribeReasonSurveyWhenEnabled() {
    SettingsController::getInstance()->set('subscription.unsubscribe_survey.enabled', '1');
    $pages = $this->getPages()->init('unsubscribe', $this->testData);

    $pages->unsubscribe(StatisticsUnsubscribeEntity::METHOD_LINK);
    $content = $pages->setPageContent('[mailpoet_page]');

    verify($content)->stringContainsString('Please let us know why you unsubscribed:');
  }

  public function testItRendersSimpleOtherReasonWhenOtherTextIsDisabled() {
    SettingsController::getInstance()->set('subscription.unsubscribe_survey.enabled', '1');
    SettingsController::getInstance()->set('subscription.unsubscribe_survey.allow_other_text', false);
    $pages = $this->getPages()->init('unsubscribe', $this->testData);

    $pages->unsubscribe(StatisticsUnsubscribeEntity::METHOD_LINK);
    $content = $pages->setPageContent('[mailpoet_page]');

    verify($content)->stringContainsString('Other');
    verify($content)->stringNotContainsString('Other (fill in reason below)');
    verify($content)->stringNotContainsString('name="reason_text"');
  }

  public function testItSavesUnsubscribeReason() {
    SettingsController::getInstance()->set('subscription.unsubscribe_survey.enabled', '1');
    SettingsController::getInstance()->set('subscription.unsubscribe_survey.allow_other_text', '1');
    $pages = $this->getPages()->init('unsubscribe', $this->testData);

    $pages->unsubscribe(StatisticsUnsubscribeEntity::METHOD_LINK);
    $result = $pages->saveUnsubscribeReason(
      StatisticsUnsubscribeEntity::REASON_OTHER,
      'Not for me'
    );

    verify($result)->true();
    $unsubscriptionStat = $this->statisticsUnsubscribesRepository->findOneBy(['subscriber' => $this->subscriber->getId()]);
    $this->assertInstanceOf(StatisticsUnsubscribeEntity::class, $unsubscriptionStat);
    verify($unsubscriptionStat->getReason())->equals(StatisticsUnsubscribeEntity::REASON_OTHER);
    verify($unsubscriptionStat->getReasonText())->equals('Not for me');
  }

  public function testItShowsThankYouMessageAfterSavingUnsubscribeReason() {
    SettingsController::getInstance()->set('subscription.unsubscribe_survey.enabled', '1');
    $pages = $this->getPages()->init('unsubscribe', $this->testData);

    $pages->unsubscribe(StatisticsUnsubscribeEntity::METHOD_LINK);
    $pages->saveUnsubscribeReason(
      StatisticsUnsubscribeEntity::REASON_NO_LONGER_INTERESTED,
      null
    );

    $_GET['unsubscribe_reason_saved'] = '1';
    try {
      $content = $pages->setPageContent('[mailpoet_page]');
    } finally {
      unset($_GET['unsubscribe_reason_saved']);
    }

    verify($content)->stringContainsString('Thank you for letting us know why you unsubscribed.');
    verify($content)->stringNotContainsString('Please let us know why you unsubscribed:');
  }

  public function testItShowsManageSubscriptionErrorState(): void {
    $_GET['error'] = '1';
    $_GET['success'] = '1';
    try {
      $content = $this->getPages()->init(Pages::ACTION_MANAGE, $this->testData)->getManageContent();
    } finally {
      unset($_GET['error'], $_GET['success']);
    }

    verify($content)->stringContainsString('We could not save your subscription settings. Please review the form and try again.');
    verify($content)->stringNotContainsString('Your subscription settings have been saved.');
  }

  public function testItPreventsCachingOfManageSubscriptionPageForRealSubscriber(): void {
    // The manage form embeds the subscriber's email and link token in the page
    // body, so the response must not be stored by a full-page cache. Rendering
    // it for a real subscriber signals that by defining DONOTCACHEPAGE.
    // Smoke check: the constant is process-global, so this asserts the wire-up
    // rather than isolating this single call.
    $this->getPages()->init(Pages::ACTION_MANAGE, $this->testData)->getManageContent();
    verify(defined('DONOTCACHEPAGE'))->true();
  }

  public function testItDoesNotSaveUnsubscribeReasonForPreview() {
    SettingsController::getInstance()->set('subscription.unsubscribe_survey.enabled', '1');
    $this->testData['preview'] = 1;
    $pages = $this->getPages()->init('unsubscribe', $this->testData);

    $result = $pages->saveUnsubscribeReason(
      StatisticsUnsubscribeEntity::REASON_NO_LONGER_INTERESTED,
      null
    );

    verify($result)->false();
    verify($this->statisticsUnsubscribesRepository->findAll())->arrayCount(0);
  }

  public function testTrackingOptOutActionDeniesConsentAndRecordsCopy() {
    $copy = 'We will no longer track when you open our emails.';
    $pages = $this->getPages()->init(Pages::ACTION_TRACKING_OPT_OUT, $this->testData, false, false);
    $pages->trackingOptOut(SubscriberEntity::TRACKING_CONSENT_METHOD_FOOTER_LINK, $copy);

    $this->entityManager->clear();
    $subscriber = $this->entityManager->find(SubscriberEntity::class, $this->subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $this->assertSame(SubscriberEntity::TRACKING_CONSENT_DENIED, $subscriber->getTrackingConsent());
    $this->assertSame(SubscriberEntity::TRACKING_CONSENT_METHOD_FOOTER_LINK, $subscriber->getTrackingConsentMethod());
    $this->assertSame($copy, $subscriber->getTrackingConsentCopy());
  }

  public function testManageContentDoesNotShowSubscriberOfUnconfirmedWpUserLink(): void {
    $wpUserId = $this->createWpUserLinkedToSubscriber();
    $this->wpUserSubscriberLink->markUnconfirmed($wpUserId, (string)$this->subscriber->getEmail());
    wp_set_current_user($wpUserId);

    $content = $this->getPages()->init()->getManageContent();

    verify($content)->stringNotContainsString($this->testData['token']);
    verify($content)->stringNotContainsString((string)$this->subscriber->getEmail());
    verify($content)->stringContainsString('use the link in one of our emails');
  }

  public function testManageContentShowsSubscriberOfConfirmedWpUserLink(): void {
    $wpUserId = $this->createWpUserLinkedToSubscriber();
    $this->wpUserSubscriberLink->confirm($wpUserId, (string)$this->subscriber->getEmail());
    wp_set_current_user($wpUserId);

    $content = $this->getPages()->init()->getManageContent();

    verify($content)->stringContainsString($this->testData['token']);
  }

  public function testManageLinkIsNotShownForUnconfirmedWpUserLink(): void {
    $wpUserId = $this->createWpUserLinkedToSubscriber();
    $this->wpUserSubscriberLink->markUnconfirmed($wpUserId, (string)$this->subscriber->getEmail());
    wp_set_current_user($wpUserId);

    $link = $this->getPages()->init()->getManageLink([]);

    $manageUrl = $this->diContainer->get(SubscriptionUrlFactory::class)->getManageUrl($this->subscriber);
    verify($link)->stringNotContainsString($manageUrl);
    verify($link)->stringContainsString('use the link in one of our emails');
  }

  public function testManageLinkIsShownForConfirmedWpUserLink(): void {
    $wpUserId = $this->createWpUserLinkedToSubscriber();
    $this->wpUserSubscriberLink->confirm($wpUserId, (string)$this->subscriber->getEmail());
    wp_set_current_user($wpUserId);

    $link = $this->getPages()->init()->getManageLink([]);

    $manageUrl = $this->diContainer->get(SubscriptionUrlFactory::class)->getManageUrl($this->subscriber);
    verify($link)->stringContainsString($manageUrl);
  }

  public function testOpeningManagePageWithValidLinkConfirmsWpUserLink(): void {
    $wpUserId = $this->createWpUserLinkedToSubscriber();
    $this->wpUserSubscriberLink->markUnconfirmed($wpUserId, (string)$this->subscriber->getEmail());
    wp_set_current_user($wpUserId);

    $this->getPages()->init(Pages::ACTION_MANAGE, $this->testData)->getManageContent();

    verify($this->wpUserSubscriberLink->isUnconfirmed($wpUserId))->false();
  }

  public function testOpeningManagePageOfAnotherSubscriberKeepsWpUserLinkUnconfirmed(): void {
    $wpUserId = $this->createWpUserLinkedToSubscriber();
    $this->wpUserSubscriberLink->markUnconfirmed($wpUserId, (string)$this->subscriber->getEmail());
    wp_set_current_user($wpUserId);
    $otherSubscriber = (new Subscriber())->withEmail('other-subscriber@example.com')->create();
    $otherData = [
      'email' => $otherSubscriber->getEmail(),
      'token' => $this->linkTokens->getToken($otherSubscriber),
    ];

    $this->getPages()->init(Pages::ACTION_MANAGE, $otherData)->getManageContent();

    verify($this->wpUserSubscriberLink->isUnconfirmed($wpUserId))->true();
  }

  public function testOpeningManagePageOfOldAddressKeepsWpUserLinkOfNewAddressUnconfirmed(): void {
    global $wpdb;
    $wpUserId = $this->createWpUserLinkedToSubscriber();
    $newEmail = 'new-' . $this->subscriber->getEmail();
    $wpdb->update($wpdb->users, ['user_email' => $newEmail], ['ID' => $wpUserId]);
    clean_user_cache($wpUserId);
    $this->wpUserSubscriberLink->markUnconfirmed($wpUserId, $newEmail);
    wp_set_current_user($wpUserId);

    $this->getPages()->init(Pages::ACTION_MANAGE, $this->testData)->getManageContent();

    verify($this->wpUserSubscriberLink->isUnconfirmed($wpUserId))->true();
  }

  public function testConfirmingSubscriptionConfirmsWpUserLink(): void {
    $wpUserId = $this->createWpUserLinkedToSubscriber();
    $this->wpUserSubscriberLink->markUnconfirmed($wpUserId, (string)$this->subscriber->getEmail());
    wp_set_current_user($wpUserId);

    $this->getPages()->init(false, $this->testData, false, false)->confirm();

    verify($this->wpUserSubscriberLink->isUnconfirmed($wpUserId))->false();
  }

  public function testWindowTitleCanBeCalledWithSingleArgument() {
    $pages = $this->getPages();

    $result = $pages->setWindowTitle('MailPoet Page');

    $this->assertIsString($result);
    $this->assertNotSame('', $result);
  }

  public function testWindowTitleStillWorksWithThreeArguments() {
    $pages = $this->getPages();

    $result = $pages->setWindowTitle('MailPoet Page | Example', '|', 'right');

    $this->assertIsString($result);
    $this->assertStringContainsString('MailPoet', $result);
  }

  public function testItLeavesUnrelatedPostContentUntouchedForInvalidSubscriber() {
    $pages = $this->getPages(null, null, $this->getWpForQueriedPost(false))
      ->init(Pages::ACTION_MANAGE, ['email' => $this->subscriber->getEmail(), 'token' => 'bogus']);

    verify($pages->setPageContent('Unrelated post body'))->equals('Unrelated post body');
  }

  public function testItReplacesPageShortcodeWithMessageForInvalidSubscriber() {
    $pages = $this->getPages(null, null, $this->getWpForQueriedPost(false))
      ->init(Pages::ACTION_MANAGE, ['email' => $this->subscriber->getEmail(), 'token' => 'bogus']);

    verify($pages->setPageContent('[mailpoet_page]'))->stringContainsString("doesn't appear in our lists anymore");
  }

  public function testItReplacesQueriedCustomPageContentWithMessageForInvalidSubscriber() {
    $pages = $this->getPages(null, null, $this->getWpForQueriedPost(true))
      ->init(Pages::ACTION_MANAGE, ['email' => $this->subscriber->getEmail(), 'token' => 'bogus']);

    verify($pages->setPageContent('Custom page body'))->stringContainsString("doesn't appear in our lists anymore");
  }

  public function testItFindsNoSubscriberWhenTheEmailIsNotOneString() {
    (new Subscriber())->withEmail('aaa-known@example.com')->create();

    foreach (['aaa-known@example.com', 'aaa-unknown@example.com'] as $otherEmail) {
      $pages = $this->getPages(null, null, $this->getWpForQueriedPost(false))
        ->init(Pages::ACTION_MANAGE, [
          'email' => [$otherEmail, $this->subscriber->getEmail()],
          'token' => $this->testData['token'],
        ]);

      verify($pages->setPageContent('[mailpoet_page]'))->stringContainsString("doesn't appear in our lists anymore");
    }
  }

  public function testItLeavesUnrelatedPostContentUntouchedForValidSubscriber() {
    $pages = $this->getPages(null, null, $this->getWpForQueriedPost(false))
      ->init(Pages::ACTION_MANAGE, $this->testData);

    verify($pages->setPageContent('Unrelated post body'))->equals('Unrelated post body');
  }

  public function testItSavesTheTimeZoneOnlyWithAValidToken() {
    $this->getPages()->init(false, ['token' => 'bogus'] + $this->testData)->saveTimeZone('Asia/Tokyo');
    $this->entityManager->refresh($this->subscriber);
    verify($this->subscriber->getTimeZone())->null();

    $this->getPages()->init(false, $this->testData)->saveTimeZone('Asia/Tokyo');
    $this->entityManager->refresh($this->subscriber);
    verify($this->subscriber->getTimeZone())->equals('Asia/Tokyo');
  }

  public function testOnlyTheManagePageReplacesATimeZoneFromAForm() {
    $this->subscriber->setTimeZone('Europe/Prague');
    $this->subscriber->setTimeZoneConfidence(SubscriberEntity::TIME_ZONE_CONFIDENCE_BROWSER);
    $this->entityManager->flush();

    $this->getPages()->init(false, $this->testData + ['time_zone_page' => 'confirmation'])->saveTimeZone('Asia/Tokyo');
    $this->entityManager->refresh($this->subscriber);
    verify($this->subscriber->getTimeZone())->equals('Europe/Prague');

    $this->getPages()->init(false, $this->testData + ['time_zone_page' => 'manage'])->saveTimeZone('Asia/Tokyo');
    $this->entityManager->refresh($this->subscriber);
    verify($this->subscriber->getTimeZone())->equals('Asia/Tokyo');
  }

  /**
   * @dataProvider dataForTimeZoneCollection
   */
  public function testItAsksForTheTimeZoneOfRealVisitors(string $action, array $extraData, ?string $expected) {
    wp_dequeue_script('mailpoet_subscriber_time_zone');
    wp_deregister_script('mailpoet_subscriber_time_zone');
    $this->getPages()->init($action, $extraData + $this->testData)->setPageContent('[mailpoet_page]');

    $script = wp_scripts()->get_data('mailpoet_subscriber_time_zone', 'data');
    $this->assertSame($expected !== null, is_string($script) && strpos($script, 'action=save_time_zone') !== false);
    if ($expected !== null && is_string($script) && preg_match('/data=([A-Za-z0-9+\/]+)/', $script, $matches)) {
      $this->assertSame($expected, Router::decodeRequestData($matches[1])['time_zone_page'] ?? null);
    }
  }

  public static function dataForTimeZoneCollection(): array {
    return [
      'confirmation page' => [Pages::ACTION_CONFIRM, [], 'confirmation'],
      'manage page' => [Pages::ACTION_MANAGE, [], 'manage'],
      'confirmation page preview' => [Pages::ACTION_CONFIRM, ['preview' => 1], null],
      'manage page preview' => [Pages::ACTION_MANAGE, ['preview' => 1], null],
    ];
  }

  private function getWpForQueriedPost(bool $isQueriedPost): WPFunctions {
    return Stub::make(new WPFunctions, [
      'isSingular' => $isQueriedPost,
      'inTheLoop' => $isQueriedPost,
      'isMainQuery' => $isQueriedPost,
      'getTheId' => 10,
      'getQueriedObjectId' => $isQueriedPost ? 10 : 20,
    ]);
  }

  private function getPages(
    ?NewSubscriberNotificationMailer $newSubscriberNotificationsMock = null,
    ?Unsubscribes $unsubscribesMock = null,
    ?WPFunctions $wp = null,
    ?SubscriberHandler $subscriberHandler = null
  ): Pages {
    $container = ContainerWrapper::getInstance();
    return new Pages(
      $newSubscriberNotificationsMock ?? $container->get(NewSubscriberNotificationMailer::class),
      $wp ?? $container->get(WPFunctions::class),
      $container->get(WelcomeScheduler::class),
      $container->get(LinkTokens::class),
      $container->get(SubscriptionUrlFactory::class),
      $container->get(AssetsController::class),
      $container->get(Renderer::class),
      $unsubscribesMock ?? $container->get(Unsubscribes::class),
      $container->get(ManageSubscriptionFormRenderer::class),
      $subscriberHandler ?? $container->get(SubscriberHandler::class),
      $this->subscribersRepository,
      $container->get(TrackingConfig::class),
      $container->get(EntityManager::class),
      $container->get(SubscriberSaveController::class),
      $container->get(SubscriberSegmentRepository::class),
      $container->get(NewsletterLinkRepository::class),
      $container->get(StatisticsClicksRepository::class),
      $container->get(SendingQueuesRepository::class),
      $container->get(SettingsController::class),
      $container->get(UnsubscribeReasonTracker::class),
      $container->get(Request::class),
      $container->get(TrackingConsentController::class),
      $container->get(WPUserSubscriberLink::class),
      $container->get(SegmentsRepository::class),
      $container->get(SubscriberTimeZoneRecorder::class)
    );
  }

  private function createWpUserLinkedToSubscriber(): int {
    $wpUserId = wp_create_user('pages-test-user', 'password', (string)$this->subscriber->getEmail());
    $this->assertIsInt($wpUserId);
    $this->wpUserIds[] = $wpUserId;
    $this->entityManager->refresh($this->subscriber);
    $this->assertSame($wpUserId, $this->subscriber->getWpUserId());
    return $wpUserId;
  }

  private function createSegment(): SegmentEntity {
    $segmentFactory = new SegmentFactory();
    $segment = $segmentFactory->withName('List #1')->create();

    return $segment;
  }

  private function createSubscriberSegment(SegmentEntity $segment) {
    $subscriberSegment = new SubscriberSegmentEntity($segment, $this->subscriber, 'subscribed');
    $this->entityManager->persist($subscriberSegment);
    $this->subscriber->getSubscriberSegments()->add($subscriberSegment);
    $this->entityManager->persist($this->subscriber);
    $this->entityManager->flush();
  }
}
