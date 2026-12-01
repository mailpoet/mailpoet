<?php declare(strict_types = 1);

namespace MailPoet\Segments;

use MailPoet\Automation\Engine\Data\AutomationRun;
use MailPoet\Automation\Engine\Data\Subject;
use MailPoet\Automation\Engine\Storage\AutomationRunStorage;
use MailPoet\Entities\DynamicSegmentFilterData;
use MailPoet\Entities\DynamicSegmentFilterEntity;
use MailPoet\Entities\SegmentEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Entities\SubscriberSegmentEntity;
use MailPoet\Segments\DynamicSegments\Filters\AutomationsEvents;
use MailPoet\Segments\DynamicSegments\Filters\SubscriberSegment;
use MailPoet\Segments\DynamicSegments\Filters\UserRole;
use MailPoet\Subscribers\Source;
use MailPoet\Test\DataFactories\Automation as AutomationFactory;
use MailPoet\Test\DataFactories\DynamicSegment;
use MailPoet\Test\DataFactories\Segment as SegmentFactory;
use MailPoet\Test\DataFactories\Subscriber as SubscriberFactory;

class SegmentSubscribersRepositoryTest extends \MailPoetTest {

  /** @var SegmentSubscribersRepository */
  private $repository;

  /** @var SegmentsRepository */
  private $segmentRepository;

  public function _before() {
    parent::_before();
    $this->segmentRepository = $this->diContainer->get(SegmentsRepository::class);
    $this->repository = $this->diContainer->get(SegmentSubscribersRepository::class);
    $this->cleanup();
  }

  public function testItReturnsOnlySubscribedSubscribersForStaticSegment() {
    $segment = $this->segmentRepository->createOrUpdate('Segment' . rand(0, 10000));

    $this->createSubscriberEntity(); // Subscriber without segment

    $subscriberInSegment = $this->createSubscriberEntity();
    $subscriberInSegment->getSegments()->add(
      $this->createSubscriberSegmentEntity($segment, $subscriberInSegment)
    );

    $globallyUnsubscribedSubscriberInSegment = $this->createSubscriberEntity();
    $subscriberInSegment->getSegments()->add(
      $this->createSubscriberSegmentEntity($segment, $globallyUnsubscribedSubscriberInSegment)
    );
    $globallyUnsubscribedSubscriberInSegment->setStatus(SubscriberEntity::STATUS_UNSUBSCRIBED);

    $unsubscribedSubscriberInSegment = $this->createSubscriberEntity();
    $subscriberSegment = $this->createSubscriberSegmentEntity($segment, $unsubscribedSubscriberInSegment);
    $subscriberSegment->setStatus(SubscriberEntity::STATUS_UNSUBSCRIBED);
    $subscriberInSegment->getSegments()->add(
      $subscriberSegment
    );
    $this->entityManager->flush();

    $count = $this->repository->getSubscribersCount((int)$segment->getId());
    verify($count)->equals(3);
    $count = $this->repository->getSubscribersCount((int)$segment->getId(), SubscriberEntity::STATUS_SUBSCRIBED);
    verify($count)->equals(1);
    $ids = $this->repository->getSubscriberIdsInSegment((int)$segment->getId());
    verify($ids)->equals([$subscriberInSegment->getId()]);
    $filteredIds = $this->repository->findSubscribersIdsInSegment((int)$segment->getId(), [$subscriberInSegment->getId(), 20, 30]);
    verify($filteredIds)->equals([$subscriberInSegment->getId()]);
    $filteredIds = $this->repository->findSubscribersIdsInSegment((int)$segment->getId(), [$globallyUnsubscribedSubscriberInSegment->getId()]);
    verify($filteredIds)->equals([]);
  }

  public function testItReturnsSubscribersInDynamicSegments() {
    $segment = $this->createDynamicSegmentEntity();

    $wpUserEmail = 'user-role-test1@example.com';
    $this->tester->deleteWordPressUser($wpUserEmail);
    $this->tester->createWordPressUser($wpUserEmail, 'editor');
    $wpUserSubscriber = $this->entityManager
      ->getRepository(SubscriberEntity::class)
      ->findOneBy(['email' => $wpUserEmail]);
    $this->assertInstanceOf(SubscriberEntity::class, $wpUserSubscriber);
    $wpUserSubscriber->setStatus(SubscriberEntity::STATUS_SUBSCRIBED);
    $subscriberNoList = $this->createSubscriberEntity(); // Subscriber without segment
    $this->entityManager->flush();

    $count = $this->repository->getSubscribersCount((int)$segment->getId());
    verify($count)->equals(1);
    $count = $this->repository->getSubscribersCount((int)$segment->getId(), SubscriberEntity::STATUS_UNSUBSCRIBED);
    verify($count)->equals(0);
    $count = $this->repository->getSubscribersCount((int)$segment->getId(), SubscriberEntity::STATUS_SUBSCRIBED);
    verify($count)->equals(1);
    $ids = $this->repository->getSubscriberIdsInSegment((int)$segment->getId());
    verify($ids)->equals([$wpUserSubscriber->getId()]);
    $filteredIds = $this->repository->findSubscribersIdsInSegment((int)$segment->getId(), [$wpUserSubscriber->getId(), 20, 30]);
    verify($filteredIds)->equals([$wpUserSubscriber->getId()]);
    $filteredIds = $this->repository->findSubscribersIdsInSegment((int)$segment->getId(), [$subscriberNoList->getId()]);
    verify($filteredIds)->equals([]);

    $this->tester->deleteWordPressUser($wpUserEmail);
  }

  public function testGetSubscribersStatisticsCount() {
    $segment = $this->segmentRepository->createOrUpdate('Segment' . rand(0, 10000));
    $this->entityManager->persist($segment);
    $subscribersData = [
      ['status' => SubscriberEntity::STATUS_UNSUBSCRIBED],
      ['status' => SubscriberEntity::STATUS_SUBSCRIBED],
      ['status' => SubscriberEntity::STATUS_UNCONFIRMED],
      ['status' => SubscriberEntity::STATUS_BOUNCED],
    ];
    $subscriberSegments = [];
    $subscribers = [];

    // normal subscribers
    foreach ($subscribersData as $subscriberData) {
      $subscriber = $this->createSubscriberEntity();
      $subscriber->setStatus($subscriberData['status']);
      $subscriberSegments[] = $this->createSubscriberSegmentEntity($segment, $subscriber);
      $subscribers[] = $subscriber;
    }
    $this->entityManager->flush();

    $subscribersCount = $this->repository->getSubscribersStatisticsCount($segment);
    verify($subscribersCount[SubscriberEntity::STATUS_SUBSCRIBED])->equals(1);
    verify($subscribersCount[SubscriberEntity::STATUS_UNSUBSCRIBED])->equals(1);
    verify($subscribersCount[SubscriberEntity::STATUS_UNCONFIRMED])->equals(1);
    verify($subscribersCount[SubscriberEntity::STATUS_BOUNCED])->equals(1);

    // unsubscribed from this particular segment
    foreach ($subscriberSegments as $subscriberSegment) {
      $subscriberSegment->setStatus(SubscriberEntity::STATUS_UNSUBSCRIBED);
    }
    $this->entityManager->flush();

    $this->clearSubscribersCountCache();
    $subscribersCount = $this->repository->getSubscribersStatisticsCount($segment);
    verify($subscribersCount[SubscriberEntity::STATUS_SUBSCRIBED])->equals(0);
    verify($subscribersCount[SubscriberEntity::STATUS_UNSUBSCRIBED])->equals(4);
    verify($subscribersCount[SubscriberEntity::STATUS_UNCONFIRMED])->equals(0);
    verify($subscribersCount[SubscriberEntity::STATUS_BOUNCED])->equals(0);

    // trashed subscribers
    foreach ($subscriberSegments as $subscriberSegment) {
      $subscriberSegment->setStatus(SubscriberEntity::STATUS_SUBSCRIBED);
    }
    foreach ($subscribers as $subscriber) {
      $subscriber->setDeletedAt(new \DateTimeImmutable());
    }
    $this->entityManager->flush();

    $this->clearSubscribersCountCache();
    $subscribersCount = $this->repository->getSubscribersStatisticsCount($segment);
    verify($subscribersCount[SubscriberEntity::STATUS_SUBSCRIBED])->equals(0);
    verify($subscribersCount[SubscriberEntity::STATUS_UNSUBSCRIBED])->equals(0);
    verify($subscribersCount[SubscriberEntity::STATUS_UNCONFIRMED])->equals(0);
    verify($subscribersCount[SubscriberEntity::STATUS_BOUNCED])->equals(0);
  }

  public function testGetSubscribersCountBySegmentIds(): void {
    $segmentOne = $this->segmentRepository->createOrUpdate('Segment' . bin2hex(random_bytes(7)));
    $segmentTwo = $this->segmentRepository->createOrUpdate('Segment' . bin2hex(random_bytes(7)));

    $subscriberOne = $this->createSubscriberEntity();
    $subscriberTwo = $this->createSubscriberEntity();
    $subscriberThree = $this->createSubscriberEntity();

    $this->createSubscriberSegmentEntity($segmentOne, $subscriberOne);
    $this->createSubscriberSegmentEntity($segmentOne, $subscriberTwo);
    $this->createSubscriberSegmentEntity($segmentTwo, $subscriberThree);
    $this->entityManager->flush();

    // two static segments
    $count = $this->repository->getSubscribersCountBySegmentIds([$segmentOne->getId(), $segmentTwo->getId()]);
    verify($count)->equals(3);

    $dynamicSegmentOne = $this->createDynamicSegmentEntity();
    $this->entityManager->flush();

    $wpAuthorOne = 'user-role-editor1@example.com';
    $this->tester->deleteWordPressUser($wpAuthorOne);
    $this->tester->createWordPressUser($wpAuthorOne, 'editor');

    $wpEditorTwo = 'user-role-editor2@example.com';
    $this->tester->deleteWordPressUser($wpEditorTwo);
    $this->tester->createWordPressUser($wpEditorTwo, 'editor');

    // two static segments and one dynamic segment
    $count = $this->repository->getSubscribersCountBySegmentIds([
      $segmentOne->getId(),
      $segmentTwo->getId(),
      $dynamicSegmentOne->getId(),
    ]);
    verify($count)->equals(5);

    $dynamicSegmentTwo = $this->createDynamicSegmentEntity('author');
    $this->entityManager->flush();

    $wpAuthorOne = 'user-role-author1@example.com';
    $this->tester->deleteWordPressUser($wpAuthorOne);
    $this->tester->createWordPressUser($wpAuthorOne, 'author');

    // two dynamic segments
    $count = $this->repository->getSubscribersCountBySegmentIds([
      $dynamicSegmentOne->getId(),
      $dynamicSegmentTwo->getId(),
    ]);
    verify($count)->equals(3);

    // all four segments
    $count = $this->repository->getSubscribersCountBySegmentIds([
      $segmentOne->getId(),
      $segmentTwo->getId(),
      $dynamicSegmentOne->getId(),
      $dynamicSegmentTwo->getId(),
    ]);
    verify($count)->equals(6);
  }

  public function testGetSubscribersCountForAutomationsNoneSegmentWithListSegment(): void {
    $list = $this->segmentRepository->createOrUpdate('Segment' . bin2hex(random_bytes(7)));
    $subscriberInList = $this->createSubscriberEntity();
    $this->createSubscriberEntity();
    $subscriberInAutomationAndList = $this->createSubscriberEntity();
    $this->createSubscriberSegmentEntity($list, $subscriberInList);
    $this->createSubscriberSegmentEntity($list, $subscriberInAutomationAndList);
    $this->entityManager->flush();
    $automation = (new AutomationFactory())->withName('Automation')->withStatusActive()->withSomeoneSubscribesTrigger()->create();
    $this->diContainer->get(AutomationRunStorage::class)->createAutomationRun(new AutomationRun(
      $automation->getId(),
      $automation->getVersionId(),
      'mailpoet:someone-subscribes',
      [
        new Subject('mailpoet:subscriber', ['subscriber_id' => $subscriberInAutomationAndList->getId()]),
        new Subject('mailpoet:segment', ['segment_id' => $list->getId()]),
      ]
    ));

    $automationsSegment = $this->createDynamicSegmentWithFilter(new DynamicSegmentFilterData(DynamicSegmentFilterData::TYPE_AUTOMATIONS, AutomationsEvents::ENTERED_ACTION, [
      'action' => AutomationsEvents::ENTERED_ACTION,
      'operator' => DynamicSegmentFilterData::OPERATOR_NONE,
      'automation_ids' => [(string)$automation->getId(), "Team's list:main"],
    ]));
    $listSegment = $this->createDynamicSegmentWithFilter(new DynamicSegmentFilterData(DynamicSegmentFilterData::TYPE_USER_ROLE, SubscriberSegment::TYPE, [
      'operator' => DynamicSegmentFilterData::OPERATOR_ANY,
      'segments' => [$list->getId()],
    ]));
    $this->entityManager->flush();

    verify($this->repository->getSubscribersCountBySegmentIds([$automationsSegment->getId()], SubscriberEntity::STATUS_SUBSCRIBED))->equals(2);
    verify($this->repository->getSubscribersCountBySegmentIds([$automationsSegment->getId(), $listSegment->getId()], SubscriberEntity::STATUS_SUBSCRIBED))->equals(3);
  }

  public function testGetSubscribersCountDeduplicatesSubscribersInMultipleSegments(): void {
    $segmentOne = $this->segmentRepository->createOrUpdate('Segment' . bin2hex(random_bytes(7)));
    $segmentTwo = $this->segmentRepository->createOrUpdate('Segment' . bin2hex(random_bytes(7)));

    $sharedSubscriber = $this->createSubscriberEntity();
    $onlyInSegmentOne = $this->createSubscriberEntity();

    // The shared subscriber belongs to both selected lists.
    $this->createSubscriberSegmentEntity($segmentOne, $sharedSubscriber);
    $this->createSubscriberSegmentEntity($segmentTwo, $sharedSubscriber);
    $this->createSubscriberSegmentEntity($segmentOne, $onlyInSegmentOne);
    $this->entityManager->flush();

    // The shared subscriber must be counted once, not once per list.
    $count = $this->repository->getSubscribersCountBySegmentIds([$segmentOne->getId(), $segmentTwo->getId()]);
    verify($count)->equals(2);
  }

  public function testGetSubscribersCountReturnsZeroForNonexistentSegments(): void {
    // No resolvable segments must yield 0, not an invalid empty-UNION query.
    $count = $this->repository->getSubscribersCountBySegmentIds([999999]);
    verify($count)->equals(0);
  }

  public function testGetSubscribersCountDeduplicatesAcrossStaticAndDynamicSegments(): void {
    $staticSegment = (new SegmentFactory())->withType(SegmentEntity::TYPE_DEFAULT)->create();
    $dynamicSegment = (new DynamicSegment())->withEngagementScoreFilter(40, 'higherThan')->create();
    $this->assertIsInt($staticSegment->getId());
    $this->assertIsInt($dynamicSegment->getId());

    // Shared subscriber: matches the dynamic segment (engagement > 40) and is a
    // member of the static list.
    (new SubscriberFactory())->withEngagementScore(50)->withSegments([$staticSegment])->create();
    // Only matches the dynamic segment.
    (new SubscriberFactory())->withEngagementScore(60)->create();

    // The static list's only member already matches the dynamic segment, so
    // selecting both must count it once, not twice.
    $dynamicOnly = $this->repository->getSubscribersCountBySegmentIds([$dynamicSegment->getId()]);
    $combined = $this->repository->getSubscribersCountBySegmentIds([$staticSegment->getId(), $dynamicSegment->getId()]);
    verify($dynamicOnly)->equals(2);
    verify($combined)->equals(2);
  }

  public function testSubscriberCountCanBeFilteredByDynamicSegment(): void {
    $segment = (new SegmentFactory())->withType(SegmentEntity::TYPE_DEFAULT)->create();
    (new SubscriberFactory())->withEngagementScore(50)->withSegments([$segment])->create();
    (new SubscriberFactory())->withEngagementScore(41)->withSegments([$segment])->create();
    (new SubscriberFactory())->withEngagementScore(30)->withSegments([$segment])->create();

    $filterSegment = (new DynamicSegment())->withEngagementScoreFilter(40, 'higherThan')->create();

    $this->assertIsInt($segment->getId());

    $countWithoutFilter = $this->repository->getSubscribersCountBySegmentIds([$segment->getId()]);
    verify($countWithoutFilter)->equals(3);

    $countWithFilter = $this->repository->getSubscribersCountBySegmentIds([$segment->getId()], null, $filterSegment->getId());
    verify($countWithFilter)->equals(2);
  }

  public function testSqlBigSelectsIsSetBeforeSegmentQuery(): void {
    global $wpdb;
    $wpdb->query('SET SESSION SQL_BIG_SELECTS=0');

    $segment = $this->segmentRepository->createOrUpdate('Segment' . rand(0, 10000));
    $this->entityManager->flush();

    $this->repository->getSubscribersStatisticsCount($segment);

    $result = $wpdb->get_var('SELECT @@SESSION.SQL_BIG_SELECTS');
    $this->assertSame('1', $result);
  }

  public function testStatisticsCountReturnsZerosOnQueryError(): void {
    $segment = new SegmentEntity('Segment' . rand(0, 10000), SegmentEntity::TYPE_DYNAMIC, 'Segment description');
    $filterData = new DynamicSegmentFilterData(
      'typeThatDefinitelyDoesNotExist',
      'theActionDoesNotExistEither'
    );
    $dynamicFilter = new DynamicSegmentFilterEntity($segment, $filterData);
    $segment->getDynamicFilters()->add($dynamicFilter);
    $this->entityManager->persist($segment);
    $this->entityManager->persist($dynamicFilter);
    $this->entityManager->flush();

    $result = $this->repository->getSubscribersStatisticsCount($segment);
    $this->assertEquals(0, $result['all']);
    $this->assertEquals(0, $result['subscribed']);
    $this->assertEquals(0, $result['unsubscribed']);
    $this->assertEquals(0, $result['trash']);
  }

  public function testSubscriberCountIsZeroIfItHasAnInvalidFilter(): void {
    $segment = new SegmentEntity('Segment' . rand(0, 10000), SegmentEntity::TYPE_DYNAMIC, 'Segment description');
    $filterData = new DynamicSegmentFilterData(
      'typeThatDefinitelyDoesNotExist',
      'theActionDoesNotExistEither'
    );
    $dynamicFilter = new DynamicSegmentFilterEntity($segment, $filterData);
    $segment->getDynamicFilters()->add($dynamicFilter);
    $this->entityManager->persist($segment);
    $this->entityManager->persist($dynamicFilter);
    $this->entityManager->flush();

    $count = $this->repository->getSubscribersCountBySegmentIds([$segment->getId()]);
    $this->assertEquals(0, $count);
  }

  public function _after() {
    parent::_after();
    $this->cleanup();
  }

  private function createSubscriberEntity(): SubscriberEntity {
    $subscriber = new SubscriberEntity();
    $subscriber->setEmail('john' . bin2hex(random_bytes(7)) . '@mailpoet.com');
    $subscriber->setFirstName('John');
    $subscriber->setLastName('Doe');
    $subscriber->setStatus(SubscriberEntity::STATUS_SUBSCRIBED);
    $subscriber->setSource(Source::API);
    $this->entityManager->persist($subscriber);
    return $subscriber;
  }

  private function createSubscriberSegmentEntity(SegmentEntity $segment, SubscriberEntity $subscriber): SubscriberSegmentEntity {
    $subscriberSegment = new SubscriberSegmentEntity($segment, $subscriber, SubscriberEntity::STATUS_SUBSCRIBED);
    $this->entityManager->persist($subscriberSegment);
    return $subscriberSegment;
  }

  private function createDynamicSegmentEntity(string $role = 'editor'): SegmentEntity {
    $segment = new SegmentEntity('Segment' . rand(0, 10000), SegmentEntity::TYPE_DYNAMIC, 'Segment description');
    $filterData = new DynamicSegmentFilterData(
      DynamicSegmentFilterData::TYPE_USER_ROLE,
      UserRole::TYPE,
      ['wordpressRole' => $role]
    );
    $dynamicFilter = new DynamicSegmentFilterEntity($segment, $filterData);
    $segment->getDynamicFilters()->add($dynamicFilter);
    $this->entityManager->persist($segment);
    $this->entityManager->persist($dynamicFilter);
    return $segment;
  }

  private function createDynamicSegmentWithFilter(DynamicSegmentFilterData $filterData): SegmentEntity {
    $segment = new SegmentEntity('Segment' . bin2hex(random_bytes(7)), SegmentEntity::TYPE_DYNAMIC, '');
    $filter = new DynamicSegmentFilterEntity($segment, $filterData);
    $segment->getDynamicFilters()->add($filter);
    $this->entityManager->persist($segment);
    $this->entityManager->persist($filter);
    return $segment;
  }

  private function cleanup() {
    $this->clearSubscribersCountCache();
  }
}
