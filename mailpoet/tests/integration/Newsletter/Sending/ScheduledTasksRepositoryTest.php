<?php declare(strict_types = 1);

namespace MailPoet\Newsletter\Sending;

use MailPoet\Cron\Workers\Bounce;
use MailPoet\Cron\Workers\SendingQueue\SendingQueue as SendingQueueWorker;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\ScheduledTaskEntity;
use MailPoet\Entities\SendingQueueEntity;
use MailPoet\Test\DataFactories\Newsletter as NewsletterFactory;
use MailPoet\Test\DataFactories\ScheduledTask as ScheduledTaskFactory;
use MailPoet\Test\DataFactories\SendingQueue;
use MailPoetVendor\Carbon\Carbon;
use MailPoetVendor\Carbon\CarbonImmutable;

class ScheduledTasksRepositoryTest extends \MailPoetTest {
  private ScheduledTasksRepository $repository;
  private ScheduledTaskFactory $scheduledTaskFactory;
  private SendingQueue $sendingQueueFactory;

  public function _before() {
    parent::_before();
    $this->repository = $this->diContainer->get(ScheduledTasksRepository::class);
    $this->scheduledTaskFactory = new ScheduledTaskFactory();
    $this->sendingQueueFactory = new SendingQueue();
  }

  public function testItCanGetDueTasks() {
    $this->scheduledTaskFactory->create('test', ScheduledTaskEntity::STATUS_SCHEDULED, Carbon::now()->subDay(), Carbon::now()); // deleted (should not be fetched)
    $this->scheduledTaskFactory->create('test', ScheduledTaskEntity::STATUS_SCHEDULED, Carbon::now()->addDay()); // scheduled in future (should not be fetched)
    $this->scheduledTaskFactory->create('test', '', Carbon::now()->subDay()); // wrong status (should not be fetched)
    $this->scheduledTaskFactory->create('test', ScheduledTaskEntity::STATUS_CANCELLED, Carbon::now()->subDay()); // due, but cancelled (should not be fetched)
    $expectedResult[] = $this->scheduledTaskFactory->create('test', ScheduledTaskEntity::STATUS_SCHEDULED, Carbon::now()->subDay()); // due (scheduled in past)
    $expectedResult[] = $this->scheduledTaskFactory->create('test', ScheduledTaskEntity::STATUS_SCHEDULED, Carbon::now()->subDay()); // due (scheduled in past)
    $this->scheduledTaskFactory->create('test', ScheduledTaskEntity::STATUS_SCHEDULED, Carbon::now()->subDay()); // due (scheduled in past)

    $tasks = $this->repository->findDueByType('test', 2);
    $this->assertCount(2, $tasks);
    $this->assertSame($expectedResult, $tasks);
  }

  public function testItCanGetRunningTasks() {
    $expectedResult[] = $this->scheduledTaskFactory->create('test', null, Carbon::now()->subDay()); // running (scheduled in past)
    $this->scheduledTaskFactory->create('test', null, Carbon::now()->subDay(), Carbon::now()); // deleted (should not be fetched)
    $this->scheduledTaskFactory->create('test', null, Carbon::now()->addDay()); // scheduled in future (should not be fetched)
    $this->scheduledTaskFactory->create('test', ScheduledTaskEntity::STATUS_COMPLETED, Carbon::now()->subDay()); // wrong status (should not be fetched)
    $this->scheduledTaskFactory->create('test', ScheduledTaskEntity::STATUS_CANCELLED, Carbon::now()->subDay()); // wrong status (should not be fetched)

    $tasks = $this->repository->findRunningByType('test', 10);
    $this->assertSame($expectedResult, $tasks);
  }

  public function testItCanGetCompletedTasks() {
    $expectedResult[] = $this->scheduledTaskFactory->create('test', ScheduledTaskEntity::STATUS_COMPLETED, Carbon::now()->subDay()); // completed (scheduled in past)
    $this->scheduledTaskFactory->create('test', ScheduledTaskEntity::STATUS_COMPLETED, Carbon::now()->subDay(), Carbon::now()); // deleted (should not be fetched)
    $this->scheduledTaskFactory->create('test', ScheduledTaskEntity::STATUS_COMPLETED, Carbon::now()->addDay()); // scheduled in future (should not be fetched)
    $this->scheduledTaskFactory->create('test', ScheduledTaskEntity::STATUS_SCHEDULED, Carbon::now()->subDay()); // wrong status (should not be fetched)
    $this->scheduledTaskFactory->create('test', ScheduledTaskEntity::STATUS_CANCELLED, Carbon::now()->subDay()); // wrong status (should not be fetched)

    $tasks = $this->repository->findCompletedByType('test', 10);
    $this->assertSame($expectedResult, $tasks);
  }

  public function testItCanGetFutureScheduledTasks() {
    $expectedResult[] = $this->scheduledTaskFactory->create('test', ScheduledTaskEntity::STATUS_SCHEDULED, Carbon::now()->addDay()); // scheduled (in future)
    $this->scheduledTaskFactory->create('test', ScheduledTaskEntity::STATUS_SCHEDULED, Carbon::now()->addDay(), Carbon::now()); // deleted (should not be fetched)
    $this->scheduledTaskFactory->create('test', ScheduledTaskEntity::STATUS_SCHEDULED, Carbon::now()->subDay()); // scheduled in past (should not be fetched)
    $this->scheduledTaskFactory->create('test', null, Carbon::now()->addDay()); // wrong status (should not be fetched)
    $this->scheduledTaskFactory->create('test', ScheduledTaskEntity::STATUS_CANCELLED, Carbon::now()->addDay()); // wrong status (should not be fetched)

    $tasks = $this->repository->findFutureScheduledByType('test', 10);
    $this->assertSame($expectedResult, $tasks);
  }

  public function testItCanGetRunningSendingTasks(): void {
    // running task
    $task = $this->scheduledTaskFactory->create(SendingQueueWorker::TASK_TYPE, null, Carbon::now()->subDay());
    $this->sendingQueueFactory->create($task);
    $expectedResult[] = $task;
    // deleted task
    $task = $this->scheduledTaskFactory->create(SendingQueueWorker::TASK_TYPE, null, Carbon::now()->subDay(), Carbon::now());
    $this->sendingQueueFactory->create($task);
    // without sending queue
    $this->scheduledTaskFactory->create(SendingQueueWorker::TASK_TYPE, null, Carbon::now()->subDay());
    // scheduled in future
    $task = $this->scheduledTaskFactory->create(SendingQueueWorker::TASK_TYPE, ScheduledTaskEntity::STATUS_COMPLETED, Carbon::now()->addDay());
    $this->sendingQueueFactory->create($task);
    // wrong status
    $task = $this->scheduledTaskFactory->create(SendingQueueWorker::TASK_TYPE, ScheduledTaskEntity::STATUS_SCHEDULED, Carbon::now()->subDay());
    $this->sendingQueueFactory->create($task);

    $tasks = $this->repository->findRunningSendingTasks();
    $this->assertSame($expectedResult, $tasks);
  }

  public function testCanCountByStatus() {
    $this->scheduledTaskFactory->create('sending', ScheduledTaskEntity::STATUS_SCHEDULED, Carbon::now()->addDay());
    $this->scheduledTaskFactory->create('sending', ScheduledTaskEntity::STATUS_SCHEDULED, Carbon::now()->addDays(20));
    $this->scheduledTaskFactory->create('sending', ScheduledTaskEntity::STATUS_PAUSED, Carbon::now()->addDay());
    $this->scheduledTaskFactory->create('sending', ScheduledTaskEntity::STATUS_PAUSED, Carbon::now()->addDays(3));
    $this->scheduledTaskFactory->create('sending', ScheduledTaskEntity::STATUS_PAUSED, Carbon::now()->addDays(5));
    $this->scheduledTaskFactory->create('sending', ScheduledTaskEntity::STATUS_INVALID, Carbon::now()->addDays(4));
    $this->scheduledTaskFactory->create('sending', ScheduledTaskEntity::STATUS_CANCELLED, Carbon::now()->subDay());
    $this->scheduledTaskFactory->create('sending', ScheduledTaskEntity::STATUS_CANCELLED, Carbon::now()->addDay());
    $this->scheduledTaskFactory->create('sending', null, Carbon::now()->addDays(4));

    $counts = $this->repository->getCountsPerStatus();
    $this->assertEquals([
      ScheduledTaskEntity::STATUS_SCHEDULED => 2,
      ScheduledTaskEntity::STATUS_PAUSED => 3,
      ScheduledTaskEntity::STATUS_INVALID => 1,
      ScheduledTaskEntity::VIRTUAL_STATUS_RUNNING => 1,
      ScheduledTaskEntity::STATUS_COMPLETED => 0,
      ScheduledTaskEntity::STATUS_CANCELLED => 2,
    ], $counts);
  }

  public function testItCanFetchBasicTasksData() {
    $task1 = $this->scheduledTaskFactory->create(SendingQueueWorker::TASK_TYPE, ScheduledTaskEntity::STATUS_SCHEDULED, Carbon::now()->addDay());
    $task2 = $this->scheduledTaskFactory->create(Bounce::TASK_TYPE, ScheduledTaskEntity::VIRTUAL_STATUS_RUNNING, Carbon::now()->addDay());
    $this->scheduledTaskFactory->create(Bounce::TASK_TYPE, ScheduledTaskEntity::VIRTUAL_STATUS_RUNNING, Carbon::now()->addDay(), Carbon::now()); // deleted (should not be fetched)
    $data = $this->repository->getLatestTasks();
    verify(count($data))->equals(2);
    $ids = array_map(function ($d){
      return $d->getId();
    }, $data);
    $types = array_map(function ($d){
      return $d->getType();
    }, $data);
    $this->assertContains($task1->getId(), $ids);
    $this->assertContains($task2->getId(), $ids);
    $this->assertContains(SendingQueueWorker::TASK_TYPE, $types);
    $this->assertContains(Bounce::TASK_TYPE, $types);
    verify(is_int($data[1]->getPriority()))->true();
    verify($data[1]->getUpdatedAt())->instanceOf(\DateTimeInterface::class);
    verify($data[1]->getStatus())->null(); // running tasks have status null
    verify($data[0])->instanceOf(ScheduledTaskEntity::class);
    verify($data[1])->instanceOf(ScheduledTaskEntity::class);
  }

  public function testItCanFilterTasksByType() {
    $this->scheduledTaskFactory->create(SendingQueueWorker::TASK_TYPE, ScheduledTaskEntity::STATUS_COMPLETED, Carbon::now()->addDay());
    $this->scheduledTaskFactory->create(Bounce::TASK_TYPE, ScheduledTaskEntity::STATUS_COMPLETED, Carbon::now()->addDay());
    $this->scheduledTaskFactory->create(Bounce::TASK_TYPE, ScheduledTaskEntity::VIRTUAL_STATUS_RUNNING, Carbon::now()->addDay(), Carbon::now()); // deleted (should not be fetched)
    $data = $this->repository->getLatestTasks(Bounce::TASK_TYPE);
    verify(count($data))->equals(1);
    verify($data[0]->getType())->equals(Bounce::TASK_TYPE);
  }

  public function testItCanFilterTasksByStatus() {
    $this->scheduledTaskFactory->create(SendingQueueWorker::TASK_TYPE, ScheduledTaskEntity::STATUS_COMPLETED, Carbon::now()->addDay());
    $this->scheduledTaskFactory->create(SendingQueueWorker::TASK_TYPE, ScheduledTaskEntity::STATUS_PAUSED, Carbon::now()->addDay());
    $this->scheduledTaskFactory->create(SendingQueueWorker::TASK_TYPE, ScheduledTaskEntity::STATUS_CANCELLED, Carbon::now()->subDay());
    $this->scheduledTaskFactory->create(SendingQueueWorker::TASK_TYPE, ScheduledTaskEntity::STATUS_COMPLETED, Carbon::now()->addDay(), Carbon::now()); // deleted (should not be fetched)
    $data = $this->repository->getLatestTasks(null, [ScheduledTaskEntity::STATUS_COMPLETED]);
    verify(count($data))->equals(1);
    verify($data[0]->getStatus())->equals(ScheduledTaskEntity::STATUS_COMPLETED);
  }

  public function testItDoesNotFailForSendingTaskWithoutQueue() {
    $this->scheduledTaskFactory->create(
      SendingQueueWorker::TASK_TYPE,
      ScheduledTaskEntity::VIRTUAL_STATUS_RUNNING,
      Carbon::now()->addDay()
    );
    $data = $this->repository->getLatestTasks();
    verify(count($data))->equals(1);
  }

  public function testItTouchesAllScheduledTasksByIds(): void {
    $originalUpdatedAt = CarbonImmutable::now()->subDay();
    $touched[] = $this->scheduledTaskFactory->create('test', null, Carbon::now()->subDay(), null, $originalUpdatedAt);
    $untouched[] = $this->scheduledTaskFactory->create('test', null, Carbon::now()->subDay(), null, $originalUpdatedAt);
    $this->repository->touchAllByIds([$touched[0]->getId()]);

    // check touched task
    $this->entityManager->clear();
    $scheduledTask = $this->repository->findOneById($touched[0]->getId());
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    $updatedAt = $scheduledTask->getUpdatedAt();
    $this->assertInstanceOf(\DateTime::class, $updatedAt);
    $this->assertGreaterThan($originalUpdatedAt->getTimestamp(), $updatedAt->getTimestamp());
    // check untouched task
    $scheduledTask = $this->repository->findOneById($untouched[0]->getId());
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    $updatedAt = $scheduledTask->getUpdatedAt();
    $this->assertInstanceOf(\DateTime::class, $updatedAt);
    $this->assertEquals($updatedAt->getTimestamp(), $originalUpdatedAt->getTimestamp());
  }

  public function testItCanGetScheduledSendingTasks(): void {
    // scheduled task
    $task = $this->scheduledTaskFactory->create(SendingQueueWorker::TASK_TYPE, ScheduledTaskEntity::STATUS_SCHEDULED, Carbon::now()->subDay());
    $this->sendingQueueFactory->create($task);
    $expectedResult[] = $task;
    // deleted task
    $task = $this->scheduledTaskFactory->create(SendingQueueWorker::TASK_TYPE, ScheduledTaskEntity::STATUS_SCHEDULED, Carbon::now()->subDay(), Carbon::now());
    $this->sendingQueueFactory->create($task);
    // without sending queue
    $this->scheduledTaskFactory->create(SendingQueueWorker::TASK_TYPE, ScheduledTaskEntity::STATUS_SCHEDULED, Carbon::now()->subDay());
    // wrong status
    $task = $this->scheduledTaskFactory->create(SendingQueueWorker::TASK_TYPE, ScheduledTaskEntity::STATUS_COMPLETED, Carbon::now()->subDay());
    $this->sendingQueueFactory->create($task);
    // wrong status
    $task = $this->scheduledTaskFactory->create(SendingQueueWorker::TASK_TYPE, ScheduledTaskEntity::STATUS_CANCELLED, Carbon::now()->subDay());
    $this->sendingQueueFactory->create($task);
    // wrong type
    $task = $this->scheduledTaskFactory->create('test', ScheduledTaskEntity::STATUS_SCHEDULED, Carbon::now()->subDay());
    $this->sendingQueueFactory->create($task);
    // scheduled in the future
    $task = $this->scheduledTaskFactory->create(SendingQueueWorker::TASK_TYPE, ScheduledTaskEntity::STATUS_SCHEDULED, Carbon::now()->addDay());
    $this->sendingQueueFactory->create($task);

    $tasks = $this->repository->findScheduledSendingTasks();
    $this->assertSame($expectedResult, $tasks);
  }

  public function testItCanCancelScheduledOrRunningTask(): void {
    $scheduledTask = $this->scheduledTaskFactory->create('test', ScheduledTaskEntity::STATUS_SCHEDULED, Carbon::now()->addDay());
    $this->repository->cancelTask($scheduledTask);
    $cancelledTask = $this->repository->findOneById($scheduledTask->getId());
    $this->assertInstanceOf(ScheduledTaskEntity::class, $cancelledTask);
    $this->assertEquals(ScheduledTaskEntity::STATUS_CANCELLED, $cancelledTask->getStatus());
    $this->assertNotNull($cancelledTask->getCancelledAt());

    $runningTask = $this->scheduledTaskFactory->create('test', null, Carbon::now()->addDay());
    $this->repository->cancelTask($runningTask);
    $cancelledTask = $this->repository->findOneById($runningTask->getId());
    $this->assertInstanceOf(ScheduledTaskEntity::class, $cancelledTask);
    $this->assertEquals(ScheduledTaskEntity::STATUS_CANCELLED, $cancelledTask->getStatus());
    $this->assertNotNull($cancelledTask->getCancelledAt());
  }

  public function testItCantCancelCompletedOrPausedTask(): void {
    $completedTask = $this->scheduledTaskFactory->create('test', ScheduledTaskEntity::STATUS_COMPLETED, Carbon::now()->addDay());
    $this->expectException(\Exception::class);
    $this->expectExceptionMessage('Only scheduled and running tasks can be cancelled');
    $this->expectExceptionCode(400);
    $this->repository->cancelTask($completedTask);

    $pausedTask = $this->scheduledTaskFactory->create('test', ScheduledTaskEntity::STATUS_PAUSED, Carbon::now()->addDay());
    $this->expectException(\Exception::class);
    $this->expectExceptionMessage('Only scheduled and running tasks can be cancelled');
    $this->expectExceptionCode(400);
    $this->repository->cancelTask($pausedTask);
  }

  public function testItCanRescheduleCancelledScheduledTask(): void {
    $scheduledTask = $this->scheduledTaskFactory->create('test', ScheduledTaskEntity::STATUS_CANCELLED, Carbon::now()->addDay());
    $this->repository->rescheduleTask($scheduledTask);
    $rescheduledTask = $this->repository->findOneById($scheduledTask->getId());
    $this->assertInstanceOf(ScheduledTaskEntity::class, $rescheduledTask);
    $this->assertEquals(ScheduledTaskEntity::STATUS_SCHEDULED, $rescheduledTask->getStatus());
  }

  public function testItCanRescheduleCancelledRunningTaskAndResumesSendingQueue(): void {
    $sendingQueuesRepositoryMock = $this->createMock(SendingQueuesRepository::class);

    $runningTask = $this->scheduledTaskFactory->create('test', ScheduledTaskEntity::STATUS_CANCELLED, Carbon::now()->subDay());
    $runningTask->setSendingQueue($this->sendingQueueFactory->create($runningTask));
    $sendingQueuesRepositoryMock->expects($this->once())->method('resume')->with($runningTask->getSendingQueue());

    $scheduledTaskRepositoryMock = new ScheduledTasksRepository($this->entityManager, $sendingQueuesRepositoryMock);
    $scheduledTaskRepositoryMock->rescheduleTask($runningTask);

    $this->assertNull($runningTask->getStatus()); // running task has status null
    $this->assertNull($runningTask->getCancelledAt());
  }

  public function testItCantRescheduleCompletedOrScheduledOrRunningTask(): void {
    $completedTask = $this->scheduledTaskFactory->create('test', ScheduledTaskEntity::STATUS_COMPLETED, Carbon::now()->addDay());
    $this->expectException(\Exception::class);
    $this->expectExceptionMessage('Only cancelled tasks can be rescheduled');
    $this->expectExceptionCode(400);
    $this->repository->rescheduleTask($completedTask);

    $scheduledTask = $this->scheduledTaskFactory->create('test', ScheduledTaskEntity::STATUS_SCHEDULED, Carbon::now()->addDay());
    $this->expectException(\Exception::class);
    $this->expectExceptionMessage('Only cancelled tasks can be rescheduled');
    $this->expectExceptionCode(400);
    $this->repository->rescheduleTask($scheduledTask);

    $running = $this->scheduledTaskFactory->create('test', null, Carbon::now()->addDay());
    $this->expectException(\Exception::class);
    $this->expectExceptionMessage('Only cancelled tasks can be rescheduled');
    $this->expectExceptionCode(400);
    $this->repository->rescheduleTask($running);
  }

  public function testItFindsTasksPausedForSenderDomain(): void {
    $standard = $this->createPausedTask((new NewsletterFactory())->withSubject('Standard')->create(), true);
    $this->createPausedTask((new NewsletterFactory())->withReengagementType()->create(), true);
    $this->createPausedTask((new NewsletterFactory())->withSubject('Queue replay')->create(), true, [], [NewsletterReplayMetadata::LATEST_NEWSLETTER_REPLAY => true]);
    $this->createPausedTask((new NewsletterFactory())->withSubject('Task replay')->create(), true, [NewsletterReplayMetadata::LATEST_NEWSLETTER_REPLAY => true]);
    $withExtraMeta = $this->createPausedTask((new NewsletterFactory())->withSubject('Extra')->create(), true, ['other' => 'value/with/slashes']);

    $this->createPausedTask((new NewsletterFactory())->withSubject('No reason')->create(), false);
    $noStatus = $this->createPausedTask((new NewsletterFactory())->withSubject('No status')->create(), true);
    $noStatus->setStatus(null);
    $noStatus->setMeta([ScheduledTaskEntity::META_PAUSE_REASON => ScheduledTaskEntity::PAUSE_REASON_SENDER_DOMAIN]);
    $this->entityManager->flush();
    $this->createPausedTask((new NewsletterFactory())->withSubject('Trashed')->withDeleted()->create(), true);
    $deletedTask = $this->createPausedTask((new NewsletterFactory())->withSubject('Deleted task')->create(), true);
    $deletedTask->setDeletedAt(Carbon::now());
    $this->entityManager->flush();
    $this->createPausedTask((new NewsletterFactory())->withWelcomeTypeForSegment()->create(), true);

    $ids = array_map(fn(ScheduledTaskEntity $task) => $task->getId(), $this->repository->findPausedForSenderDomain());
    sort($ids);
    $expected = [$standard->getId(), $withExtraMeta->getId()];
    sort($expected);
    $this->assertSame($expected, $ids);
  }

  public function testItFindsHeldOverdueTasks(): void {
    $newer = $this->createHeldTask((new NewsletterFactory())->withSubject('Newer')->create(), Carbon::now()->subDays(2));
    $older = $this->createHeldTask((new NewsletterFactory())->withSubject('Older')->create(), Carbon::now()->subDays(5));
    $history = $this->createHeldTask((new NewsletterFactory())->withPostNotificationHistoryType()->create(), Carbon::now()->subDays(3));
    $reengagement = $this->createHeldTask((new NewsletterFactory())->withReengagementType()->create(), Carbon::now()->subDays(4));
    $withExtraMeta = $this->createHeldTask((new NewsletterFactory())->withSubject('Extra')->create(), Carbon::now()->subDays(1), ['other' => 'value/with/slashes']);

    $senderDomain = $this->createHeldTask((new NewsletterFactory())->withSubject('Sender domain')->create(), Carbon::now()->subDays(2));
    $senderDomain->setPauseReason(ScheduledTaskEntity::PAUSE_REASON_SENDER_DOMAIN);
    $this->createHeldTask((new NewsletterFactory())->withSubject('No reason')->create(), Carbon::now()->subDays(2), [], null, false);
    $this->createHeldTask((new NewsletterFactory())->withPostNotificationsType()->create(), Carbon::now()->subDays(2));
    $this->createHeldTask((new NewsletterFactory())->withWelcomeTypeForSegment()->create(), Carbon::now()->subDays(2));
    $this->createHeldTask((new NewsletterFactory())->withSubject('Queue replay')->create(), Carbon::now()->subDays(2), [], [NewsletterReplayMetadata::LATEST_NEWSLETTER_REPLAY => true]);
    $this->createHeldTask((new NewsletterFactory())->withSubject('Task replay')->create(), Carbon::now()->subDays(2), [NewsletterReplayMetadata::LATEST_NEWSLETTER_REPLAY => true]);
    $this->createHeldTask((new NewsletterFactory())->withSubject('Trashed')->withDeleted()->create(), Carbon::now()->subDays(2));
    $deletedTask = $this->createHeldTask((new NewsletterFactory())->withSubject('Deleted task')->create(), Carbon::now()->subDays(2));
    $deletedTask->setDeletedAt(Carbon::now());
    $this->entityManager->flush();

    $ids = array_map(fn(ScheduledTaskEntity $task) => $task->getId(), $this->repository->findHeldOverdue());
    $this->assertSame(
      [$older->getId(), $reengagement->getId(), $history->getId(), $newer->getId(), $withExtraMeta->getId()],
      $ids
    );
  }

  public function testItFindsHeldOverdueTasksForOneNewsletter(): void {
    $newsletter = (new NewsletterFactory())->withSubject('Target')->create();
    $first = $this->createHeldTask($newsletter, Carbon::now()->subDays(2));
    $second = $this->createHeldTask($newsletter, Carbon::now()->subDays(3));
    $second->setInProgress(true);
    $this->createHeldTask($newsletter, Carbon::now()->subDays(2), [], null, false);
    $this->createHeldTask((new NewsletterFactory())->withSubject('Other')->create(), Carbon::now()->subDays(2));
    $this->entityManager->flush();

    $ids = array_map(fn(ScheduledTaskEntity $task) => $task->getId(), $this->repository->findHeldOverdueForNewsletter($newsletter));
    sort($ids);
    $expected = [$first->getId(), $second->getId()];
    sort($expected);
    $this->assertSame($expected, $ids);
  }

  public function testItFindsUnconfirmedRunningCampaignTasksDueBefore(): void {
    $cutoff = Carbon::now()->subDay();
    $overdue = $this->createRunningCampaignTask(Carbon::now()->subDays(2));
    $history = $this->createRunningCampaignTask(Carbon::now()->subDays(2), (new NewsletterFactory())->withPostNotificationHistoryType()->create());
    $reengagement = $this->createRunningCampaignTask(Carbon::now()->subDays(2), (new NewsletterFactory())->withReengagementType()->create());
    $freshFromScheduler = $this->createRunningCampaignTask(Carbon::now()->subDays(2));
    $freshFromScheduler->setInProgress(null);
    $withConfirmedLookalike = $this->createRunningCampaignTask(Carbon::now()->subDays(2), null, ['other' => 'overdue_send_confirmed']);
    $legacy = $this->createRunningCampaignTask(null);
    $legacy->setCreatedAt(Carbon::now()->subDays(2));
    $this->entityManager->flush();

    $this->createRunningCampaignTask(Carbon::now()->subHours(2)); // not due yet
    $this->createRunningCampaignTask(Carbon::now()->subDays(2), null, [ScheduledTaskEntity::META_OVERDUE_SEND_CONFIRMED => true]);
    $this->createRunningCampaignTask(Carbon::now()->subDays(2), null, [], 1); // already sent to someone
    $inProgress = $this->createRunningCampaignTask(Carbon::now()->subDays(2));
    $inProgress->setInProgress(true);
    $this->createRunningCampaignTask(Carbon::now()->subDays(2))->setStatus(ScheduledTaskEntity::STATUS_SCHEDULED);
    $this->createRunningCampaignTask(Carbon::now()->subDays(2))->setStatus(ScheduledTaskEntity::STATUS_PAUSED);
    $this->createRunningCampaignTask(Carbon::now()->subDays(2), (new NewsletterFactory())->withWelcomeTypeForSegment()->create());
    $this->createRunningCampaignTask(Carbon::now()->subDays(2), (new NewsletterFactory())->withPostNotificationsType()->create());
    $this->createRunningCampaignTask(Carbon::now()->subDays(2), (new NewsletterFactory())->withSubject('Trashed')->withDeleted()->create());
    $this->createRunningCampaignTask(Carbon::now()->subDays(2), null, [NewsletterReplayMetadata::LATEST_NEWSLETTER_REPLAY => true]);
    $this->createRunningCampaignTask(Carbon::now()->subDays(2), null, [], 0, [NewsletterReplayMetadata::LATEST_NEWSLETTER_REPLAY => true]);
    $this->createRunningCampaignTask(Carbon::now()->subDays(2))->setDeletedAt(Carbon::now());
    $this->entityManager->flush();

    $ids = array_map(fn(ScheduledTaskEntity $task) => $task->getId(), $this->repository->findUnconfirmedRunningCampaignTasksDueBefore($cutoff));
    sort($ids);
    $expected = array_map(fn(ScheduledTaskEntity $task) => $task->getId(), [$overdue, $history, $reengagement, $freshFromScheduler, $withConfirmedLookalike, $legacy]);
    sort($expected);
    $this->assertSame($expected, $ids);
  }

  public function testItFindsCompletedTasksOfSendingNotificationHistory(): void {
    $expected = $this->createTaskOfNotificationHistory();
    $this->createTaskOfNotificationHistory(ScheduledTaskEntity::STATUS_CANCELLED);
    $this->createTaskOfNotificationHistory(null);
    $this->createTaskOfNotificationHistory(ScheduledTaskEntity::STATUS_COMPLETED, NewsletterEntity::STATUS_SENT);
    $this->createTaskOfNotificationHistory(ScheduledTaskEntity::STATUS_COMPLETED, NewsletterEntity::STATUS_SENDING, NewsletterEntity::TYPE_STANDARD);
    $otherTaskType = $this->createTaskOfNotificationHistory();
    $otherTaskType->setType('other');
    $deletedTask = $this->createTaskOfNotificationHistory();
    $deletedTask->setDeletedAt(Carbon::now());
    $trashed = $this->createTaskOfNotificationHistory();
    $queue = $trashed->getSendingQueue();
    $this->assertInstanceOf(SendingQueueEntity::class, $queue);
    $newsletter = $queue->getNewsletter();
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    $newsletter->setDeletedAt(Carbon::now());
    $this->entityManager->flush();

    $tasks = $this->repository->findCompletedTasksOfSendingNotificationHistory(Carbon::now()->addMinute(), 10);

    $this->assertSame([$expected], $tasks);
    $this->assertSame([], $this->repository->findCompletedTasksOfSendingNotificationHistory(Carbon::now()->subMinute(), 10));
  }

  public function testItLimitsCompletedTasksOfSendingNotificationHistory(): void {
    $this->createTaskOfNotificationHistory();
    $this->createTaskOfNotificationHistory();
    $this->createTaskOfNotificationHistory();

    $this->assertCount(2, $this->repository->findCompletedTasksOfSendingNotificationHistory(Carbon::now()->addMinute(), 2));
  }

  public function testItDoesNotFinishNotificationHistoryWhenRecipientIsRetried(): void {
    $task = $this->createTaskOfNotificationHistory();
    $table = $this->entityManager->getClassMetadata(ScheduledTaskEntity::class)->getTableName();
    $this->entityManager->getConnection()->executeStatement("UPDATE $table SET status = NULL WHERE id = :id", ['id' => $task->getId()]);

    $this->assertFalse($this->repository->finishInterruptedNotificationHistory($task));

    $this->entityManager->refresh($task);
    $queue = $task->getSendingQueue();
    $newsletter = $queue ? $queue->getNewsletter() : null;
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    $this->entityManager->refresh($newsletter);
    $this->assertNull($task->getStatus());
    $this->assertSame(NewsletterEntity::STATUS_SENDING, $newsletter->getStatus());
  }

  public function testClaimForOverdueHoldPausesTaskWithFreshSchedulerState(): void {
    $task = $this->createRunningCampaignTask(Carbon::now()->subDays(2), null, ['keep' => 'me']);
    $task->setInProgress(null);
    $this->entityManager->flush();

    $this->assertTrue($this->repository->claimForOverdueHold($task));

    $this->assertSame(ScheduledTaskEntity::STATUS_PAUSED, $task->getStatus());
    $this->assertSame(ScheduledTaskEntity::PAUSE_REASON_OVERDUE, $task->getPauseReason());
    $this->assertSame('me', ($task->getMeta() ?? [])['keep'] ?? null);
    $this->assertSame($task->getId(), $this->repository->findHeldOverdue()[0]->getId());
  }

  public function testClaimForOverdueHoldLosesToTheWorker(): void {
    $busy = $this->createRunningCampaignTask(Carbon::now()->subDays(2));
    $busy->setInProgress(true);
    $started = $this->createRunningCampaignTask(Carbon::now()->subDays(2), null, [], 1);
    $scheduled = $this->createRunningCampaignTask(Carbon::now()->subDays(2));
    $scheduled->setStatus(ScheduledTaskEntity::STATUS_SCHEDULED);
    $this->entityManager->flush();

    foreach ([$busy, $started, $scheduled] as $task) {
      $status = $task->getStatus();
      $this->assertFalse($this->repository->claimForOverdueHold($task));
      $this->assertSame($status, $task->getStatus());
      $this->assertNull($task->getPauseReason());
    }
  }

  public function testClaimForOverdueHoldRefreshesTaskWhenItLost(): void {
    $task = $this->createRunningCampaignTask(Carbon::now()->subDays(2));
    $this->entityManager->getConnection()->executeStatement(
      'UPDATE ' . $this->entityManager->getClassMetadata(ScheduledTaskEntity::class)->getTableName() . ' SET in_progress = 1 WHERE id = ' . $task->getId()
    );
    $this->assertNotTrue($task->getInProgress());

    $this->assertFalse($this->repository->claimForOverdueHold($task));
    $this->assertTrue($task->getInProgress());
  }

  public function testClaimForOverdueHoldHandlesMetaWrittenByNativeSql(): void {
    $task = $this->createRunningCampaignTask(Carbon::now()->subDays(2));
    $this->setRawMeta($task, '{"z": "café \/ x", "ratio": 1.0, "a":[1, 2]}');

    $this->assertTrue($this->repository->claimForOverdueHold($task));

    $raw = $this->getRawMeta($task);
    $this->assertStringContainsString('"ratio":1.0', $raw);
    $this->assertStringContainsString('"z":"café / x"', $raw);
    $this->assertStringContainsString('"pause_reason":"overdue"', $raw);
    $this->assertSame(ScheduledTaskEntity::PAUSE_REASON_OVERDUE, $this->repository->findHeldOverdue()[0]->getPauseReason());
  }

  private function createHeldTask(NewsletterEntity $newsletter, \DateTimeInterface $scheduledAt, array $extraMeta = [], ?array $queueMeta = null, bool $withReason = true): ScheduledTaskEntity {
    $task = $this->scheduledTaskFactory->create(SendingQueueWorker::TASK_TYPE, ScheduledTaskEntity::STATUS_PAUSED, $scheduledAt);
    $queue = $this->sendingQueueFactory->create($task, $newsletter);
    $queue->setMeta($queueMeta);
    $meta = $extraMeta;
    if ($withReason) {
      $meta[ScheduledTaskEntity::META_PAUSE_REASON] = ScheduledTaskEntity::PAUSE_REASON_OVERDUE;
    }
    $task->setMeta($meta ?: null);
    $this->entityManager->flush();
    return $task;
  }

  private function createRunningCampaignTask(?\DateTimeInterface $scheduledAt, ?NewsletterEntity $newsletter = null, array $meta = [], int $countProcessed = 0, ?array $queueMeta = null): ScheduledTaskEntity {
    $task = $this->scheduledTaskFactory->create(SendingQueueWorker::TASK_TYPE, null, $scheduledAt);
    $queue = $this->sendingQueueFactory->create($task, $newsletter ?? (new NewsletterFactory())->withSubject('Running')->create());
    $queue->setCountProcessed($countProcessed);
    $queue->setMeta($queueMeta);
    $task->setMeta($meta ?: null);
    $this->entityManager->flush();
    return $task;
  }

  private function createTaskOfNotificationHistory(
    ?string $taskStatus = ScheduledTaskEntity::STATUS_COMPLETED,
    string $newsletterStatus = NewsletterEntity::STATUS_SENDING,
    string $newsletterType = NewsletterEntity::TYPE_NOTIFICATION_HISTORY
  ): ScheduledTaskEntity {
    $newsletter = (new NewsletterFactory())->withType($newsletterType)->withStatus($newsletterStatus)->create();
    $task = $this->scheduledTaskFactory->create(SendingQueueWorker::TASK_TYPE, $taskStatus);
    $this->sendingQueueFactory->create($task, $newsletter);
    $this->entityManager->refresh($task);
    return $task;
  }

  private function setRawMeta(ScheduledTaskEntity $task, string $meta): void {
    $table = $this->entityManager->getClassMetadata(ScheduledTaskEntity::class)->getTableName();
    $this->entityManager->getConnection()->executeStatement("UPDATE $table SET meta = :meta WHERE id = :id", ['meta' => $meta, 'id' => $task->getId()]);
    $this->entityManager->refresh($task);
  }

  private function getRawMeta(ScheduledTaskEntity $task): string {
    $table = $this->entityManager->getClassMetadata(ScheduledTaskEntity::class)->getTableName();
    $meta = $this->entityManager->getConnection()->fetchOne("SELECT meta FROM $table WHERE id = :id", ['id' => $task->getId()]);
    $this->assertIsString($meta);
    return $meta;
  }

  private function createPausedTask(NewsletterEntity $newsletter, bool $withReason, array $extraMeta = [], ?array $queueMeta = null): ScheduledTaskEntity {
    $task = $this->scheduledTaskFactory->create(SendingQueueWorker::TASK_TYPE, ScheduledTaskEntity::STATUS_PAUSED);
    $queue = $this->sendingQueueFactory->create($task, $newsletter);
    $queue->setMeta($queueMeta);
    $meta = $extraMeta;
    if ($withReason) {
      $meta[ScheduledTaskEntity::META_PAUSE_REASON] = ScheduledTaskEntity::PAUSE_REASON_SENDER_DOMAIN;
    }
    $task->setMeta($meta ?: null);
    $this->entityManager->flush();
    return $task;
  }
}
