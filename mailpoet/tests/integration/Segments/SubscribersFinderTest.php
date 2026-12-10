<?php declare(strict_types = 1);

namespace MailPoet\Segments;

use Codeception\Util\Stub;
use MailPoet\Cron\Workers\SendingQueue\SendingQueue;
use MailPoet\Entities\ScheduledTaskEntity;
use MailPoet\Entities\SegmentEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\InvalidStateException;
use MailPoet\Newsletter\Sending\ScheduledTaskSubscribersRepository;
use MailPoet\Subscribers\Source;
use MailPoet\Subscribers\SubscriberSegmentRepository;
use MailPoet\Subscribers\SubscribersRepository;
use MailPoet\Test\DataFactories\DynamicSegment;
use MailPoet\Test\DataFactories\ScheduledTask as ScheduledTaskFactory;
use MailPoet\Test\DataFactories\Segment as SegmentFactory;
use MailPoet\Test\DataFactories\Subscriber as SubscriberFactory;
use MailPoetVendor\Carbon\Carbon;
use PHPUnit\Framework\MockObject\MockObject;

class SubscribersFinderTest extends \MailPoetTest {
  private ScheduledTaskEntity $scheduledTask;
  private SubscriberEntity $subscriber3;
  private SubscriberEntity $subscriber2;
  private SubscriberEntity $subscriber1;
  private SegmentEntity $segment3;
  private SegmentEntity $segment2;
  private SegmentEntity $segment1;

  /** @var SubscribersFinder */
  private $subscribersFinder;

  /** @var SegmentsRepository */
  private $segmentsRepository;

  /** @var ScheduledTaskSubscribersRepository */
  private $scheduledTaskSubscribersRepository;

  public function _before() {
    parent::_before();
    $segmentFactory = new SegmentFactory();
    $this->segment1 = $segmentFactory->withName('Segment 1')->withType(SegmentEntity::TYPE_DEFAULT)->create();
    $this->segment2 = $segmentFactory->withName('Segment 2')->withType(SegmentEntity::TYPE_DEFAULT)->create();
    $this->segment3 = $segmentFactory->withName('Segment 3')->withType(SegmentEntity::TYPE_DYNAMIC)->create();

    $subscriberFactory = new SubscriberFactory();
    $this->subscriber1 = $subscriberFactory
      ->withEmail('john@mailpoet.com')
      ->create();
    $this->subscriber2 = $subscriberFactory
      ->withEmail('jane@mailpoet.com')
      ->withSegments([$this->segment1])
      ->create();
    $this->subscriber3 = $subscriberFactory
      ->withEmail('jake@mailpoet.com')
      ->withSegments([$this->segment3])
      ->create();

    $scheduledTaskFactory = new ScheduledTaskFactory();
    $this->scheduledTask = $scheduledTaskFactory->create(SendingQueue::TASK_TYPE, ScheduledTaskEntity::STATUS_SCHEDULED, new Carbon());
    $this->segmentsRepository = $this->diContainer->get(SegmentsRepository::class);
    $this->subscribersFinder = $this->diContainer->get(SubscribersFinder::class);
    $this->scheduledTaskSubscribersRepository = $this->diContainer->get(ScheduledTaskSubscribersRepository::class);
  }

  public function testFindSubscribersInSegmentInSegmentDefaultSegment() {
    $deletedSegmentId = 1000; // non-existent segment
    $subscribers = $this->subscribersFinder->findSubscribersInSegments([$this->subscriber2->getId()], [$this->segment1->getId(), $deletedSegmentId]);
    verify($subscribers)->arrayCount(1);
    verify($subscribers[$this->subscriber2->getId()])->equals($this->subscriber2->getId());
  }

  public function testFindSubscribersInSegmentUsingFinder() {
    /** @var SegmentSubscribersRepository & MockObject $mock */
    $mock = Stub::makeEmpty(SegmentSubscribersRepository::class);
    $mock
      ->expects($this->once())
      ->method('findSubscribersIdsInSegment')
      ->will($this->returnValue([$this->subscriber3->getId()]));

    $finder = new SubscribersFinder($mock, $this->segmentsRepository, $this->entityManager, $this->scheduledTaskSubscribersRepository);
    $subscribers = $finder->findSubscribersInSegments([$this->subscriber3->getId()], [$this->segment3->getId()]);
    verify($subscribers)->arrayCount(1);
    verify($subscribers)->arrayContains($this->subscriber3->getId());
  }

  public function testFindSubscribersInSegmentUsingFinderMakesResultUnique() {
    /** @var SegmentSubscribersRepository & MockObject $mock */
    $mock = Stub::makeEmpty(SegmentSubscribersRepository::class);
    $mock
      ->expects($this->exactly(2))
      ->method('findSubscribersIdsInSegment')
      ->will($this->returnValue([$this->subscriber3->getId()]));

    $finder = new SubscribersFinder($mock, $this->segmentsRepository, $this->entityManager, $this->scheduledTaskSubscribersRepository);
    $subscribers = $finder->findSubscribersInSegments([$this->subscriber3->getId()], [$this->segment3->getId(), $this->segment3->getId()]);
    verify($subscribers)->arrayCount(1);
  }

  public function testItAddsSubscribersToTaskFromStaticSegments() {
    $this->subscribersFinder->addSubscribersToTaskFromSegments(
      $this->scheduledTask,
      [
        (int)$this->segment1->getId(),
        (int)$this->segment2->getId(),
      ]
    );
    $subscribersCount = $this->scheduledTask->getSubscribers()->count();
    verify($subscribersCount)->equals(1);
    $subscribersIds = $this->getScheduledTasksSubscribers((int)$this->scheduledTask->getId());
    verify($subscribersIds)->equals([$this->subscriber2->getId()]);
  }

  public function testItAddsSubscriberInMultipleStaticSegmentsOnlyOnce() {
    // Subscriber is a member of both static segments passed together. The INNER JOIN
    // against subscriber_segment yields one row per (subscriber, segment), so this
    // produces a duplicate subscriber_id that INSERT IGNORE must deduplicate.
    $subscriberInBothSegments = (new SubscriberFactory())
      ->withEmail('both@mailpoet.com')
      ->withSegments([$this->segment1, $this->segment2])
      ->create();

    $this->subscribersFinder->addSubscribersToTaskFromSegments(
      $this->scheduledTask,
      [
        (int)$this->segment1->getId(),
        (int)$this->segment2->getId(),
      ]
    );

    $subscribersIds = $this->getScheduledTasksSubscribers((int)$this->scheduledTask->getId());
    // subscriber2 (segment1 only) + subscriberInBothSegments (segment1 & segment2), each once
    verify($subscribersIds)->equalsCanonicalizing([
      $this->subscriber2->getId(),
      $subscriberInBothSegments->getId(),
    ]);
  }

  public function testItDoesNotAddSubscribersToTaskFromNoSegment() {
    $this->segment3->setType('Invalid type');
    $this->subscribersFinder->addSubscribersToTaskFromSegments(
      $this->scheduledTask,
      [
        (int)$this->segment3->getId(),
      ]
    );
    $subscribersCount = $this->scheduledTask->getSubscribers()->count();
    verify($subscribersCount)->equals(0);
  }

  public function testItAddsSubscribersToTaskFromDynamicSegments() {
    /** @var SegmentSubscribersRepository & MockObject $mock */
    $mock = Stub::makeEmpty(SegmentSubscribersRepository::class);
    $mock
      ->expects($this->once())
      ->method('getSubscriberIdsInSegment')
      ->will($this->returnValue([$this->subscriber1->getId()]));
    $this->segment2->setType(SegmentEntity::TYPE_DYNAMIC);

    $finder = new SubscribersFinder($mock, $this->segmentsRepository, $this->entityManager, $this->scheduledTaskSubscribersRepository);
    $finder->addSubscribersToTaskFromSegments(
      $this->scheduledTask,
      [
        (int)$this->segment2->getId(),
      ]
    );
    $subscribersCount = $this->scheduledTask->getSubscribers()->count();
    verify($subscribersCount)->equals(1);
    $subscribersIds = $this->getScheduledTasksSubscribers((int)$this->scheduledTask->getId());
    verify($subscribersIds)->equals([$this->subscriber1->getId()]);
  }

  public function testItAddsSubscribersToTaskFromStaticAndDynamicSegments() {
    /** @var SegmentSubscribersRepository & MockObject $mock */
    $mock = Stub::makeEmpty(SegmentSubscribersRepository::class);
    $mock
      ->expects($this->once())
      ->method('getSubscriberIdsInSegment')
      ->will($this->returnValue([$this->subscriber2->getId()]));
    $this->segment3->setType(SegmentEntity::TYPE_DYNAMIC);

    $finder = new SubscribersFinder($mock, $this->segmentsRepository, $this->entityManager, $this->scheduledTaskSubscribersRepository);
    $finder->addSubscribersToTaskFromSegments(
      $this->scheduledTask,
      [
        (int)$this->segment1->getId(),
        (int)$this->segment2->getId(),
        (int)$this->segment3->getId(),
      ]
    );
    $subscribersCount = $this->scheduledTask->getSubscribers()->count();
    verify($subscribersCount)->equals(1);
    $subscribersIds = $this->getScheduledTasksSubscribers((int)$this->scheduledTask->getId());
    verify($subscribersIds)->equals([$this->subscriber2->getId()]);
  }

  public function testItDoesNotAddSubscribersToTaskIfFilteredOutByFilterSegment(): void {
    $staticSegment = (new SegmentFactory())->withType(SegmentEntity::TYPE_DEFAULT)->create();
    $dynamicSegment = (new DynamicSegment())->withEngagementScoreFilter(0, 'higherThan')->create();
    (new SubscriberFactory())->withEngagementScore(50)->withSegments([$staticSegment])->create();
    (new SubscriberFactory())->withEngagementScore(30)->withSegments([$staticSegment])->create();
    (new SubscriberFactory())->withEngagementScore(60)->create();
    (new SubscriberFactory())->withEngagementScore(20)->create();

    $filterSegment = (new DynamicSegment())->withEngagementScoreFilter(40, 'higherThan')->create();

    $this->assertIsInt($staticSegment->getId());
    $this->assertIsInt($dynamicSegment->getId());

    // Without filtering
    $task = (new ScheduledTaskFactory())->create(SendingQueue::TASK_TYPE, ScheduledTaskEntity::STATUS_SCHEDULED, new Carbon());
    $this->subscribersFinder->addSubscribersToTaskFromSegments($task, [$staticSegment->getId()]);
    $staticCount = $task->getSubscribers()->count();
    verify($staticCount)->equals(2);

    $task = (new ScheduledTaskFactory())->create(SendingQueue::TASK_TYPE, ScheduledTaskEntity::STATUS_SCHEDULED, new Carbon());
    $this->subscribersFinder->addSubscribersToTaskFromSegments($task, [$dynamicSegment->getId()]);
    $dynamicCount = $task->getSubscribers()->count();
    verify($dynamicCount)->equals(4);

    // With filtering
    $task = (new ScheduledTaskFactory())->create(SendingQueue::TASK_TYPE, ScheduledTaskEntity::STATUS_SCHEDULED, new Carbon());
    $this->subscribersFinder->addSubscribersToTaskFromSegments($task, [$staticSegment->getId()], $filterSegment->getId());
    $staticCount = $task->getSubscribers()->count();
    verify($staticCount)->equals(1);

    $task = (new ScheduledTaskFactory())->create(SendingQueue::TASK_TYPE, ScheduledTaskEntity::STATUS_SCHEDULED, new Carbon());
    $this->subscribersFinder->addSubscribersToTaskFromSegments($task, [$dynamicSegment->getId()], $filterSegment->getId());
    $dynamicCount = $task->getSubscribers()->count();
    verify($dynamicCount)->equals(2);
  }

  public function testItCanFilterSubscribersBasedOnDynamicSegment(): void {
    $subscriber1 = (new SubscriberFactory())->withEngagementScore(50)->withSegments([$this->segment1])->create();
    $subscriber2 = (new SubscriberFactory())->withEngagementScore(30)->withSegments([$this->segment1])->create();
    $subscriber3 = (new SubscriberFactory())->withEngagementScore(60)->withSegments([$this->segment2])->create();
    $idsToCheck = array_map(function(SubscriberEntity $subscriber) {
      return $subscriber->getId();
    }, [$subscriber1, $subscriber2, $subscriber3]);
    // Without filtering by dynamic segment
    $foundSubscriberIds = $this->subscribersFinder->findSubscribersInSegments($idsToCheck, [$this->segment1->getId()]);
    $this->assertEqualsCanonicalizing([$subscriber1->getId(), $subscriber2->getId()], $foundSubscriberIds);

    // With filtering
    $filterSegment = (new DynamicSegment())->withEngagementScoreFilter(40, 'higherThan')->create();
    $foundIdsWithFiltering = $this->subscribersFinder->findSubscribersInSegments($idsToCheck, [$this->segment1->getId()], $filterSegment->getId());
    $this->assertEqualsCanonicalizing([$subscriber1->getId()], $foundIdsWithFiltering);
  }

  public function testFilterSegmentMustBeDynamicSegment() {
    $this->expectException(InvalidStateException::class);
    $this->subscribersFinder->findSubscribersInSegments([$this->subscriber1->getId()], [$this->segment1->getId()], $this->segment2->getId());
  }

  public function testItAddsAllSubscribersToTask(): void {
    $expectedIds = $this->createSubscribersForAllSubscribersQuery();

    $this->subscribersFinder->addAllSubscribersToTask($this->scheduledTask);

    verify($this->getScheduledTasksSubscribers((int)$this->scheduledTask->getId()))->equalsCanonicalizing($expectedIds);
    verify($this->subscribersFinder->getAllSubscriberIds())->equalsCanonicalizing($expectedIds);
    verify($this->subscribersFinder->getAllSubscribersCount())->same(count($expectedIds));
  }

  public function testItFindsOnlyAllSubscribersInBatch(): void {
    $this->createSubscribersForAllSubscribersQuery();
    $unsubscribed = $this->entityManager->getRepository(SubscriberEntity::class)->findOneBy(['email' => 'unsubscribed-from-list@mailpoet.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $unsubscribed);

    $found = $this->subscribersFinder->findAllSubscribers([(int)$this->subscriber1->getId(), (int)$unsubscribed->getId()]);

    verify($found)->equals([(int)$this->subscriber1->getId()]);
  }

  /**
   * @dataProvider listRowRemovals
   */
  public function testItKeepsAnOptOutFromEveryListAfterTheListRowIsGone(string $removal): void {
    $subscriber = (new SubscriberFactory())->withSegments([$this->segment1])->create();
    $this->diContainer->get(SubscriberSegmentRepository::class)->unsubscribeFromSegments($subscriber, [$this->segment1]);

    $this->removeListRow($removal, $subscriber);

    verify($this->subscribersFinder->findAllSubscribers([(int)$subscriber->getId()]))->equals([]);
  }

  public static function listRowRemovals(): array {
    return [
      'list deleted' => ['list deleted'],
      'removed from all lists' => ['removed from all lists'],
      'removed from the list' => ['removed from the list'],
    ];
  }

  public function testItReachesSubscribersRemovedFromListsTheyDidNotLeave(): void {
    $removed = (new SubscriberFactory())->withSegments([$this->segment1])->create();
    $rejoined = (new SubscriberFactory())->withSegments([$this->segment1])->create();
    $subscriberSegmentRepository = $this->diContainer->get(SubscriberSegmentRepository::class);
    $subscriberSegmentRepository->unsubscribeFromSegments($rejoined, [$this->segment1]);
    $subscriberSegmentRepository->subscribeToSegments($rejoined, [$this->segment2]);
    $this->diContainer->get(SubscribersRepository::class)->bulkRemoveFromAllSegments([(int)$removed->getId(), (int)$rejoined->getId()]);

    $found = $this->subscribersFinder->findAllSubscribers([(int)$removed->getId(), (int)$rejoined->getId()]);

    verify($found)->equalsCanonicalizing([(int)$removed->getId(), (int)$rejoined->getId()]);
  }

  public function testItReachesSubscribersStillOnATrashedListAfterTheirRowsAreRemoved(): void {
    $subscriber = (new SubscriberFactory())->withSegments([$this->segment1, $this->segment2])->create();
    $this->diContainer->get(SubscriberSegmentRepository::class)->unsubscribeFromSegments($subscriber, [$this->segment1]);
    $this->segmentsRepository->bulkTrash([(int)$this->segment2->getId()]);
    $this->diContainer->get(SubscribersRepository::class)->bulkRemoveFromAllSegments([(int)$subscriber->getId()]);

    verify($this->subscribersFinder->findAllSubscribers([(int)$subscriber->getId()]))->equals([(int)$subscriber->getId()]);
  }

  public function testItLeavesOutGuestsTheWooCommerceSyncHasNotPutOnTheirListYet(): void {
    $wooCommerceList = (new SegmentFactory())->withType(SegmentEntity::TYPE_WC_USERS)->create();
    $guestMidSync = (new SubscriberFactory())->withIsWooCommerceUser()->withSource(Source::WOOCOMMERCE_USER)->create();
    $subscribedCustomer = (new SubscriberFactory())->withIsWooCommerceUser()->withSource(Source::WOOCOMMERCE_USER)->withSegments([$wooCommerceList])->create();
    $earlierSubscriberWhoBought = (new SubscriberFactory())->withIsWooCommerceUser()->withSource(Source::API)->create();
    $ids = [(int)$guestMidSync->getId(), (int)$subscribedCustomer->getId(), (int)$earlierSubscriberWhoBought->getId()];

    $found = $this->subscribersFinder->findAllSubscribers($ids);

    verify($found)->equalsCanonicalizing([(int)$subscribedCustomer->getId(), (int)$earlierSubscriberWhoBought->getId()]);
  }

  private function removeListRow(string $removal, SubscriberEntity $subscriber): void {
    if ($removal === 'list deleted') {
      $this->segmentsRepository->bulkDelete([(int)$this->segment1->getId()]);
    } elseif ($removal === 'removed from all lists') {
      $this->diContainer->get(SubscribersRepository::class)->bulkRemoveFromAllSegments([(int)$subscriber->getId()]);
    } else {
      $this->diContainer->get(SubscribersRepository::class)->bulkRemoveFromSegment($this->segment1, [(int)$subscriber->getId()]);
    }
    $this->entityManager->clear();
  }

  /**
   * Subscribers 1–3 from _before() are all subscribed: no list, a static list, a dynamic segment row.
   * @return int[] IDs that "all subscribers" must reach
   */
  private function createSubscribersForAllSubscribersQuery(): array {
    (new SubscriberFactory())->withEmail('unsubscribed@mailpoet.com')->withStatus(SubscriberEntity::STATUS_UNSUBSCRIBED)->create();
    (new SubscriberFactory())->withEmail('unconfirmed@mailpoet.com')->withStatus(SubscriberEntity::STATUS_UNCONFIRMED)->create();
    (new SubscriberFactory())->withEmail('deleted@mailpoet.com')->withDeletedAt(new Carbon())->create();
    $unsubscribedFromList = (new SubscriberFactory())->withEmail('unsubscribed-from-list@mailpoet.com')->withSegments([$this->segment1])->create();
    $partlyUnsubscribed = (new SubscriberFactory())->withEmail('partly-unsubscribed@mailpoet.com')->withSegments([$this->segment1, $this->segment2])->create();
    foreach ($unsubscribedFromList->getSubscriberSegments() as $subscriberSegment) {
      $subscriberSegment->setStatus(SubscriberEntity::STATUS_UNSUBSCRIBED);
    }
    foreach ($partlyUnsubscribed->getSubscriberSegments() as $subscriberSegment) {
      if ($subscriberSegment->getSegment() === $this->segment1) {
        $subscriberSegment->setStatus(SubscriberEntity::STATUS_UNSUBSCRIBED);
      }
    }
    $this->entityManager->flush();

    return [
      (int)$this->subscriber1->getId(),
      (int)$this->subscriber2->getId(),
      (int)$this->subscriber3->getId(),
      (int)$partlyUnsubscribed->getId(),
    ];
  }

  private function getScheduledTasksSubscribers(int $taskId): array {
    $scheduledTaskSubscribers = $this->scheduledTaskSubscribersRepository->findBy(['task' => $taskId]);
    $subscribersIds = array_map(function($scheduledTaskSubscriber) {
      $subscriber = $scheduledTaskSubscriber->getSubscriber();

      if ($subscriber instanceof SubscriberEntity) {
        return $subscriber->getId();
      }
    }, $scheduledTaskSubscribers);

    return $subscribersIds;
  }
}
