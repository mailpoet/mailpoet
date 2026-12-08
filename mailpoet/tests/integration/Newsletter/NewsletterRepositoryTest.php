<?php declare(strict_types = 1);

namespace MailPoet\Newsletter;

use Codeception\Util\Fixtures;
use MailPoet\Cron\Workers\SendingQueue\SendingQueue;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\NewsletterOptionFieldEntity;
use MailPoet\Entities\NewsletterSegmentEntity;
use MailPoet\Entities\ScheduledTaskEntity;
use MailPoet\Entities\ScheduledTaskSubscriberEntity;
use MailPoet\Entities\SegmentEntity;
use MailPoet\Entities\SendingQueueEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Newsletter\Sending\NewsletterReplayMetadata;
use MailPoet\Newsletter\Sharing\ShareVisibility;
use MailPoet\Settings\SettingsController;
use MailPoet\Test\DataFactories\Newsletter as NewsletterFactory;
use MailPoet\Test\DataFactories\NewsletterOption;
use MailPoet\Test\DataFactories\ScheduledTask as ScheduledTaskFactory;
use MailPoet\Test\DataFactories\Segment as SegmentFactory;
use MailPoet\Test\DataFactories\SendingQueue as SendingQueueFactory;
use MailPoetVendor\Carbon\Carbon;

class NewsletterRepositoryTest extends \MailPoetTest {
  /** @var NewslettersRepository */
  private $repository;

  public function _before() {
    parent::_before();
    $this->repository = $this->diContainer->get(NewslettersRepository::class);
  }

  public function testItDoesNotCountEmailsMailPoetCreatesOnTheUsersBehalf(): void {
    verify($this->repository->countUserCreatedNewsletters())->equals(0);

    $this->createNewsletter(NewsletterEntity::TYPE_WC_TRANSACTIONAL_EMAIL);
    $this->createNewsletter(NewsletterEntity::TYPE_CONFIRMATION_EMAIL_CUSTOMIZER);
    $this->createNewsletter(NewsletterEntity::TYPE_TEMPLATE);
    verify($this->repository->countUserCreatedNewsletters())->equals(0);
  }

  public function testItCountsEveryEmailTheUserCreated(): void {
    $this->createNewsletter(NewsletterEntity::TYPE_STANDARD);
    $this->createNewsletter(NewsletterEntity::TYPE_NOTIFICATION);
    $this->createNewsletter(NewsletterEntity::TYPE_RE_ENGAGEMENT);
    // Emails outside the listing still mean the user has emails, and the
    // unauthorized sender notice covers them.
    $this->createNewsletter(NewsletterEntity::TYPE_WELCOME);
    $this->createNewsletter(NewsletterEntity::TYPE_AUTOMATION);

    verify($this->repository->countUserCreatedNewsletters())->equals(5);
  }

  public function testItCountsTrashedNewsletters(): void {
    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_STANDARD);
    $newsletter->setDeletedAt(new \DateTimeImmutable());
    $this->entityManager->flush();

    verify($this->repository->countUserCreatedNewsletters())->equals(1);
  }

  public function testItGetsStandardAndAutomationNewsletterList() {
    $standardNewsletter = $this->createNewsletter(NewsletterEntity::TYPE_STANDARD, NewsletterEntity::STATUS_SENT);
    $activeAutomation = $this->createNewsletter(NewsletterEntity::TYPE_AUTOMATION, NewsletterEntity::STATUS_ACTIVE);
    $transactionalAutomation = $this->createNewsletter(NewsletterEntity::TYPE_AUTOMATION_TRANSACTIONAL, NewsletterEntity::STATUS_ACTIVE);
    $draftAutomation = $this->createNewsletter(NewsletterEntity::TYPE_AUTOMATION, NewsletterEntity::STATUS_DRAFT);
    $deletedAutomation = $this->createNewsletter(NewsletterEntity::TYPE_AUTOMATION, NewsletterEntity::STATUS_ACTIVE);
    $deletedAutomation->setDeletedAt(new \DateTimeImmutable());
    $this->entityManager->flush();
    $notification = $this->createNewsletter(NewsletterEntity::TYPE_NOTIFICATION, NewsletterEntity::STATUS_ACTIVE);

    $newsletterIds = array_map(function(NewsletterEntity $newsletter) {
      return $newsletter->getId();
    }, $this->repository->getStandardAndAutomationNewsletterList());

    $this->assertContains($standardNewsletter->getId(), $newsletterIds);
    $this->assertContains($activeAutomation->getId(), $newsletterIds);
    $this->assertContains($transactionalAutomation->getId(), $newsletterIds);
    $this->assertNotContains($draftAutomation->getId(), $newsletterIds);
    $this->assertNotContains($deletedAutomation->getId(), $newsletterIds);
    $this->assertNotContains($notification->getId(), $newsletterIds);
  }

  public function testItExcludesLatestNewsletterReplayTasksFromStandardSentCount(): void {
    (new NewsletterFactory())
      ->withSentStatus()
      ->withSendingQueue([
        'processed_at' => Carbon::parse('2036-01-02 10:00:00'),
      ])
      ->create();
    $replayNewsletter = (new NewsletterFactory())
      ->withSentStatus()
      ->withSendingQueue([
        'processed_at' => Carbon::parse('2036-01-02 11:00:00'),
      ])
      ->create();

    $replayQueue = $replayNewsletter->getLatestQueue();
    $this->assertInstanceOf(SendingQueueEntity::class, $replayQueue);
    $replayTask = $replayQueue->getTask();
    $this->assertInstanceOf(ScheduledTaskEntity::class, $replayTask);
    $replayTask->setMeta([
      NewsletterReplayMetadata::LATEST_NEWSLETTER_REPLAY => true,
    ]);
    $this->entityManager->flush();

    $this->assertSame(1, $this->repository->getStandardNewsletterSentCount(Carbon::parse('2036-01-01 00:00:00')));
  }

  public function testItBulkTrashNewslettersAndChildren() {
    $standardNewsletter = $this->createNewsletter(NewsletterEntity::TYPE_STANDARD);
    $this->createQueueWithTaskAndSegmentAndSubscribers($standardNewsletter);
    $notification = $this->createNewsletter(NewsletterEntity::TYPE_NOTIFICATION, NewsletterEntity::STATUS_ACTIVE);
    $notificationHistory = $this->createNewsletter(NewsletterEntity::TYPE_NOTIFICATION_HISTORY, NewsletterEntity::STATUS_SCHEDULED, $notification);
    $this->createQueueWithTaskAndSegmentAndSubscribers($notificationHistory);
    $this->repository->bulkTrash([$standardNewsletter->getId(), $notification->getId()]);
    $this->entityManager->refresh($standardNewsletter);
    $this->entityManager->refresh($notification);

    // Should trash the newsletters
    verify($standardNewsletter->getDeletedAt())->notNull();
    verify($notification->getDeletedAt())->notNull();

    // Should trash sending queue and task
    $standardQueue = $standardNewsletter->getLatestQueue();
    $this->assertInstanceOf(SendingQueueEntity::class, $standardQueue);
    $this->entityManager->refresh($standardQueue);
    verify($standardQueue->getDeletedAt())->notNull();
    $scheduledTask = $standardQueue->getTask();
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    $this->entityManager->refresh($scheduledTask);
    verify($scheduledTask->getDeletedAt())->notNull();

    // Should trash children + task + queue
    $this->entityManager->refresh($notificationHistory);
    verify($notificationHistory->getDeletedAt())->notNull();
    $notificationHistory = $notificationHistory->getLatestQueue();
    $this->assertInstanceOf(SendingQueueEntity::class, $notificationHistory);
    $this->entityManager->refresh($notificationHistory);
    verify($notificationHistory->getDeletedAt())->notNull();
    $scheduledTask = $notificationHistory->getTask();
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    $this->entityManager->refresh($scheduledTask);
    verify($scheduledTask->getDeletedAt())->notNull();
  }

  public function testItBulkRestoresNewslettersAndChildren() {
    $standardNewsletter = $this->createNewsletter(NewsletterEntity::TYPE_STANDARD, NewsletterEntity::STATUS_SENDING);
    $this->createQueueWithTaskAndSegmentAndSubscribers($standardNewsletter, null); // Null for scheduled task being processed
    $notification = $this->createNewsletter(NewsletterEntity::TYPE_NOTIFICATION, NewsletterEntity::STATUS_ACTIVE);
    $notificationHistory = $this->createNewsletter(NewsletterEntity::TYPE_NOTIFICATION_HISTORY, NewsletterEntity::STATUS_SCHEDULED, $notification);
    $this->createQueueWithTaskAndSegmentAndSubscribers($notificationHistory);
    // Trash
    $this->repository->bulkTrash([$standardNewsletter->getId(), $notification->getId()]);
    // Restore
    $this->repository->bulkRestore([$standardNewsletter->getId(), $notification->getId()]);
    $this->entityManager->refresh($standardNewsletter);
    $this->entityManager->refresh($notification);

    // Should trash the newsletters
    verify($standardNewsletter->getDeletedAt())->null();
    verify($notification->getDeletedAt())->null();
    verify($standardNewsletter->getStatus())->equals(NewsletterEntity::STATUS_SENDING);
    verify($notification->getStatus())->equals(NewsletterEntity::STATUS_ACTIVE);

    // Should restore sending queue and task
    $standardQueue = $standardNewsletter->getLatestQueue();
    $this->assertInstanceOf(SendingQueueEntity::class, $standardQueue);
    $this->entityManager->refresh($standardQueue);
    verify($standardQueue->getDeletedAt())->null();
    $scheduledTask = $standardQueue->getTask();
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    $this->entityManager->refresh($scheduledTask);
    verify($scheduledTask->getDeletedAt())->null();
    // Pause sending tasks which were in progress
    verify($scheduledTask->getStatus())->equals(ScheduledTaskEntity::STATUS_PAUSED);

    // Should restore children + task + queue
    $this->entityManager->refresh($notificationHistory);
    verify($notificationHistory->getDeletedAt())->null();
    $notificationHistoryQueue = $notificationHistory->getLatestQueue();
    $this->assertInstanceOf(SendingQueueEntity::class, $notificationHistoryQueue);
    $this->entityManager->refresh($notificationHistoryQueue);
    verify($notificationHistoryQueue->getDeletedAt())->null();
    $scheduledTask = $notificationHistoryQueue->getTask();
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    $this->entityManager->refresh($scheduledTask);
    verify($scheduledTask->getDeletedAt())->null();
    verify($scheduledTask->getStatus())->equals(ScheduledTaskEntity::STATUS_SCHEDULED);
  }

  public function testItGetsArchiveNewslettersForSegments() {
    $types = [
      NewsletterEntity::TYPE_STANDARD,
      NewsletterEntity::TYPE_NOTIFICATION_HISTORY,
    ];

    list($newsletters) = $this->createNewslettersAndSendingTasks($types);

    // set segment association for the last newsletter
    $segment = new SegmentEntity('Segment', SegmentEntity::TYPE_DEFAULT, 'description');
    $this->entityManager->persist($segment);
    $newsletterSegment = new NewsletterSegmentEntity($newsletters[1], $segment);
    $this->entityManager->persist($newsletterSegment);
    $this->entityManager->flush();

    verify($this->repository->findAll())->arrayCount(2);

    // return archives in a given segment
    $results = $this->repository->getArchives(['segmentIds' => [$segment->getId()]]);

    verify($results)->arrayCount(1);
    verify($results[0]->getId())->equals($newsletters[1]->getId());
    verify($results[0]->getType())->equals(NewsletterEntity::TYPE_NOTIFICATION_HISTORY);
  }

  public function testItGetsAllSubscribersArchiveNewslettersForAnySegment(): void {
    list($newsletters) = $this->createNewslettersAndSendingTasks([NewsletterEntity::TYPE_STANDARD, NewsletterEntity::TYPE_STANDARD]);
    (new NewsletterOption())->create($newsletters[0], NewsletterOptionFieldEntity::NAME_SEND_TO_ALL_SUBSCRIBERS, '1');
    $segment = (new SegmentFactory())->create();

    $results = $this->repository->getArchives(['segmentIds' => [$segment->getId()]]);

    verify(array_map(fn(NewsletterEntity $newsletter) => $newsletter->getId(), $results))->equals([$newsletters[0]->getId()]);
  }

  public function testItGetsAllArchiveNewsletters() {
    $types = [
      NewsletterEntity::TYPE_STANDARD,
      NewsletterEntity::TYPE_STANDARD, // should be returned
      NewsletterEntity::TYPE_WELCOME,
      NewsletterEntity::TYPE_AUTOMATIC,
      NewsletterEntity::TYPE_AUTOMATION,
      NewsletterEntity::TYPE_NOTIFICATION,
      NewsletterEntity::TYPE_NOTIFICATION_HISTORY, // should be returned
      NewsletterEntity::TYPE_NOTIFICATION_HISTORY,
    ];

    list($newsletters, $scheduledTasks) = $this->createNewslettersAndSendingTasks($types);

    // set the sending queue status of the first newsletter to null
    $scheduledTasks[0]->setStatus(null);
    $this->entityManager->persist($scheduledTasks[0]);

    // trash the last newsletter
    end($newsletters)->setDeletedAt(new Carbon());
    $this->entityManager->flush();

    verify($this->repository->findAll())->arrayCount(8);

    // archives return only:
    // 1. STANDARD and NOTIFICATION HISTORY newsletters
    // 2. active newsletters (i.e., not trashed)
    // 3. with sending queue records that are COMPLETED
    $results = $this->repository->getArchives();

    verify($results)->arrayCount(2);
    verify($results[0]->getId())->equals($newsletters[1]->getId());
    verify($results[0]->getType())->equals(NewsletterEntity::TYPE_STANDARD);
    verify($results[1]->getId())->equals($newsletters[6]->getId());
    verify($results[1]->getType())->equals(NewsletterEntity::TYPE_NOTIFICATION_HISTORY);
  }

  public function testItExcludesStandardArchiveNewslettersWithArchiveOptOut(): void {
    $missingOption = (new NewsletterFactory())
      ->withSendingQueue(['processed_at' => new Carbon('2024-01-04')])
      ->withSentStatus()
      ->withSubject('Visible without option')
      ->create();
    $visibleOption = (new NewsletterFactory())
      ->withOptions([NewsletterOptionFieldEntity::NAME_EXCLUDE_FROM_ARCHIVE => '0'])
      ->withSendingQueue(['processed_at' => new Carbon('2024-01-03')])
      ->withSentStatus()
      ->withSubject('Visible with option')
      ->create();
    $excludedOption = (new NewsletterFactory())
      ->withOptions([NewsletterOptionFieldEntity::NAME_EXCLUDE_FROM_ARCHIVE => '1'])
      ->withSendingQueue(['processed_at' => new Carbon('2024-01-02')])
      ->withSentStatus()
      ->withSubject('Excluded with option')
      ->create();
    $notificationHistory = (new NewsletterFactory())
      ->withType(NewsletterEntity::TYPE_NOTIFICATION_HISTORY)
      ->withOptions([NewsletterOptionFieldEntity::NAME_EXCLUDE_FROM_ARCHIVE => '1'])
      ->withSendingQueue(['processed_at' => new Carbon('2024-01-01')])
      ->withSentStatus()
      ->withSubject('Notification history')
      ->create();

    $resultIds = array_map(function(NewsletterEntity $newsletter): int {
      return (int)$newsletter->getId();
    }, $this->repository->getArchives());

    $this->assertContains($missingOption->getId(), $resultIds);
    $this->assertContains($visibleOption->getId(), $resultIds);
    $this->assertNotContains($excludedOption->getId(), $resultIds);
    $this->assertContains($notificationHistory->getId(), $resultIds);
  }

  /**
   * @dataProvider privateArchiveProvider
   */
  public function testItExcludesPrivateStandardNewslettersFromArchive(string $defaultVisibility, array $expectedSubjects): void {
    $this->diContainer->get(SettingsController::class)->set(ShareVisibility::SETTING_DEFAULT_VISIBILITY, $defaultVisibility);
    $emails = [
      'No option' => [],
      'Default' => [NewsletterOptionFieldEntity::NAME_SHARE_VISIBILITY => ShareVisibility::VISIBILITY_DEFAULT],
      'Public' => [NewsletterOptionFieldEntity::NAME_SHARE_VISIBILITY => ShareVisibility::VISIBILITY_PUBLIC],
      'Private' => [NewsletterOptionFieldEntity::NAME_SHARE_VISIBILITY => ShareVisibility::VISIBILITY_PRIVATE],
    ];
    foreach ($emails as $subject => $options) {
      (new NewsletterFactory())
        ->withOptions($options)
        ->withSendingQueue()
        ->withSentStatus()
        ->withSubject($subject)
        ->create();
    }
    (new NewsletterFactory())
      ->withType(NewsletterEntity::TYPE_NOTIFICATION_HISTORY)
      ->withOptions([NewsletterOptionFieldEntity::NAME_SHARE_VISIBILITY => ShareVisibility::VISIBILITY_PRIVATE])
      ->withSendingQueue()
      ->withSentStatus()
      ->withSubject('Notification history')
      ->create();

    $subjects = array_map(function(NewsletterEntity $newsletter): string {
      return (string)$newsletter->getSubject();
    }, $this->repository->getArchives());
    sort($subjects);

    $this->assertSame($expectedSubjects, $subjects);
  }

  public static function privateArchiveProvider(): array {
    return [
      'site default public' => [ShareVisibility::VISIBILITY_PUBLIC, ['Default', 'No option', 'Notification history', 'Public']],
      'site default private' => [ShareVisibility::VISIBILITY_PRIVATE, ['Notification history', 'Public']],
    ];
  }

  public function testItFiltersArchiveOptOutBeforeSegmentFilterAndLimit(): void {
    $segment = new SegmentEntity('Segment', SegmentEntity::TYPE_DEFAULT, 'description');
    $this->entityManager->persist($segment);
    $this->entityManager->flush();

    (new NewsletterFactory())
      ->withOptions([NewsletterOptionFieldEntity::NAME_EXCLUDE_FROM_ARCHIVE => '1'])
      ->withSegments([$segment])
      ->withSendingQueue(['processed_at' => new Carbon('2024-02-04')])
      ->withSentStatus()
      ->withSubject('Newest hidden')
      ->create();
    $firstVisible = (new NewsletterFactory())
      ->withSegments([$segment])
      ->withSendingQueue(['processed_at' => new Carbon('2024-02-03')])
      ->withSentStatus()
      ->withSubject('First visible')
      ->create();
    $secondVisible = (new NewsletterFactory())
      ->withOptions([NewsletterOptionFieldEntity::NAME_EXCLUDE_FROM_ARCHIVE => '0'])
      ->withSegments([$segment])
      ->withSendingQueue(['processed_at' => new Carbon('2024-02-02')])
      ->withSentStatus()
      ->withSubject('Second visible')
      ->create();
    (new NewsletterFactory())
      ->withSendingQueue(['processed_at' => new Carbon('2024-02-01')])
      ->withSentStatus()
      ->withSubject('Different segment')
      ->create();

    $results = $this->repository->getArchives([
      'segmentIds' => [$segment->getId()],
      'limit' => 2,
    ]);

    verify($results)->arrayCount(2);
    verify($results[0]->getId())->equals($firstVisible->getId());
    verify($results[1]->getId())->equals($secondVisible->getId());
  }

  public function testFindLatestSentStandardReturnsNewestSentCampaignsFirst(): void {
    $this->createSentStandardNewsletter('Older', '2026-01-01 10:00:00');
    $newest = $this->createSentStandardNewsletter('Newest', '2026-03-01 10:00:00');
    $middle = $this->createSentStandardNewsletter('Middle', '2026-02-01 10:00:00');
    (new NewsletterFactory())->withSubject('Draft')->withDraftStatus()->create();
    (new NewsletterFactory())
      ->withType(NewsletterEntity::TYPE_NOTIFICATION_HISTORY)
      ->withSentStatus()
      ->withSubject('Notification history')
      ->create();
    $deleted = $this->createSentStandardNewsletter('Trashed', '2026-04-01 10:00:00');
    $deleted->setDeletedAt(new Carbon());
    $this->entityManager->flush();

    $resultIds = array_map(function(NewsletterEntity $newsletter): ?int {
      return $newsletter->getId();
    }, $this->repository->findLatestSentStandard(2));

    verify($resultIds)->equals([$newest->getId(), $middle->getId()]);
  }

  public function testFindStuckPostNotificationParentsReturnsOneRowPerParent() {
    $parentPaused = $this->createNewsletter(NewsletterEntity::TYPE_NOTIFICATION, NewsletterEntity::STATUS_ACTIVE);
    // Multiple stuck histories under the same parent should collapse to one row
    $this->createNotificationHistoryWithTaskStatus($parentPaused, ScheduledTaskEntity::STATUS_PAUSED);
    $this->createNotificationHistoryWithTaskStatus($parentPaused, ScheduledTaskEntity::STATUS_PAUSED);
    $this->createNotificationHistoryWithTaskStatus($parentPaused, ScheduledTaskEntity::STATUS_PAUSED);

    $parentInvalid = $this->createNewsletter(NewsletterEntity::TYPE_NOTIFICATION, NewsletterEntity::STATUS_ACTIVE);
    $this->createNotificationHistoryWithTaskStatus($parentInvalid, ScheduledTaskEntity::STATUS_INVALID);

    // A parent with both paused and invalid histories should be flagged as invalid (more severe)
    $parentMixed = $this->createNewsletter(NewsletterEntity::TYPE_NOTIFICATION, NewsletterEntity::STATUS_ACTIVE);
    $this->createNotificationHistoryWithTaskStatus($parentMixed, ScheduledTaskEntity::STATUS_PAUSED);
    $this->createNotificationHistoryWithTaskStatus($parentMixed, ScheduledTaskEntity::STATUS_INVALID);

    // Healthy parent: still running, completed, not-sending — must not appear
    $parentHealthy = $this->createNewsletter(NewsletterEntity::TYPE_NOTIFICATION, NewsletterEntity::STATUS_ACTIVE);
    $this->createNotificationHistoryWithTaskStatus($parentHealthy, null);
    $this->createNotificationHistoryWithTaskStatus($parentHealthy, ScheduledTaskEntity::STATUS_COMPLETED);
    $draft = $this->createNewsletter(NewsletterEntity::TYPE_NOTIFICATION_HISTORY, NewsletterEntity::STATUS_DRAFT, $parentHealthy);
    $this->createQueueWithTaskAndSegmentAndSubscribers($draft, ScheduledTaskEntity::STATUS_PAUSED);

    $results = $this->repository->findStuckPostNotificationParents();

    verify($results)->arrayCount(3);

    $byParentId = [];
    foreach ($results as $row) {
      $parentId = $row['parent']->getId();
      $this->assertNotNull($parentId);
      $byParentId[$parentId] = $row['hasInvalid'];
    }

    $parentPausedId = (int)$parentPaused->getId();
    $parentInvalidId = (int)$parentInvalid->getId();
    $parentMixedId = (int)$parentMixed->getId();
    $parentHealthyId = (int)$parentHealthy->getId();

    verify(isset($byParentId[$parentPausedId]))->true();
    verify($byParentId[$parentPausedId])->false();

    verify(isset($byParentId[$parentInvalidId]))->true();
    verify($byParentId[$parentInvalidId])->true();

    verify(isset($byParentId[$parentMixedId]))->true();
    verify($byParentId[$parentMixedId])->true();

    verify(isset($byParentId[$parentHealthyId]))->false();
  }

  public function testFindStuckPostNotificationParentsIgnoresIssuesHeldAsOverdue() {
    $heldParent = $this->createNewsletter(NewsletterEntity::TYPE_NOTIFICATION, NewsletterEntity::STATUS_ACTIVE);
    $heldIssue = $this->createNewsletter(NewsletterEntity::TYPE_NOTIFICATION_HISTORY, NewsletterEntity::STATUS_SENDING, $heldParent);
    $heldTask = $this->createQueueWithTaskAndSegmentAndSubscribers($heldIssue, ScheduledTaskEntity::STATUS_PAUSED)->getTask();
    $this->assertInstanceOf(ScheduledTaskEntity::class, $heldTask);
    $heldTask->setPauseReason(ScheduledTaskEntity::PAUSE_REASON_OVERDUE);
    $this->entityManager->flush();

    $pausedParent = $this->createNewsletter(NewsletterEntity::TYPE_NOTIFICATION, NewsletterEntity::STATUS_ACTIVE);
    $this->createNotificationHistoryWithTaskStatus($pausedParent, ScheduledTaskEntity::STATUS_PAUSED);

    $results = $this->repository->findStuckPostNotificationParents();

    verify($results)->arrayCount(1);
    verify($results[0]['parent']->getId())->equals($pausedParent->getId());
  }

  public function testFindStuckPostNotificationParentsExcludesTrashedEntries() {
    $parent = $this->createNewsletter(NewsletterEntity::TYPE_NOTIFICATION, NewsletterEntity::STATUS_ACTIVE);
    $trashedHistory = $this->createNotificationHistoryWithTaskStatus($parent, ScheduledTaskEntity::STATUS_PAUSED);
    $trashedHistory->setDeletedAt(new Carbon());
    $this->entityManager->flush();

    $trashedParent = $this->createNewsletter(NewsletterEntity::TYPE_NOTIFICATION, NewsletterEntity::STATUS_ACTIVE);
    $trashedParent->setDeletedAt(new Carbon());
    $this->createNotificationHistoryWithTaskStatus($trashedParent, ScheduledTaskEntity::STATUS_PAUSED);
    $this->entityManager->flush();

    verify($this->repository->findStuckPostNotificationParents())->arrayCount(0);
  }

  public function testFindStuckPostNotificationParentsRespectsLimitAcrossDistinctParents() {
    // One noisy parent with many stuck histories — must not consume the limit
    $noisyParent = $this->createNewsletter(NewsletterEntity::TYPE_NOTIFICATION, NewsletterEntity::STATUS_ACTIVE);
    for ($i = 0; $i < 4; $i++) {
      $this->createNotificationHistoryWithTaskStatus($noisyParent, ScheduledTaskEntity::STATUS_PAUSED);
    }

    // Three other distinct stuck parents
    $otherParents = [];
    for ($i = 0; $i < 3; $i++) {
      $other = $this->createNewsletter(NewsletterEntity::TYPE_NOTIFICATION, NewsletterEntity::STATUS_ACTIVE);
      $this->createNotificationHistoryWithTaskStatus($other, ScheduledTaskEntity::STATUS_PAUSED);
      $otherParents[] = $other->getId();
    }

    $results = $this->repository->findStuckPostNotificationParents(2);
    verify($results)->arrayCount(2);

    $resultParentIds = array_map(fn(array $row) => $row['parent']->getId(), $results);
    verify(count(array_unique($resultParentIds)))->equals(2);
  }

  private function createNotificationHistoryWithTaskStatus(NewsletterEntity $parent, ?string $taskStatus): NewsletterEntity {
    $history = $this->createNewsletter(NewsletterEntity::TYPE_NOTIFICATION_HISTORY, NewsletterEntity::STATUS_SENDING, $parent);
    $this->createQueueWithTaskAndSegmentAndSubscribers($history, $taskStatus);
    return $history;
  }

  private function createNewsletter(string $type, string $status = NewsletterEntity::STATUS_DRAFT, $parent = null): NewsletterEntity {
    $newsletter = new NewsletterEntity();
    $newsletter->setType($type);
    $newsletter->setSubject('My Standard Newsletter');
    $newsletter->setBody(Fixtures::get('newsletter_body_template'));
    $newsletter->setStatus($status);
    $newsletter->setParent($parent);
    $this->entityManager->persist($newsletter);
    $this->entityManager->flush();
    return $newsletter;
  }

  private function createNewslettersAndSendingTasks(array $types): array {
    $newsletters = [];
    $scheduledTasks = [];
    for ($i = 0; $i < count($types); $i++) {
      $newsletters[$i] = $this->createNewsletter($types[$i]);

      $scheduledTasks[$i] = (new ScheduledTaskFactory())->create(SendingQueue::TASK_TYPE, SendingQueueEntity::STATUS_COMPLETED);
      (new SendingQueueFactory())->create($scheduledTasks[$i], $newsletters[$i]);
    }

    return [$newsletters, $scheduledTasks];
  }

  private function createSentStandardNewsletter(string $subject, string $sentAt): NewsletterEntity {
    $newsletter = (new NewsletterFactory())
      ->withSubject($subject)
      ->withSentStatus()
      ->create();
    $newsletter->setSentAt(new Carbon($sentAt));
    $this->entityManager->flush();
    return $newsletter;
  }

  private function createQueueWithTaskAndSegmentAndSubscribers(NewsletterEntity $newsletter, $status = ScheduledTaskEntity::STATUS_SCHEDULED): SendingQueueEntity {
    $task = new ScheduledTaskEntity();
    $task->setType(SendingQueue::TASK_TYPE);
    $task->setStatus($status);
    $this->entityManager->persist($task);

    $queue = new SendingQueueEntity();
    $queue->setNewsletter($newsletter);
    $queue->setTask($task);
    $this->entityManager->persist($queue);
    $newsletter->getQueues()->add($queue);

    $segment = new SegmentEntity("List for newsletter id {$newsletter->getId()}", SegmentEntity::TYPE_DEFAULT, 'Description');
    $this->entityManager->persist($segment);

    $subscriber = new SubscriberEntity();
    $subscriber->setEmail("sub{$newsletter->getId()}@mailpoet.com");
    $subscriber->setStatus(SubscriberEntity::STATUS_SUBSCRIBED);
    $this->entityManager->persist($subscriber);
    $this->entityManager->flush();
    $scheduledTaskSubscriber = new ScheduledTaskSubscriberEntity($task, $subscriber);
    $this->entityManager->persist($scheduledTaskSubscriber);

    $newsletterSegment = new NewsletterSegmentEntity($newsletter, $segment);
    $newsletter->getNewsletterSegments()->add($newsletterSegment);
    $this->entityManager->persist($newsletterSegment);
    $this->entityManager->flush();
    return $queue;
  }
}
