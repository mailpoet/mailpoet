<?php declare(strict_types = 1);

namespace MailPoet\Cron\Workers;

use MailPoet\Cache\TransientCache;
use MailPoet\Entities\ScheduledTaskEntity;
use MailPoet\Entities\SegmentEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Entities\SubscriberSegmentEntity;
use MailPoet\Segments\SegmentSubscribersRepository;
use MailPoet\Test\DataFactories\Segment as SegmentFactory;
use MailPoet\Test\DataFactories\Subscriber as SubscriberFactory;

class OrphanedSubscriptionsCleanupTest extends \MailPoetTest {
  /** @var OrphanedSubscriptionsCleanup */
  private $worker;

  public function _before() {
    parent::_before();
    $this->worker = $this->diContainer->get(OrphanedSubscriptionsCleanup::class);
  }

  public function testItRemovesListMembershipsOfDeletedSubscribersSoListCountsAreCorrect(): void {
    $segment = (new SegmentFactory())->create();
    $kept = (new SubscriberFactory())->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)->withSegments([$segment])->create();
    $deleted = (new SubscriberFactory())->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)->withSegments([$segment])->create();
    $segmentId = (int)$segment->getId();
    // A subscriber deleted without its list memberships, as older code did.
    $this->deleteSubscriberRow($deleted);
    $transientCache = $this->diContainer->get(TransientCache::class);
    $transientCache->setItem(TransientCache::SUBSCRIBERS_STATISTICS_COUNT_KEY, ['subscribed' => 2], $segmentId);

    $this->worker->processTaskStrategy($this->createTask(), microtime(true));

    verify($this->getMemberIds($segmentId))->equals([$kept->getId()]);
    verify($transientCache->getItem(TransientCache::SUBSCRIBERS_STATISTICS_COUNT_KEY, $segmentId))->null();
    $segment = $this->entityManager->find(SegmentEntity::class, $segmentId);
    $this->assertInstanceOf(SegmentEntity::class, $segment);
    $statistics = $this->diContainer->get(SegmentSubscribersRepository::class)->getSubscribersStatisticsCount($segment);
    verify($statistics['all'])->equals(1);
    verify($statistics[SubscriberEntity::STATUS_SUBSCRIBED])->equals(1);
  }

  public function testItContinuesFromTheSavedPositionAfterAnInterruptedRun(): void {
    $segment = (new SegmentFactory())->create();
    $before = (new SubscriberFactory())->withSegments([$segment])->create();
    $after = (new SubscriberFactory())->withSegments([$segment])->create();
    $segmentId = (int)$segment->getId();
    $beforeMembershipId = $this->getMembershipId($before, $segmentId);
    $this->deleteSubscriberRow($before);
    $this->deleteSubscriberRow($after);
    // An earlier run already got past the first membership.
    $task = $this->createTask();
    $task->setMeta(['last_id' => $beforeMembershipId]);
    $this->entityManager->flush();

    $this->worker->processTaskStrategy($task, microtime(true));

    verify($this->getMemberIds($segmentId))->equals([$before->getId()]);
  }

  private function createTask(): ScheduledTaskEntity {
    $task = new ScheduledTaskEntity();
    $task->setType(OrphanedSubscriptionsCleanup::TASK_TYPE);
    $task->setStatus(null);
    $this->entityManager->persist($task);
    $this->entityManager->flush();
    return $task;
  }

  private function deleteSubscriberRow(SubscriberEntity $subscriber): void {
    $subscribersTable = $this->entityManager->getClassMetadata(SubscriberEntity::class)->getTableName();
    $this->entityManager->getConnection()->executeStatement("DELETE FROM $subscribersTable WHERE id = :id", ['id' => $subscriber->getId()]);
  }

  private function getMembershipId(SubscriberEntity $subscriber, int $segmentId): int {
    $subscriberSegmentTable = $this->entityManager->getClassMetadata(SubscriberSegmentEntity::class)->getTableName();
    $id = $this->entityManager->getConnection()->executeQuery(
      "SELECT id FROM $subscriberSegmentTable WHERE subscriber_id = :subscriberId AND segment_id = :segmentId",
      ['subscriberId' => $subscriber->getId(), 'segmentId' => $segmentId]
    )->fetchOne();
    $this->assertIsNumeric($id);
    return (int)$id;
  }

  /** @return int[] */
  private function getMemberIds(int $segmentId): array {
    $subscriberSegmentTable = $this->entityManager->getClassMetadata(SubscriberSegmentEntity::class)->getTableName();
    $ids = $this->entityManager->getConnection()->executeQuery(
      "SELECT subscriber_id FROM $subscriberSegmentTable WHERE segment_id = :segmentId ORDER BY id",
      ['segmentId' => $segmentId]
    )->fetchFirstColumn();
    return array_map(fn($id): int => is_numeric($id) ? (int)$id : 0, $ids);
  }
}
