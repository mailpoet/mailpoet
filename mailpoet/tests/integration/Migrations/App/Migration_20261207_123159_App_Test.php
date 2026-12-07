<?php declare(strict_types = 1);

namespace MailPoet\Migrations\App;

use MailPoet\Cache\TransientCache;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Entities\SubscriberSegmentEntity;
use MailPoet\Segments\SegmentSubscribersRepository;
use MailPoet\Test\DataFactories\Segment as SegmentFactory;
use MailPoet\Test\DataFactories\Subscriber as SubscriberFactory;

//phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps
class Migration_20261207_123159_App_Test extends \MailPoetTest {
  public function testItRemovesListMembershipsOfDeletedSubscribersSoListCountsAreCorrect(): void {
    $segment = (new SegmentFactory())->create();
    $kept = (new SubscriberFactory())->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)->withSegments([$segment])->create();
    $deleted = (new SubscriberFactory())->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)->withSegments([$segment])->create();
    $segmentId = (int)$segment->getId();

    // A subscriber deleted without its list memberships, as older code did.
    $subscribersTable = $this->entityManager->getClassMetadata(SubscriberEntity::class)->getTableName();
    $this->entityManager->getConnection()->executeStatement("DELETE FROM $subscribersTable WHERE id = :id", ['id' => $deleted->getId()]);
    $transientCache = $this->diContainer->get(TransientCache::class);
    $transientCache->setItem(TransientCache::SUBSCRIBERS_STATISTICS_COUNT_KEY, ['subscribed' => 2], $segmentId);
    $this->entityManager->clear();

    (new Migration_20261207_123159_App($this->diContainer))->run();

    $memberIds = array_map(function (SubscriberSegmentEntity $subscriberSegment): ?int {
      $subscriber = $subscriberSegment->getSubscriber();
      return $subscriber ? $subscriber->getId() : null;
    }, $this->entityManager->getRepository(SubscriberSegmentEntity::class)->findBy(['segment' => $segmentId]));
    verify($memberIds)->equals([$kept->getId()]);
    verify($transientCache->getItem(TransientCache::SUBSCRIBERS_STATISTICS_COUNT_KEY, $segmentId))->null();
    $statistics = $this->diContainer->get(SegmentSubscribersRepository::class)->getSubscribersStatisticsCount($segment);
    verify($statistics['all'])->equals(1);
    verify($statistics[SubscriberEntity::STATUS_SUBSCRIBED])->equals(1);
  }
}
